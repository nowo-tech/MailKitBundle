<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Concurrency;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Tests\Support\Health\HealthDatabase;
use Nowo\MailKitBundle\Tests\Support\PurgeHoldFixtures;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_sum;
use function explode;
use function fclose;
use function is_resource;
use function microtime;
use function proc_close;
use function proc_open;
use function sprintf;
use function stream_get_contents;

use const PHP_BINARY;

/**
 * 2.17.0 LH-PURGE-HOOKS (REQ-RUNTIME-003): overlapping `nowo:mail-kit:mailbox:purge` runs in real OS processes on MySQL,
 * MariaDB and PostgreSQL (`make test-race-db`, CI): each run asks the hold hook inside the unit of work that deletes,
 * after it locked the batch's rows. No run deletes a row of the held mailbox (whether the hook answers or throws), the
 * other mailboxes are purged exactly once (the deletions of all runs add up to the rows), and nothing deadlocks.
 */
#[CoversNothing]
#[Group('database')]
final class MailboxPurgeHoldRaceTest extends TestCase
{
    /** Table prefix of the race. */
    public const PREFIX = 'race_hold_';

    /** The held mailbox. */
    public const HELD = 'mbx-held';

    /** Batch size of the runs. */
    public const BATCH = 5;

    /** Sends per mailbox. */
    private const SENDS = 30;

    /** Processes per race. */
    private const PROCESSES = 4;

    private Connection $connection;

    protected function setUp(): void
    {
        if (!HealthDatabase::onServer()) {
            self::markTestSkipped('Needs MAIL_KIT_TEST_DATABASE_URL on MySQL, MariaDB or PostgreSQL.');
        }
        $this->connection = HealthDatabase::connect();
        $registry         = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnection')->willReturn($this->connection);
        $store = new MailboxStore($registry, null, self::PREFIX);
        foreach (['mail_kit_mailbox_held', 'mail_kit_mailbox_send_link', 'mail_kit_mailbox_send_writer', 'mail_kit_mailbox_send', 'mail_kit_mailbox_subscription', 'mail_kit_mailbox_cursor', 'mail_kit_mailbox'] as $table) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS ' . self::PREFIX . $table);
        }
        $store->execute($store->missingTablesSql());
        foreach ([self::HELD, 'mbx-a', 'mbx-b'] as $mailbox) {
            PurgeHoldFixtures::seed($this->connection, self::PREFIX, $mailbox, self::SENDS, 1_000);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function modes(): iterable
    {
        yield 'every run asks a hook that keeps the mailbox' => [['hold', 'hold', 'hold', 'hold']];
        yield 'some hooks throw (fail closed)' => [['hold', 'throw', 'hold', 'throw']];
    }

    /**
     * @param list<string> $modes
     */
    #[DataProvider('modes')]
    public function testOverlappingPurgesNeverDeleteAKeptRow(array $modes): void
    {
        $results = $this->race($modes);

        foreach (['send' => self::SENDS, 'send_writer' => self::SENDS, 'send_link' => 2 * self::SENDS] as $table => $rows) {
            self::assertSame($rows, PurgeHoldFixtures::rows($this->connection, self::PREFIX, $table, self::HELD), $table . ' of the held mailbox');
            self::assertSame(0, PurgeHoldFixtures::rows($this->connection, self::PREFIX, $table, 'mbx-a'), $table . ' of mbx-a');
            self::assertSame(0, PurgeHoldFixtures::rows($this->connection, self::PREFIX, $table, 'mbx-b'), $table . ' of mbx-b');
        }
        // Exactly once: the deletions of the overlapping runs add up to the unheld rows.
        self::assertSame(2 * self::SENDS, array_sum(array_map(static fn (array $r): int => $r[0], $results)));
        self::assertSame(4 * self::SENDS, array_sum(array_map(static fn (array $r): int => $r[1], $results)));
        foreach ($results as [, , , $kept, $calls]) {
            self::assertGreaterThan(0, $calls);
            self::assertLessThan(6 * self::SENDS / self::BATCH, $calls, 'asked per batch, never per row');
        }
        self::assertGreaterThan(0, array_sum(array_map(static fn (array $r): int => $r[3], $results)));
    }

    /**
     * @param list<string> $modes
     *
     * @return list<list<int>> per process: sends, links and writers deleted, rows kept, hook calls
     */
    private function race(array $modes): array
    {
        self::assertCount(self::PROCESSES, $modes);
        $startAt   = sprintf('%.6F', microtime(true) + 1.5);
        $processes = [];
        foreach ($modes as $mode) {
            // A CLI test process, not a worker; each run ends by itself (its lock waits are bounded to 10 s).
            $process = proc_open([PHP_BINARY, __DIR__ . '/purge-hold-race-worker.php', $mode, $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout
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
            $results[] = array_map('intval', explode(':', $output));
        }

        return $results;
    }
}
