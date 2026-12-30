<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\CredentialHealth;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthStore;
use Nowo\MailKitBundle\CredentialHealth\TokenOutcome;
use Nowo\MailKitBundle\Tests\Support\Health\SingleConnectionRegistry;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use PDO;
use PHPUnit\Framework\TestCase;

use function str_starts_with;
use function sys_get_temp_dir;

/**
 * 2.16.0: the platform rules of a recorded request, on a stub connection: MySQL / MariaDB save, bound and restore the
 * session lock wait around the request's writes; PostgreSQL runs each statement in its own transaction with
 * `SET LOCAL lock_timeout`; the connection is closed afterwards. (The real servers run the race test.).
 */
final class CredentialHealthStorePlatformTest extends TestCase
{
    /** @var list<string> */
    private array $statements = [];

    private int $closed = 0;

    private int $transactions = 0;

    public function testMySqlBoundsTheLockWaitForTheRequestAndRestoresIt(): void
    {
        $this->store(new MySQL80Platform(), '50', '0')->recordSuccess('graph.app.client_secret.default', 'aaaaaaaaaaaaaaaa', 1000, 1000);

        self::assertSame('SET SESSION autocommit = 1', $this->statements[0], 'audit ZRI-L3: an init command cannot turn it off');
        self::assertSame('SET SESSION innodb_lock_wait_timeout = 2', $this->statements[1]);
        self::assertStringStartsWith('INSERT INTO mail_kit_credential_health', $this->statements[2]);
        self::assertSame('SET SESSION innodb_lock_wait_timeout = 50', $this->statements[3]);
        self::assertSame('SET SESSION autocommit = 0', $this->statements[4], 'both values are given back');
        self::assertSame(1, $this->closed);
        self::assertSame(0, $this->transactions);
    }

    /**
     * 2.17.1: autocommit is never turned on where a transaction may be open, and nothing runs after a lost connection.
     */
    public function testMySqlLeavesAnUnknownSessionAlone(): void
    {
        $logger = new RecordingLogger();
        $store  = $this->store(new MySQL80Platform(), '50', '0', true, true, $logger);
        $store->recordSuccess('graph.app.client_secret.default', 'aaaaaaaaaaaaaaaa', 1000, 1000);
        $store->recordSuccess('graph.app.client_secret.default', 'aaaaaaaaaaaaaaaa', 1000, 1000);
        self::assertSame(['warning', 'debug'], array_column($logger->records, 'level'), 'once per process, then quiet');
        self::assertSame([], $this->statements);
        self::assertTrue($logger->has('is, or could be, the database session'));
        self::assertSame(2, $this->closed);

        $this->store(new MySQL80Platform(), '50', '1', false, false)->recordSuccess('graph.app.client_secret.default', 'aaaaaaaaaaaaaaaa', 1000, 1000);
        self::assertCount(2, $this->statements, 'autocommit is on: the bound and the insert, no restore');
    }

    public function testMariaDbRestoresTheDefaultWhenTheSavedValueIsUnreadable(): void
    {
        self::assertTrue($this->store(new MariaDBPlatform(), false)->recordFailure('graph.app.client_secret.default', 'aaaaaaaaaaaaaaaa', TokenOutcome::failure(FailureCategory::Revoked), 1000));

        self::assertStringStartsWith('UPDATE mail_kit_credential_health SET event_marker = ?', $this->statements[2], 'the event claim');
        self::assertSame('SET SESSION innodb_lock_wait_timeout = DEFAULT', $this->statements[3]);
        self::assertSame(1, $this->closed);
    }

    public function testPostgreSqlRunsEachStatementInItsOwnTransactionWithALockTimeout(): void
    {
        $this->store(new PostgreSQLPlatform(), null)->recordSuccess('graph.app.client_secret.default', 'aaaaaaaaaaaaaaaa', 1000, 1000);

        self::assertSame("SET LOCAL lock_timeout = '2s'", $this->statements[0]);
        self::assertStringStartsWith('INSERT INTO mail_kit_credential_health', $this->statements[1]);
        self::assertSame(1, $this->transactions);
        self::assertSame(1, $this->closed);
    }

    private function store(AbstractPlatform $platform, string|false|null $saved, string $autocommit = '1', bool $inTransaction = false, bool $connected = true, ?RecordingLogger $logger = null): CredentialHealthStore
    {
        $isolated = $this->createStub(Connection::class);
        $isolated->method('getDatabasePlatform')->willReturn($platform);
        $isolated->method('fetchOne')->willReturnCallback(static fn (string $sql): string|false|null => $sql === 'SELECT @@SESSION.autocommit' ? $autocommit : $saved);
        $isolated->method('isConnected')->willReturn($connected);
        $native = $this->createStub(PDO::class);
        $native->method('inTransaction')->willReturn($inTransaction);
        $isolated->method('getNativeConnection')->willReturn($native);
        $isolated->method('fetchAssociative')->willReturn(false);
        $isolated->method('executeStatement')->willReturnCallback(function (string $sql): int {
            $this->statements[] = $sql;

            return str_starts_with($sql, 'SET') ? 0 : 1;
        });
        $isolated->method('transactional')->willReturnCallback(function (Closure $work) use ($isolated): mixed {
            ++$this->transactions;

            return $work($isolated);
        });
        $isolated->method('close')->willReturnCallback(function (): void {
            ++$this->closed;
        });
        $shared = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/mail-kit-health-platform.sqlite']);

        return new CredentialHealthStore(new SingleConnectionRegistry($shared), null, '', $logger, static fn (Connection $c): Connection => $isolated);
    }
}
