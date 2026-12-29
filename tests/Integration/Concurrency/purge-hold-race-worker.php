<?php

declare(strict_types=1);

/*
 * One "purge run" of MailboxPurgeHoldRaceTest (2.17.0, LH-PURGE-HOOKS). It opens its own connection, waits for the
 * shared start instant, runs the send, writer and tracked-link purges in small batches with a host hold hook that keeps
 * `mbx-held` (it sleeps inside the hook, so the runs overlap inside their units of work), and prints
 * "<sends deleted>:<links deleted>:<writers deleted>:<rows kept>:<hook calls>".
 *
 * Usage: php purge-hold-race-worker.php <hold|throw> <start-at>
 */

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxPurgeRun;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Tests\Integration\Concurrency\MailboxPurgeHoldRaceTest;
use Nowo\MailKitBundle\Tests\Support\Health\HealthDatabase;
use Nowo\MailKitBundle\Tests\Support\Health\SingleConnectionRegistry;
use Nowo\MailKitBundle\Tests\Support\RecordingPurgeHold;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $mode, $startAt] = $argv;

$connection = HealthDatabase::connect();
$connection->executeStatement($connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? "SET lock_timeout = '10s'" : 'SET SESSION innodb_lock_wait_timeout = 10');
$store = new MailboxStore(new SingleConnectionRegistry($connection), null, MailboxPurgeHoldRaceTest::PREFIX);
$hold  = new RecordingPurgeHold([MailboxPurgeHoldRaceTest::HELD], $mode === 'throw', static function (): void {
    usleep(20_000); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (a CLI race process, not a worker)
});
$run = new MailboxPurgeRun($hold);

while (microtime(true) < (float) $startAt) {
    usleep(200); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (a CLI race process, not a worker)
}

$before  = time();
$sends   = $store->purgeSends($before, MailboxPurgeHoldRaceTest::BATCH, false, $run);
$links   = $store->purgeTrackedLinks($before, MailboxPurgeHoldRaceTest::BATCH, $run);
$writers = $store->purgeWriters($before, $run, 1);

echo $sends, ':', $links, ':', $writers, ':', $run->kept(), ':', count($hold->calls);
