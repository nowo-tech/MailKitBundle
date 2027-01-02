<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Concurrency;

use Closure;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Nowo\MailKitBundle\Mailbox\Contract\MailboxPurgeHoldInterface;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSendOptions;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Command\MailboxPurgeCommand;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxPurgeRun;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Tests\Support\Health\HealthDatabase;
use Nowo\MailKitBundle\Tests\Support\MailboxGraphFake;
use Nowo\MailKitBundle\Tests\Support\MailboxHarness;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use Nowo\MailKitBundle\Tests\Support\PurgeHoldFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Response\MockResponse;

use function array_filter;
use function array_keys;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;

/**
 * 2.17.0 LH-PURGE-HOOKS, audit ZRX-L1 to L4 and I4: the answers and failures of a host purge hold hook, on every
 * supported database (SQLite by default; `MAIL_KIT_TEST_DATABASE_URL` in CI and `make test-race-db`).
 */
#[Group('database')]
final class MailboxPurgeHoldDatabaseTest extends TestCase
{
    use MailboxHarness;

    private const PREFIX = 'hold_db_';

    private int $old;

    protected function setUp(): void
    {
        $connection = HealthDatabase::connect();
        foreach (['mail_kit_mailbox_held', 'mail_kit_mailbox_send_link', 'mail_kit_mailbox_send_writer', 'mail_kit_mailbox_send', 'mail_kit_mailbox_subscription', 'mail_kit_mailbox_cursor', 'mail_kit_mailbox'] as $table) {
            $connection->executeStatement('DROP TABLE IF EXISTS ' . self::PREFIX . $table);
        }
        $this->harness(prefix: self::PREFIX, sendOptions: new MailboxSendOptions(staleClaimSeconds: 120, maxAttempts: 3), connection: $connection);
        $this->old = $this->clock->now()->getTimestamp() - 400 * 86_400;
    }

    protected function tearDown(): void
    {
        $this->mailboxConnection->close();
    }

