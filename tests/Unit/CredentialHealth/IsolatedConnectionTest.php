<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\CredentialHealth;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\DriverManager;
use Nowo\MailKitBundle\CredentialHealth\IsolatedConnection;
use Nowo\MailKitBundle\Tests\Support\Health\SharedSessionMiddleware;
use PDO;
use PHPUnit\Framework\TestCase;

use function file_exists;
use function sys_get_temp_dir;
use function unlink;

final class IsolatedConnectionTest extends TestCase
{
    public function testParametersLoseEveryPersistenceOption(): void
    {
        $params = IsolatedConnection::params([
            'driver'        => 'mysqli',
            'host'          => 'p:db.internal',
            'persistent'    => true,
            'driverOptions' => [PDO::ATTR_PERSISTENT => true, PDO::ATTR_TIMEOUT => 3],
        ]);

        self::assertNotNull($params);
        self::assertFalse($params['persistent']);
        self::assertSame('db.internal', $params['host']);
        self::assertSame([PDO::ATTR_TIMEOUT => 3], $params['driverOptions']);
    }

    public function testAPrimaryReplicaConnectionBecomesAPlainConnectionToThePrimary(): void
    {
        $params = IsolatedConnection::params([
            'wrapperClass' => PrimaryReadReplicaConnection::class,
            'driver'       => 'pdo_mysql',
            'charset'      => 'utf8mb4',
            'keepReplica'  => true,
            'primary'      => ['host' => 'P:primary', 'user' => 'app', 'persistent' => true, 'driverOptions' => [PDO::ATTR_PERSISTENT => true]],
            'replica'      => ['r1' => ['host' => 'replica']],
        ]);

        self::assertSame(['host' => 'primary', 'user' => 'app', 'persistent' => false, 'driverOptions' => [], 'driver' => 'pdo_mysql', 'charset' => 'utf8mb4'], $params, 'audit ZRI-L4: never a replica');

        $custom = IsolatedConnection::params(['wrapperClass' => Connection::class, 'driver' => 'pdo_mysql', 'primary' => ['host' => 'primary'], 'replica' => []]);
        self::assertSame(Connection::class, $custom['wrapperClass'] ?? null, 'another wrapper class is kept');
        self::assertSame('primary', $custom['host'] ?? null);

        $dir     = sys_get_temp_dir();
        $replica = $dir . '/mail-kit-isolated-replica.sqlite';
        if (file_exists($replica)) {
            unlink($replica);
        }
        $shared   = DriverManager::getConnection(['wrapperClass' => PrimaryReadReplicaConnection::class, 'driver' => 'pdo_sqlite', 'primary' => ['path' => $dir . '/mail-kit-isolated-test.sqlite'], 'replica' => [['path' => $replica]]]);
        $isolated = IsolatedConnection::open($shared);
        self::assertInstanceOf(Connection::class, $isolated);
        self::assertNotInstanceOf(PrimaryReadReplicaConnection::class, $isolated);
        self::assertSame($dir . '/mail-kit-isolated-test.sqlite', $isolated->getParams()['path'] ?? null);
        $isolated->close();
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
        self::assertNull(IsolatedConnection::separate($shared, $own, static fn (Connection $c): ?string => null), 'unknown ids: not checked');
        self::assertNull(IsolatedConnection::separate($shared, $own, static fn (Connection $c): ?string => $c === $shared ? '7' : null));
        self::assertTrue(IsolatedConnection::separate($shared, $own, static fn (Connection $c): string => $c === $shared ? '1' : '2'));
        self::assertFalse(IsolatedConnection::separate($shared, $own, static fn (Connection $c): string => '7'));

        $notConnected = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/mail-kit-isolated-test.sqlite']);
        self::assertNull(IsolatedConnection::separate($notConnected, $own, static fn (Connection $c): string => '7'), 'the host connection is never opened for the check');
        self::assertFalse($notConnected->isConnected());
    }

    public function testNothingIsComparedOnAReplica(): void
    {
        $path   = sys_get_temp_dir() . '/mail-kit-isolated-test.sqlite';
        $shared = DriverManager::getConnection(['wrapperClass' => PrimaryReadReplicaConnection::class, 'driver' => 'pdo_sqlite', 'primary' => ['path' => $path], 'replica' => [['path' => $path]]]);
        self::assertInstanceOf(PrimaryReadReplicaConnection::class, $shared);
        $own = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $id  = static fn (Connection $c): string => '7';
        $shared->fetchOne('SELECT 1');
        self::assertNull(IsolatedConnection::separate($shared, $own, $id), 'another server\'s ids');
        $shared->ensureConnectedToPrimary();
        self::assertFalse(IsolatedConnection::separate($shared, $own, $id));
        $shared->close();
    }

    /**
     * 2.17.1: a driver layer that shares one session: refused while a transaction is open there.
     */
    public function testAnUncheckedSessionWithAnOpenTransactionIsRefused(): void
    {
        $configuration = new Configuration();
        $configuration->setMiddlewares([new SharedSessionMiddleware()]);
        $params = ['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/mail-kit-isolated-test.sqlite'];
        $owner  = DriverManager::getConnection($params, $configuration);
        $owner->beginTransaction();
        self::assertNull(IsolatedConnection::open(DriverManager::getConnection($params, $configuration)));
        $owner->rollBack();
        $owner->close();
        $isolated = IsolatedConnection::open(DriverManager::getConnection($params));
        self::assertInstanceOf(Connection::class, $isolated);
        self::assertNull(IsolatedConnection::sessionId($isolated), 'SQLite has no session id');
        $isolated->close();
    }

    /**
     * One native connection behind both connections is one session: refused before any id is read.
     */
    public function testOneNativeConnectionIsNotApart(): void
    {
        $configuration = new Configuration();
        $configuration->setMiddlewares([new SharedSessionMiddleware()]);
        $shared = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/mail-kit-isolated-test.sqlite'], $configuration);
        $second = DriverManager::getConnection($shared->getParams(), $configuration);
        $shared->fetchOne('SELECT 1');

        self::assertFalse(IsolatedConnection::separate($shared, $second));
        $second->close();
        $shared->close();
    }
}
