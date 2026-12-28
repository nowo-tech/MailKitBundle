<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support\Health;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthStore;
use PDO;
use Psr\Log\LoggerInterface;

use function getenv;
use function is_string;
use function str_starts_with;
use function sys_get_temp_dir;

/**
 * Connections to the credential health test database (2.16.0): `MAIL_KIT_TEST_DATABASE_URL` (MySQL 8.4, MariaDB 11.4,
 * PostgreSQL 16 / 17 in CI and `make test-race-db`), else a SQLite file in the system temp directory, so two
 * connections (and two processes) share one database.
 */
final class HealthDatabase
{
    /** Table prefix of the tests. */
    public const PREFIX = 'test_';

    /**
     * Whether the tests run on a server database (MySQL, MariaDB, PostgreSQL).
     */
    public static function onServer(): bool
    {
        $url = getenv('MAIL_KIT_TEST_DATABASE_URL');

        return is_string($url) && $url !== '' && !str_starts_with($url, 'sqlite');
    }

    /**
     * The database parameters.
     *
     * @return array<string, mixed>
     */
    public static function params(): array
    {
        $url = getenv('MAIL_KIT_TEST_DATABASE_URL');
        if (is_string($url) && $url !== '') {
            return (new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql', 'sqlite' => 'pdo_sqlite']))->parse($url);
        }

        return ['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/mail-kit-health-test.sqlite', 'driverOptions' => [PDO::ATTR_TIMEOUT => 10]];
    }

    /**
     * A new connection: optionally persistent (`persistent: true`), optionally with auto-commit off (DoctrineBundle
     * `auto_commit: false`).
     */
    public static function connect(bool $persistent = false, bool $autoCommit = true): Connection
    {
        $configuration = new Configuration();
        $configuration->setAutoCommit($autoCommit);
        $params = self::params();
        if ($persistent) {
            $params['persistent'] = true;
        }

        return DriverManager::getConnection($params, $configuration); // @phpstan-ignore argument.type
    }

    /**
     * A store on the connection (drops and creates the test table when $reset).
     *
     * @param (Closure(Connection): ?Connection)|null $open
     */
    public static function store(Connection $connection, bool $reset = true, ?LoggerInterface $logger = null, ?Closure $open = null): CredentialHealthStore
    {
        $store = new CredentialHealthStore(new SingleConnectionRegistry($connection), null, self::PREFIX, $logger, $open);
        if ($reset) {
            if ($connection->createSchemaManager()->tablesExist([$store->table()])) {
                $connection->executeStatement('DROP TABLE ' . $store->table());
            }
            $schema = new Schema();
            $store->defineSchema($schema);
            foreach ($connection->getDatabasePlatform()->getCreateTableSQL($schema->getTable($store->table())) as $sql) {
                $connection->executeStatement($sql);
            }
        }

        return $store;
    }
}
