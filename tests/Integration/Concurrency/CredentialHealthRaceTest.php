<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Concurrency;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthStore;
use Nowo\MailKitBundle\Tests\Support\Health\HealthDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_sum;
use function explode;
use function fclose;
use function implode;
use function is_resource;
use function microtime;
use function proc_close;
use function proc_open;
use function sprintf;
use function stream_get_contents;

use const PHP_BINARY;

/**
 * 2.16.0 (REQ-RUNTIME-003): real races between OS processes on the credential health table (SQLite file locally;
 * MySQL 8.4, MariaDB 11.4 and PostgreSQL 17 with `make test-race-db` and in CI). Concurrent Entra "expired" / "disabled"
 * answers for one secret dispatch CredentialRevokedEvent exactly once; concurrent first writes of mixed outcomes end in
 * one row without a failed write. The same races inside overlapping host transactions (each holding its own host row
 * lock), on a persistent host connection and with DoctrineBundle `auto_commit: false`, never block, deadlock or roll
 * back the host: the health writes run on their own non-persistent, auto-commit session.
 */
#[CoversNothing]
final class CredentialHealthRaceTest extends TestCase
{
    /** Host table of the in-transaction races. */
    public const HOST_TABLE = 'test_mail_kit_health_host';

    /** Processes per race. */
    private const PROCESSES = 4;

    private Connection $connection;

    private CredentialHealthStore $store;

    protected function setUp(): void
    {
        $this->connection = HealthDatabase::connect();
        $this->store      = HealthDatabase::store($this->connection);
        if ($this->connection->createSchemaManager()->tablesExist([self::HOST_TABLE])) {
            $this->connection->executeStatement('DROP TABLE ' . self::HOST_TABLE);
        }
        $schema = new Schema();
        $table  = $schema->createTable(self::HOST_TABLE);
        $table->addColumn('id', 'string', ['length' => 16]);
        $table->setPrimaryKey(['id']);
        foreach ($this->connection->getDatabasePlatform()->getCreateTableSQL($table) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testConcurrentExpiriesDispatchTheEventExactlyOnce(): void
    {
        $results = $this->race(['expired', 'expired', 'expired', 'expired']);

        self::assertSame(1, self::sum($results, 0), 'exactly one event: ' . self::describe($results));
        self::assertSame(0, self::sum($results, 1), 'no failed write: ' . self::describe($results));
        $rows = $this->store->rows();
        self::assertCount(1, $rows);
        self::assertSame('expired', $rows[0]->failureCategory);
    }

    public function testConcurrentExpiriesUnderTwoMarkersDispatchTheEventExactlyOnce(): void
    {
        // Audit ZRI-L2: two kernel.secret values (two markers of one expired secret) racing: one event, not one per
        // alternation.
        $results = $this->race(['expired', 'expired2', 'expired', 'expired2']);

        self::assertSame(1, self::sum($results, 0), 'exactly one event: ' . self::describe($results));
        self::assertSame(0, self::sum($results, 1), 'no failed write: ' . self::describe($results));
        $results = $this->race(['expired2', 'expired', 'expired2', 'expired']);
        self::assertSame(0, self::sum($results, 0), 'no event for the same states again: ' . self::describe($results));
    }

    public function testConcurrentRevocationsDispatchTheEventExactlyOnce(): void
    {
        $results = $this->race(['disabled', 'disabled', 'auth', 'disabled']);

        self::assertSame(1, self::sum($results, 0), 'exactly one event: ' . self::describe($results));
        self::assertSame(0, self::sum($results, 1), 'no failed write: ' . self::describe($results));
        self::assertNotNull($this->store->rows()[0]->revokedAt);
    }

    public function testConcurrentFirstWritesOfMixedOutcomesEndInOneRow(): void
    {
        $results = $this->race(['ok', 'auth', 'ok', 'quota']);

        self::assertSame(0, self::sum($results, 1), 'no failed write: ' . self::describe($results));
        $rows = $this->store->rows();
        self::assertCount(1, $rows);
        self::assertNotNull($rows[0]->lastSuccessAt);
        self::assertNotNull($rows[0]->lastFailureAt, 'a failure after or alongside a success is never hidden by the throttle');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostConnections(): iterable
    {
        yield 'host connection' => ['plain'];
        yield 'persistent host connection' => ['persistent'];
        yield 'host connection with auto_commit false' => ['no-auto-commit'];
    }

    #[DataProvider('hostConnections')]
    public function testRevocationsInsideOverlappingHostTransactionsNeverBlockNorRollBackTheHost(string $mode): void
    {
        $results = $this->race(['disabled', 'expired', 'disabled', 'auth'], $mode);

        self::assertSame(self::PROCESSES, self::sum($results, 2), 'every host transaction committed: ' . self::describe($results));
        self::assertSame(0, self::sum($results, 1), 'no failed or skipped write: ' . self::describe($results));
        self::assertSame($this->hostRows(), (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::HOST_TABLE));
        self::assertNotNull($this->store->rows()[0]->revokedAt);
        self::assertGreaterThanOrEqual(1, self::sum($results, 0), 'expired then revoked may be two transitions: ' . self::describe($results));
        self::assertLessThanOrEqual(2, self::sum($results, 0), self::describe($results));
    }

    #[DataProvider('hostConnections')]
    public function testFirstWritesInsideOverlappingHostTransactionsNeverBlockNorRollBackTheHost(string $mode): void
    {
        $results = $this->race(['ok', 'auth', 'ok', 'quota'], $mode);

        self::assertSame(self::PROCESSES, self::sum($results, 2), 'every host transaction committed: ' . self::describe($results));
        self::assertSame(0, self::sum($results, 1), 'no failed or skipped write: ' . self::describe($results));
        self::assertSame($this->hostRows(), (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::HOST_TABLE));
        self::assertCount(1, $this->store->rows());
    }

    /**
     * Host rows the workers write (none on SQLite: one writer per file).
     */
    private function hostRows(): int
    {
        return $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? 0 : self::PROCESSES;
    }

    /**
     * @param list<string> $outcomes one per process
     * @param string|null $host null, or record inside a host transaction on a plain / persistent / no-auto-commit connection
     *
     * @return list<array{int, int, int}> per process: events dispatched, warnings logged, host committed
     */
    private function race(array $outcomes, ?string $host = null): array
    {
        self::assertCount(self::PROCESSES, $outcomes);
        $startAt   = sprintf('%.6F', microtime(true) + 1.5);
        $processes = [];
        foreach ($outcomes as $index => $outcome) {
            $command = [PHP_BINARY, __DIR__ . '/health-race-worker.php', $outcome, $startAt];
            if ($host !== null) {
                $command[] = 'p' . $index;
                $command[] = $host;
            }
            // A CLI test process, not a worker; each worker ends by itself (its database waits are bounded to 2 s).
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout
            self::assertTrue(is_resource($process));
            $processes[] = [$process, $pipes];
        }
        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $output = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $errors . $output);
            [$events, $warnings, $committed] = explode(':', $output) + [1 => '0', 2 => '0'];
            $results[]                       = [(int) $events, (int) $warnings, (int) $committed];
        }

        return $results;
    }

    /**
     * @param list<array{int, int, int}> $results
     */
    private static function sum(array $results, int $column): int
    {
        return array_sum(array_map(static fn (array $r): int => $r[$column], $results));
    }

    /**
     * @param list<array{int, int, int}> $results
     */
    private static function describe(array $results): string
    {
        return implode(',', array_map(static fn (array $r): string => $r[0] . ':' . $r[1] . ':' . $r[2], $results));
    }
}