    public function testIntegerIdsAreKeptLikeTheirStrings(): void
    {
        // ZRX-L1: array_keys() of a map keyed by numeric ids, or an integer column, answers integers.
        foreach (['12', '34', '56'] as $mailbox) {
            PurgeHoldFixtures::seed($this->mailboxConnection, self::PREFIX, $mailbox, 2, $this->old);
        }
        // 99 was not asked: ignored.
        $display = $this->purge(static fn (): array => [...array_keys(['12' => true]), '34', 99]);

        self::assertSame("2 send row(s) deleted.\n0 writer row(s) deleted.\n4 tracked link row(s) deleted.\n16 row(s) kept.\n", $display);
        self::assertSame([2, 2, 4], $this->counts('12'));
        self::assertSame([2, 2, 4], $this->counts('34'));
        self::assertSame([0, 0, 0], $this->counts('56'));
        self::assertSame([], $this->warnings());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function otherTypes(): iterable
    {
        yield 'float' => [12.0];
        yield 'null' => [null];
        yield 'bool (a map returned instead of its keys)' => [true];
        yield 'array' => [['12']];
        yield 'object' => [new stdClass()];
    }

    #[DataProvider('otherTypes')]
    public function testAnyOtherTypeOfIdKeepsTheBatchAndWarns(mixed $id): void
    {
        foreach (['12', '34'] as $mailbox) {
            PurgeHoldFixtures::seed($this->mailboxConnection, self::PREFIX, $mailbox, 2, $this->old);
        }
        $display = $this->purge(static fn (): array => ['12', $id]);

        self::assertStringContainsString('0 send row(s) deleted.', $display);
        self::assertStringContainsString('16 row(s) kept.', $display);
        self::assertSame([2, 2, 4], $this->counts('12'));
        self::assertSame([2, 2, 4], $this->counts('34'));
        $warnings = $this->warnings();
        self::assertNotSame([], $warnings);
        self::assertSame(['12', '34'], $warnings[0]['mailboxes']);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function firstAnswers(): iterable
    {
        yield 'the first call throws' => [true];
        yield 'the first call holds' => [false];
    }

    #[DataProvider('firstAnswers')]
    public function testAMailboxKeptInTheWriterPassKeepsItsSendsInTheSameRun(bool $throw): void
    {
        // ZRX-L2: a send deleted while its writer was kept left a writer without the message id, for good.
        $this->send('mbx-a', 'key-sent-0000001', 'sent', 'MSG-1', $this->old, $this->old);
        $this->send('mbx-a', 'key-fail-0000001', 'failed', null, $this->old, $this->old);
        $calls = 0;
        $run   = new MailboxPurgeRun(self::hook(static function (array $ids) use (&$calls, $throw): array {
            if (++$calls > 1) {
                return [];
            }

            return $throw ? throw new RuntimeException('hold service down') : $ids;
        }), $this->log);
        $before = $this->clock->now()->getTimestamp();

        self::assertSame(0, $this->mailboxStore->purgeSends($before, 500, false, $run));
        self::assertSame(1, $calls, 'not asked again in the send pass');
        self::assertSame([2, 2, 0], $this->counts('mbx-a'));
        self::assertSame(['sends' => 2, 'writers' => 1, 'links' => 0, 'drafts' => 0], $run->keptByKind());

        // The next run: both sends go, the writer of the sent message has its id, the other one is deleted.
        self::assertSame(2, $this->mailboxStore->purgeSends($before, 500, false, new MailboxPurgeRun()));
        self::assertSame(['MSG-1'], $this->mailboxConnection->fetchFirstColumn('SELECT provider_message_id FROM ' . self::PREFIX . 'mail_kit_mailbox_send_writer'));
    }

    public function testAHoldPlacedDuringTheProviderCallKeepsTheDraft(): void
    {
        // ZRX-L3: the answer for the batch is not enough, the provider calls take time.
        $this->activeMailbox('mbx-ana');
        foreach (['DRAFT-1', 'DRAFT-2', 'DRAFT-3'] as $i => $draft) {
            $this->draft('mbx-ana', $draft, $this->old + $i);
        }
        $held                  = [];
        $this->graph->override = static function (string $method, string $path) use (&$held): ?MockResponse {
            if ($method === 'GET' && str_contains($path, 'DRAFT-2')) {
                $held = ['mbx-ana'];
            }

            return null;
        };
        $display = $this->purge(static function () use (&$held): array {
            return $held;
        }, true);

        self::assertSame(['DRAFT-1'], $this->graph->deleted);
        self::assertStringContainsString('1 leftover draft(s) deleted.', $display);
        self::assertStringContainsString("\n3 row(s) kept.\n", $display, 'two drafts, and the send row whose draft was deleted before the hold');
        self::assertSame(['DRAFT-2', 'DRAFT-3'], $this->mailboxConnection->fetchFirstColumn('SELECT provider_message_id FROM ' . self::PREFIX . 'mail_kit_mailbox_send WHERE provider_message_id IS NOT NULL ORDER BY provider_message_id'));

        // The lift releases them on the next run.
        $this->graph->override = null;
        self::assertStringContainsString('2 leftover draft(s) deleted.', $this->purge(static fn (): array => [], true));
        self::assertSame(['DRAFT-1', 'DRAFT-2', 'DRAFT-3'], $this->graph->deleted);
    }

    public function testManyHeldDraftsDoNotBlockTheOtherMailboxes(): void
    {
        // ZRX-L3: a batch is the 500 oldest rows.
        $this->activeMailbox('mbx-ana');
        for ($i = 0; $i < 500; ++$i) {
            $this->draft('mbx-held', sprintf('HELD-%04d', $i), $this->old);
        }
        $this->draft('mbx-ana', 'DRAFT-1', $this->old + 1);
        $display = $this->purge(static fn (): array => ['mbx-held'], true);

        self::assertSame(['DRAFT-1'], $this->graph->deleted);
        self::assertStringContainsString('1 leftover draft(s) deleted.', $display);
        self::assertStringContainsString("500 row(s) kept.\n", $display);
        self::assertSame(500, $this->counts('mbx-held')[0]);
    }

    public function testManyDraftsOfAnUnreadableMailboxDoNotBlockTheOtherMailboxes(): void
    {
        // 2.18.1: the directory throws for one mailbox (a numeric id, an integer as an array key) with the 501 oldest rows.
        $this->activeMailbox('12');
        $this->activeMailbox('mbx-ana');
        $this->activeMailbox('mbx-held');
        for ($i = 0; $i <= 500; ++$i) {
            $this->draft('12', sprintf('FAIL-%04d', $i), $this->old);
        }
        $this->draft('mbx-held', 'HELD-1', $this->old + 1);
        $this->draft('mbx-ana', 'DRAFT-1', $this->old + 2);
        $this->ports->beforeMailbox = static fn (MailboxId $id): null => $id->value === '12' ? throw new RuntimeException('ana@example.com') : null;

        $command = new CommandTester(new MailboxPurgeCommand($this->mailboxStore, 'P7D', $this->clock, $this->sender, holds: self::hook(static fn (): array => ['mbx-held']), logger: $this->log));
        self::assertSame(1, $command->execute(['--drafts' => true]));
        self::assertSame("1 leftover draft(s) deleted.\n1 send row(s) deleted.\n1 row(s) kept.\n1 mailbox(es) failed; see the log.\n", $command->getDisplay());
        self::assertSame(['DRAFT-1'], $this->graph->deleted);
        self::assertSame([501, 1, 0], [$this->counts('12')[0], $this->counts('mbx-held')[0], $this->counts('mbx-ana')[0]]);
        self::assertCount(1, array_filter($this->log->records, static fn (array $record): bool => str_starts_with($record['message'], 'Mailbox orphan drafts not deleted')), 'one line for 501 rows');

        // The directory answers again: the next runs delete them, a batch at a time.
        $this->ports->beforeMailbox = null;
        self::assertStringContainsString('500 leftover draft(s) deleted.', $this->purge(static fn (): array => [], true));
        self::assertStringContainsString('2 leftover draft(s) deleted.', $this->purge(static fn (): array => [], true));
        self::assertSame([0, 0], [$this->counts('12')[0], $this->counts('mbx-held')[0]]);
    }

    public function testADraftThatCannotBeReadIsNotAskedForAgain(): void
    {
        $this->activeMailbox('mbx-ana');
        $this->draft('mbx-ana', 'DRAFT-1', $this->old);
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'GET' && str_contains($path, 'DRAFT-1') ? MailboxGraphFake::json([], 500) : null;
        $calls                 = 0;
        $run                   = new MailboxPurgeRun(self::hook(static function () use (&$calls): array {
            ++$calls;

            return [];
        }), $this->log);

        self::assertSame(0, $this->sender->purgeOrphanDrafts($this->clock->now()->getTimestamp(), $run));
        self::assertSame(1, $calls, 'only for the batch: there is nothing to delete');
        self::assertSame([], $this->graph->deleted);
        self::assertSame('DRAFT-1', $this->mailboxConnection->fetchOne('SELECT provider_message_id FROM ' . self::PREFIX . 'mail_kit_mailbox_send'));
        self::assertSame(0, $run->kept());
    }

    public function testAHookWhoseOwnSqlFailsKeepsTheBatchAndTheRunGoesOn(): void
    {
        // ZRX-L4: on PostgreSQL the failed statement aborts the transaction (25P02) unless it ran in a savepoint.
        PurgeHoldFixtures::seed($this->mailboxConnection, self::PREFIX, 'mbx-a', 3, $this->old);
        $connection = $this->mailboxConnection;
        $calls      = 0;
        $display    = $this->purge(static function () use ($connection, &$calls): array {
            ++$calls;

            return $connection->fetchFirstColumn('SELECT mailbox_id FROM hold_db_no_such_table');
        });

        self::assertSame("0 send row(s) deleted.\n0 writer row(s) deleted.\n0 tracked link row(s) deleted.\n12 row(s) kept.\n", $display);
        self::assertSame([3, 3, 6], $this->counts('mbx-a'));
        self::assertCount($calls, $this->warnings());
        self::assertFalse($connection->isTransactionActive());

        // The connection is usable: the next run deletes.
        self::assertStringContainsString("0 row(s) kept.\n", $this->purge(static fn (): array => []));
        self::assertSame([0, 0, 0], $this->counts('mbx-a'));
    }

    public function testAFailingHookLeavesAHostTransactionUsable(): void
    {
        PurgeHoldFixtures::seed($this->mailboxConnection, self::PREFIX, 'mbx-a', 3, $this->old);
        $connection = $this->mailboxConnection;
        $run        = new MailboxPurgeRun(self::hook(static fn (): array => $connection->fetchFirstColumn('SELECT mailbox_id FROM hold_db_no_such_table')), $this->log);
        $connection->beginTransaction();
        $this->send('mbx-host', 'key-host-0000001', 'sent', 'MSG-9', $this->old + 500 * 86_400, $this->old);

        self::assertSame(0, $this->mailboxStore->purgeSends($this->clock->now()->getTimestamp(), 500, false, $run));
        self::assertSame(1, $connection->getTransactionNestingLevel());
        $connection->commit();
        self::assertSame([1, 1, 0], $this->counts('mbx-host'), 'what the host wrote before is committed');
        self::assertSame([3, 3, 6], $this->counts('mbx-a'));
    }

    public function testAHookThatHidesItsSqlFailureNeverBreaksTheRun(): void
    {
        PurgeHoldFixtures::seed($this->mailboxConnection, self::PREFIX, 'mbx-a', 3, $this->old);
        $connection = $this->mailboxConnection;
        $this->purge(static function () use ($connection): array {
            try {
                return $connection->fetchFirstColumn('SELECT mailbox_id FROM hold_db_no_such_table');
            } catch (DbalException) {
                return [];
            }
        });

        // PostgreSQL has aborted the transaction: the answer cannot be trusted, so the batch is kept (fail closed).
        $aborted = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        self::assertSame($aborted ? [3, 3, 6] : [0, 0, 0], $this->counts('mbx-a'));
        self::assertSame($aborted, $this->warnings() !== []);
    }

    public function testAHookThatLosesTheTransactionStopsTheRunAndNothingIsDeleted(): void
    {
        // As after a deadlock in the hook on MySQL or MariaDB: the transaction and its savepoints are gone.
        PurgeHoldFixtures::seed($this->mailboxConnection, self::PREFIX, 'mbx-a', 3, $this->old);
        $connection = $this->mailboxConnection;

        try {
            $this->purge(static function () use ($connection): array {
                $connection->close();

                return [];
            });
            self::fail('The lost transaction must be reported.');
        } catch (DbalException) {
            self::assertFalse($connection->isTransactionActive());
        }
        self::assertSame([3, 3, 6], $this->counts('mbx-a'));
    }

    public function testAHeldWriterPastItsRetentionIsCountedOnce(): void
    {
        // ZRX-I4: the send row not yet due (the send purge does not count the writer), due with a provider id (it would
        // only have given the writer that id), due without one (counted there), and gone.
        $recent = $this->clock->now()->getTimestamp() - 3_600;
        $this->send('mbx-a', 'key-recent-00001', 'sent', 'MSG-1', $recent, $this->old);
        $this->send('mbx-a', 'key-sent-0000001', 'sent', 'MSG-2', $this->old, $this->old);
        $this->send('mbx-a', 'key-fail-0000001', 'failed', null, $this->old, $this->old);
        $this->send('mbx-a', 'key-gone-0000001', 'sent', 'MSG-3', $this->old, $this->old);
        $this->mailboxConnection->executeStatement('DELETE FROM ' . self::PREFIX . "mail_kit_mailbox_send WHERE idempotency_key = 'key-gone-0000001'");

        $display = $this->purge(static fn (array $ids): array => $ids);
        self::assertStringContainsString("6 row(s) kept.\n", $display, '2 sends and 4 writers');
        self::assertSame([3, 4, 0], $this->counts('mbx-a'));
    }

    public function testADryRunAnnouncesWhatTheRunThenDeletesOnEveryDatabase(): void
    {
        // 2.19.0. Ids are compared exactly: mbx-a and MBX-A are two mailboxes, and 12 is an id like any other.
        foreach (['mbx-a', 'MBX-A', '12'] as $mailbox) {
            PurgeHoldFixtures::seed($this->mailboxConnection, self::PREFIX, $mailbox, 3, $this->old);
        }
        $recent = $this->clock->now()->getTimestamp() - 3_600;
        $this->send('mbx-a', 'key-recent-00001', 'sent', 'MSG-1', $recent, $this->old);
        $this->send('mbx-a', 'key-sent-0000001', 'sent', 'MSG-2', $this->old, $recent);
        $hook    = static fn (): array => ['12'];
        $display = $this->purge($hook, options: ['--dry-run' => true]);
        self::assertStringContainsString('Mailbox mbx-a: 4 send row(s), drafts not read (use --drafts), 4 writer row(s), 6 tracked link row(s).', $display);
        self::assertStringContainsString('Mailbox MBX-A: 3 send row(s), drafts not read (use --drafts), 3 writer row(s), 6 tracked link row(s).', $display);
        self::assertStringContainsString('Mailbox 12, kept: 3 send row(s), 0 row(s) with a draft, 3 writer row(s), 6 tracked link row(s).', $display);
        self::assertSame([5, 5, 6], $this->counts('mbx-a'), 'nothing was deleted');

        // One mailbox first, then the others: the rows announced are the rows that go.
        $this->purge($hook, options: ['--mailbox' => 'mbx-a']);
        self::assertSame([1, 1, 0], $this->counts('mbx-a'));
        self::assertSame([3, 3, 6], $this->counts('MBX-A'));
        $this->purge($hook);
        self::assertSame([0, 0, 0], $this->counts('MBX-A'));
        self::assertSame([3, 3, 6], $this->counts('12'));
    }

    public function testADryRunDoesNotWaitForRowsAnotherConnectionHolds(): void
    {
        if ($this->mailboxConnection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite has no row locks.');
        }
        PurgeHoldFixtures::seed($this->mailboxConnection, self::PREFIX, 'mbx-a', 2, $this->old);
        $other = HealthDatabase::connect();
        $other->beginTransaction();

        try {
            $other->executeStatement('UPDATE ' . self::PREFIX . 'mail_kit_mailbox_send SET attempts = attempts + 1');
            self::assertStringContainsString('Total: 2 send row(s)', $this->purge(static fn (): array => [], options: ['--dry-run' => true]));
        } finally {
            $other->rollBack();
            $other->close();
        }
    }

    /**
     * Runs the purge command with this hook; returns its output.
     *
     * @param Closure(list<string>): array<mixed> $answer
     * @param array<string, bool|string> $options
     */
    private function purge(Closure $answer, bool $drafts = false, array $options = []): string
    {
        $command = new CommandTester(new MailboxPurgeCommand($this->mailboxStore, 'P7D', $this->clock, $this->sender, 'P365D', 'P30D', false, self::hook($answer), $this->log));
        self::assertSame(0, $command->execute(($drafts ? ['--drafts' => true] : []) + $options));

        return $command->getDisplay();
    }

    /**
     * @param Closure(list<string>): array<mixed> $answer
     */
    private static function hook(Closure $answer): MailboxPurgeHoldInterface
    {
        return new class($answer) implements MailboxPurgeHoldInterface {
            public function __construct(private readonly Closure $answer)
            {
            }

            public function heldMailboxes(array $mailboxIds): array
            {
                return ($this->answer)($mailboxIds);
            }
        };
    }

    private function send(string $mailbox, string $key, string $status, ?string $message, int $updatedAt, int $recordedAt): void
    {
        $this->mailboxConnection->insert(self::PREFIX . 'mail_kit_mailbox_send', ['mailbox_id' => $mailbox, 'idempotency_key' => $key, 'payload_hash' => 'h', 'status' => $status, 'claim_token' => 't', 'provider_message_id' => $message, 'attempts' => 1, 'row_version' => 0, 'claimed_at' => $updatedAt, 'updated_at' => $updatedAt]);
        $this->mailboxConnection->insert(self::PREFIX . 'mail_kit_mailbox_send_writer', ['mailbox_id' => $mailbox, 'idempotency_key' => $key, 'writer_id' => 'u-1', 'writer_name' => 'Ana', 'recorded_at' => $recordedAt]);
    }

    private function draft(string $mailbox, string $draft, int $updatedAt): void
    {
        $this->mailboxConnection->insert(self::PREFIX . 'mail_kit_mailbox_send', ['mailbox_id' => $mailbox, 'idempotency_key' => 'key-' . $draft, 'payload_hash' => 'h', 'status' => 'released', 'claim_token' => 't', 'provider_message_id' => $draft, 'attempts' => 1, 'row_version' => 0, 'claimed_at' => $updatedAt, 'updated_at' => $updatedAt]);
        $this->graph->messages[$draft] = MailboxGraphFake::message($draft, ['isDraft' => true]);
    }

    private function activeMailbox(string $mailbox): void
    {
        $this->ports->add(MemoryMailboxPorts::settings($mailbox, 'ana@example.com', ['inbox']));
        $this->mailboxStore->insertMailbox(new MailboxId($mailbox), MailboxProvider::Graph);
    }

    /**
     * @return list<int> sends, writers, links
     */
    private function counts(string $mailbox): array
    {
        return [
            PurgeHoldFixtures::rows($this->mailboxConnection, self::PREFIX, 'send', $mailbox),
            PurgeHoldFixtures::rows($this->mailboxConnection, self::PREFIX, 'send_writer', $mailbox),
            PurgeHoldFixtures::rows($this->mailboxConnection, self::PREFIX, 'send_link', $mailbox),
        ];
    }

    /**
     * @return list<array<mixed>> the contexts of the "batch is kept" warnings
     */
    private function warnings(): array
    {
        $contexts = [];
        foreach ($this->log->records as $record) {
            if ($record['level'] === 'warning' && str_ends_with($record['message'], 'the batch is kept.')) {
                $contexts[] = $record['context'];
            }
        }

        return $contexts;
    }
}
