<?php

declare(strict_types=1);

/*
 * One "worker process" of CredentialHealthRaceTest (2.16.0). It opens its own connection to the test database, waits
 * for the shared start instant, records one token request outcome of the same Graph profile and prints
 * "<events>:<warnings>[:<committed>]": CredentialRevokedEvent dispatched, warnings logged (a failed or skipped write)
 * and, inside a host transaction, 1 when the host commit succeeded.
 *
 * Usage: php health-race-worker.php <outcome> <start-at> [<host-row> <plain|persistent|no-auto-commit>]
 *  - outcome: ok, expired (AADSTS7000222), expired2 (the same under another kernel.secret, so another marker; 2.17.0),
 *    disabled (AADSTS7000112), auth (invalid_client), quota (429);
 *  - host-row: record inside a host transaction: the process opens a transaction (or, with no-auto-commit, uses the
 *    implicit one of DoctrineBundle `auto_commit: false`), writes its own host row (not on SQLite: one writer per
 *    file), records through the store's own session, waits so the transactions overlap, then commits.
 */

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Nowo\CredentialHealthContract\CredentialRevokedEvent;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\MailKitBundle\CredentialHealth\GraphCredentialHealthRecorder;
use Nowo\MailKitBundle\CredentialHealth\TokenOutcome;
use Nowo\MailKitBundle\Tests\Integration\Concurrency\CredentialHealthRaceTest;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\Health\HealthDatabase;
use Nowo\MailKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $outcome, $startAt] = $argv;
$hostRow               = $argv[3] ?? null;
$mode                  = $argv[4] ?? 'plain';

$connection = HealthDatabase::connect($mode === 'persistent', $mode !== 'no-auto-commit');
$connection->fetchOne('SELECT 1'); // connect before the start instant
$events   = new RecordingEventDispatcher();
$logger   = new RecordingLogger();
$recorder = new GraphCredentialHealthRecorder(HealthDatabase::store($connection, false, $logger), $outcome === 'expired2' ? 'other-app-secret' : 'app-secret', null, $events, $logger);
$result   = match ($outcome) {
    'ok'                  => TokenOutcome::success(),
    'expired', 'expired2' => TokenOutcome::failure(FailureCategory::Expired, '4xx', TokenOutcome::ENTRA_SECRET_EXPIRED),
    'disabled'            => TokenOutcome::failure(FailureCategory::Revoked, '4xx', TokenOutcome::ENTRA_APP_DISABLED),
    'auth'                => TokenOutcome::failure(FailureCategory::Auth, '4xx', 'invalid_client'),
    'quota'               => TokenOutcome::failure(FailureCategory::Quota, '4xx'),
    default               => throw new InvalidArgumentException('Unknown outcome.'),
};

while (microtime(true) < (float) $startAt) {
    usleep(200); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (a CLI race process, not a worker)
}

if ($hostRow !== null) {
    if ($mode !== 'no-auto-commit') {
        $connection->beginTransaction();
    }
    if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
        $connection->insert(CredentialHealthRaceTest::HOST_TABLE, ['id' => $hostRow]);
    }
}
$recorder->record(GraphApiMock::mailboxA(), $result, $recorder->startedAt());
$committed = 0;
if ($hostRow !== null) {
    usleep(300_000); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (a CLI race process, not a worker)
    try {
        $connection->commit();
        $committed = 1;
    } catch (Throwable) {
    }
}

echo count($events->of(CredentialRevokedEvent::class)) . ':' . count($logger->records) . ($hostRow !== null ? ':' . $committed : '');
