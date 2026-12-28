<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\CredentialHealth;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Nowo\MailKitBundle\CredentialHealth\IsolatedConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function sys_get_temp_dir;

final class IsolatedConnectionTest extends TestCase
{
    public function testParametersLoseEveryPersistenceOption(): void
    {
        $params = IsolatedConnection::params([
            'driver'        => 'mysqli',
            'host'          => 'p:db.internal',
            'persistent'    => true,
            'driverOptions' => [PDO::ATTR_PERSISTENT => true, PDO::ATTR_TIMEOUT => 3],
            'primary'       => ['host' => 'P:primary', 'persistent' => true, 'driverOptions' => [PDO::ATTR_PERSISTENT => true]],
            'replica'       => ['r1' => ['host' => 'p:replica', 'persistent' => true], 'r2' => 'not-an-array'],
        ]);

        self::assertNotNull($params);
        self::assertFalse($params['persistent']);
        self::assertSame('db.internal', $params['host']);
        self::assertSame([PDO::ATTR_TIMEOUT => 3], $params['driverOptions']);
        self::assertSame(['host' => 'primary', 'persistent' => false, 'driverOptions' => []], $params['primary']);
        self::assertSame(['host' => 'replica', 'persistent' => false], $params['replica']['r1']);
        self::assertSame('not-an-array', $params['replica']['r2']);
    }

    public function testNoSecondSessionForAnInMemoryDatabaseOrAWrappedPdo(): void
    {
        self::assertNull(IsolatedConnection::params(['driver' => 'pdo_sqlite', 'memory' => true]));
        self::assertNull(IsolatedConnection::params(['driver' => 'pdo_sqlite', 'path' => ':memory:']));
        self::assertNull(IsolatedConnection::params(['driver' => 'pdo_sqlite', 'path' => '']));
        self::assertNull(IsolatedConnection::params(['pdo' => new PDO('sqlite::memory:')]));
        self::assertNull(IsolatedConnection::open(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])));
    }

    public function testOpensAnAutoCommitSessionEvenWhenTheHostTurnsItOff(): void
    {
        $configuration = new Configuration();
        $configuration->setAutoCommit(false);
        $shared   = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/mail-kit-isolated-test.sqlite'], $configuration);
        $isolated = IsolatedConnection::open($shared);

        self::assertInstanceOf(Connection::class, $isolated);
        self::assertNotSame($shared, $isolated);
        self::assertTrue($isolated->isAutoCommit());
        self::assertFalse($shared->getConfiguration()->getAutoCommit(), 'the shared configuration is untouched');
        self::assertFalse($isolated->getParams()['persistent'] ?? null);
        $isolated->close();
    }

    public function testRefusesTheHostSessionOnlyWhenASecondReadStillMatches(): void
    {
        $shared = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/mail-kit-isolated-test.sqlite']);
        $shared->fetchOne('SELECT 1');

        self::assertNull(IsolatedConnection::open($shared, static fn (Connection $c): string => '7'));

        $own      = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/mail-kit-isolated-test.sqlite']);
        $reads    = 0;
        $flapping = static function (Connection $c) use (&$reads): string {
            return ++$reads === 4 ? '8' : '7';
        };
        self::assertTrue(IsolatedConnection::separate($shared, $own, $flapping), 'a match that does not hold on the second read is no match');
        self::assertTrue(IsolatedConnection::separate($shared, $own, static fn (Connection $c): ?string => null), 'unknown ids: separate');
        self::assertTrue(IsolatedConnection::separate($shared, $own, static fn (Connection $c): string => $c === $shared ? '1' : '2'));
        self::assertFalse(IsolatedConnection::separate($shared, $own, static fn (Connection $c): string => '7'));

        $notConnected = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/mail-kit-isolated-test.sqlite']);
        self::assertTrue(IsolatedConnection::separate($notConnected, $own, static fn (Connection $c): string => '7'), 'the host connection is never opened for the check');
        self::assertFalse($notConnected->isConnected());
    }

    public function testSessionIds(): void
    {
        $mysql = $this->createStub(Connection::class);
        $mysql->method('getDatabasePlatform')->willReturn(new MySQL80Platform());
        $mysql->method('fetchOne')->willReturnCallback(static fn (string $sql): ?int => $sql === 'SELECT CONNECTION_ID()' ? 42 : null);
        self::assertSame('42', IsolatedConnection::sessionId($mysql));

        $postgres = $this->createStub(Connection::class);
        $postgres->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $postgres->method('fetchOne')->willReturnCallback(static fn (string $sql): ?string => $sql === 'SELECT pg_backend_pid()' ? '4711' : null);
        self::assertSame('4711', IsolatedConnection::sessionId($postgres));

        $sqlite = $this->createStub(Connection::class);
        $sqlite->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        self::assertNull(IsolatedConnection::sessionId($sqlite));

        $empty = $this->createStub(Connection::class);
        $empty->method('getDatabasePlatform')->willReturn(new MySQL80Platform());
        $empty->method('fetchOne')->willReturn(false);
        self::assertNull(IsolatedConnection::sessionId($empty));

        $failing = $this->createStub(Connection::class);
        $failing->method('getDatabasePlatform')->willThrowException(new RuntimeException('down'));
        self::assertNull(IsolatedConnection::sessionId($failing));
    }
}
