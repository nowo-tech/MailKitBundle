<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Command\MailboxPurgeCommand;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxPurgeRun;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Mailbox\Port\NoMailboxPurgeHold;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Tests\Support\PurgeHoldFixtures;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use Nowo\MailKitBundle\Tests\Support\RecordingPurgeHold;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function array_keys;
use function count;
use function implode;
use function json_encode;

/**
 * 2.17.0 LH-PURGE-HOOKS on SQLite: a held mailbox keeps its settled sends, writers and tracked links past the
 * retention; the other mailboxes purge as before; the hook is asked once per batch (never per row); a throwing hook
 * keeps the batch (one warning, ids only); the run counts what it kept; the next run asks again.
 */
final class MailboxPurgeHoldTest extends TestCase
{
    private Connection $connection;

    private MockClock $clock;

    private MailboxStore $store;

    private RecordingLogger $log;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $registry         = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnection')->willReturn($this->connection);
        $this->clock = new MockClock('2026-12-29 12:00:00 UTC');
        $this->log   = new RecordingLogger();
        $this->store = new MailboxStore($registry, null, '', $this->clock, $this->log);
        $this->store->execute($this->store->missingTablesSql());
        $old = $this->clock->now()->getTimestamp() - 400 * 86_400;
        foreach (['mbx-held', 'mbx-free', 'mbx-other'] as $mailbox) {
            PurgeHoldFixtures::seed($this->connection, '', $mailbox, 3, $old);
        }
    }

    public function testAHeldMailboxKeepsItsRowsAndTheOthersPurgeAsBefore(): void
    {
        $hold    = new RecordingPurgeHold(['mbx-held']);
        $command = new CommandTester(new MailboxPurgeCommand($this->store, 'P7D', $this->clock, null, 'P365D', 'P30D', false, $hold, $this->log));

        self::assertSame(0, $command->execute([]));
        self::assertSame("6 send row(s) deleted.\n0 writer row(s) deleted.\n12 tracked link row(s) deleted.\n12 row(s) kept.\n", $command->getDisplay());
        self::assertSame([3, 3, 6], $this->counts('mbx-held'));
        self::assertSame([0, 0, 0], $this->counts('mbx-free'));
        self::assertSame([0, 0, 0], $this->counts('mbx-other'));
        $finished = $this->record('Mailbox purge finished.');
        self::assertSame(12, $finished['kept']);
        // The send purge deletes the writers of failed sends with their rows and counts the held ones; the writer
        // retention then finds only those, still next to their send rows, and does not count them again.
        self::assertSame(['sends' => 3, 'writers' => 3, 'links' => 6, 'drafts' => 0], $finished['kept_by_kind']);
        self::assertSame(['sends' => 6, 'drafts' => 0, 'writers' => 0, 'links' => 12], $finished['deleted']);
        // The hold is never named in any log line.
        self::assertStringNotContainsString('hold', (string) json_encode($this->log->records));

        // A lift releases the rows on the next run (no answer kept between runs).
        $hold->held = [];
        self::assertSame(0, $command->execute([]));
        self::assertSame("3 send row(s) deleted.\n0 writer row(s) deleted.\n6 tracked link row(s) deleted.\n0 row(s) kept.\n", $command->getDisplay());
        self::assertSame([0, 0, 0], $this->counts('mbx-held'));
    }

    public function testADryRunCountsWithTheRealConditionsAndWritesNothing(): void
    {
        // 2.19.0: what the dry run announces is what the real run then deletes and keeps.
        $hold    = new RecordingPurgeHold(['mbx-held']);
        $command = new CommandTester(new MailboxPurgeCommand($this->store, 'P7D', $this->clock, null, 'P365D', 'P30D', false, $hold, $this->log));

        self::assertSame(0, $command->execute(['--dry-run' => true]));
        self::assertSame(implode("\n", [
            'Dry run: nothing is deleted.',
            'Mailbox mbx-free: 3 send row(s), drafts not read (use --drafts), 3 writer row(s), 6 tracked link row(s).',
            'Mailbox mbx-held, kept: 3 send row(s), 0 row(s) with a draft, 3 writer row(s), 6 tracked link row(s).',
            'Mailbox mbx-other: 3 send row(s), drafts not read (use --drafts), 3 writer row(s), 6 tracked link row(s).',
            'Total: 6 send row(s), drafts not read (use --drafts), 6 writer row(s), 12 tracked link row(s).',
            '12 row(s) kept.',
            '',
        ]), $command->getDisplay());
        self::assertCount(3, $hold->calls, 'one question per kind');
        foreach (['mbx-held', 'mbx-free', 'mbx-other'] as $mailbox) {
            self::assertSame([3, 3, 6], $this->counts($mailbox));
        }
        $dry = $this->record('Mailbox purge dry run finished.');
        self::assertSame(['sends' => 6, 'writers' => 6, 'links' => 12, 'drafts' => 0], $dry['due']);
        self::assertSame(0, $dry['unreadable']);

        self::assertSame(0, $command->execute([]));
        self::assertSame($dry['kept_by_kind'], $this->record('Mailbox purge finished.')['kept_by_kind']);
        self::assertSame([3, 3, 6], $this->counts('mbx-held'));
        self::assertSame([0, 0, 0], $this->counts('mbx-free'));
        self::assertSame([0, 0, 0], $this->counts('mbx-other'));

        // Nothing left to delete but the kept rows.
        $hold->held = [];
        $this->connection->executeStatement('DELETE FROM mail_kit_mailbox_send');
        $this->connection->executeStatement('DELETE FROM mail_kit_mailbox_send_writer');
        $this->connection->executeStatement('DELETE FROM mail_kit_mailbox_send_link');
        self::assertSame(0, $command->execute(['--dry-run' => true]));
        self::assertSame("Dry run: nothing is deleted.\nTotal: 0 send row(s), drafts not read (use --drafts), 0 writer row(s), 0 tracked link row(s).\n0 row(s) kept.\n", $command->getDisplay());
    }

    public function testADryRunWithoutTheOptionalRetentionsCountsOnlyWhatGoes(): void
    {
        // A sent message keeps its writer; without link retention no link goes.
        $this->connection->executeStatement("UPDATE mail_kit_mailbox_send SET status = 'sent', provider_message_id = idempotency_key WHERE mailbox_id = 'mbx-other'");
        $command = new CommandTester(new MailboxPurgeCommand($this->store, 'P7D', $this->clock));
        self::assertSame(0, $command->execute(['--dry-run' => true, '--mailbox' => 'mbx-other']));
        self::assertStringContainsString("Mailbox mbx-other: 3 send row(s), drafts not read (use --drafts), 0 writer row(s), 0 tracked link row(s).\n", $command->getDisplay());
        self::assertStringNotContainsString('mbx-free', $command->getDisplay());

        // A host without the two tables of 2.11.0.
        $this->connection->executeStatement('DROP TABLE mail_kit_mailbox_send_writer');
        $this->connection->executeStatement('DROP TABLE mail_kit_mailbox_send_link');
        $command = new CommandTester(new MailboxPurgeCommand($this->store, 'P7D', $this->clock, null, 'P365D', 'P30D'));
        self::assertSame(0, $command->execute(['--dry-run' => true]));
        self::assertStringContainsString("Total: 9 send row(s), drafts not read (use --drafts), 0 writer row(s), 0 tracked link row(s).\n", $command->getDisplay());
        self::assertTrue($this->store->knowsMailbox(new MailboxId('mbx-other')));
        self::assertFalse($this->store->knowsMailbox(new MailboxId('mbx-nobody')));
    }

    public function testADryRunReadsEveryPageOfMailboxes(): void
    {
        // Pages of 500 mailboxes, and ids that PHP turns into integer keys.
        $this->connection->executeStatement('DELETE FROM mail_kit_mailbox_send_writer');
        $this->connection->executeStatement('DELETE FROM mail_kit_mailbox_send_link');
        $this->connection->executeStatement('DELETE FROM mail_kit_mailbox_send');
        for ($i = 1000; $i < 1501; ++$i) {
            PurgeHoldFixtures::seed($this->connection, '', (string) $i, 1, 0);
        }
        $hold = new RecordingPurgeHold(['1500']);
        $run  = new MailboxPurgeRun($hold, dryRun: true);
        $this->store->previewPurge($this->clock->now()->getTimestamp(), false, null, null, $run);

        $preview = $run->preview();
        self::assertCount(501, $preview);
        self::assertSame(1, $preview[1499]['due']['sends']);
        self::assertSame([0, 1], [$preview[1500]['due']['sends'], $preview[1500]['kept']['sends']]);
        self::assertSame(['sends' => 1, 'writers' => 1, 'links' => 0, 'drafts' => 0], $run->keptByKind());
        self::assertCount(4, $hold->calls, 'two pages for the sends and two for the writers');
    }

    public function testOneMailboxIsPurgedAlone(): void
    {
        $command = new CommandTester(new MailboxPurgeCommand($this->store, 'P7D', $this->clock, null, 'P365D', 'P30D'));
        self::assertSame(0, $command->execute(['--mailbox' => 'mbx-free']));
        self::assertSame("3 send row(s) deleted.\n0 writer row(s) deleted.\n6 tracked link row(s) deleted.\n0 row(s) kept.\n", $command->getDisplay());
        self::assertSame([0, 0, 0], $this->counts('mbx-free'));
        self::assertSame([3, 3, 6], $this->counts('mbx-held'));
        self::assertSame([3, 3, 6], $this->counts('mbx-other'));

        // The writers left by their own retention, of that mailbox only.
        $this->connection->executeStatement('DELETE FROM mail_kit_mailbox_send');
        self::assertSame(0, $command->execute(['--mailbox' => 'mbx-held']));
        self::assertStringContainsString('3 writer row(s) deleted.', $command->getDisplay());
        self::assertSame([0, 3, 6], $this->counts('mbx-other'));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function refusedMailboxes(): iterable
    {
        yield 'empty (an unset variable), never every mailbox' => ['', 'A mailbox id must be'];
        yield 'malformed' => ['<b>mbx free</b>', 'A mailbox id must be'];
        yield 'unknown' => ['mbx-nobody', 'Unknown mailbox: MailKit has no rows for this id; nothing was cleaned.'];
        yield 'another case is another mailbox' => ['MBX-FREE', 'Unknown mailbox'];
    }

    #[DataProvider('refusedMailboxes')]
    public function testARefusedMailboxExits2AndCleansNothing(string $id, string $message): void
    {
        foreach ([[], ['--dry-run' => true]] as $options) {
            $command = new CommandTester(new MailboxPurgeCommand($this->store, 'P7D', $this->clock, null, 'P365D', 'P30D'));
            self::assertSame(Command::INVALID, $command->execute(['--mailbox' => $id] + $options));
            self::assertStringContainsString($message, $command->getDisplay());
            self::assertStringNotContainsString('deleted', $command->getDisplay());
            self::assertSame([3, 3, 6], $this->counts('mbx-free'));
        }
    }

    public function testTheHookIsAskedOncePerBatchNeverPerRow(): void
    {
        $hold    = new RecordingPurgeHold(['mbx-held'], answerUnknown: true);
        $run     = new MailboxPurgeRun($hold);
        $before  = $this->clock->now()->getTimestamp();
        $deleted = $this->store->purgeSends($before, 2, false, $run);

        self::assertSame(6, $deleted);
        self::assertSame(3, $run->keptByKind()['sends']);
        self::assertSame(3, $run->keptByKind()['writers'], 'the writers the send purge would have deleted');
        foreach ($hold->calls as $call) {
            self::assertLessThanOrEqual(2, count($call));
        }
        // Writers: one call per batch of mailboxes; sends: one per batch of rows, the held mailbox skipped once kept.
        self::assertGreaterThanOrEqual(3, count($hold->calls));
        self::assertLessThan(9, count($hold->calls), 'never one call per row');
        self::assertSame([3, 3, 6], $this->counts('mbx-held'));
        self::assertSame(12, $this->store->purgeTrackedLinks($before, 3, $run));
        self::assertSame(6, $run->keptByKind()['links']);
        self::assertSame(0, $this->store->purgeWriters($before, $run, 1));
        self::assertSame(3, $run->keptByKind()['writers'], 'not counted twice');
        // Once their send rows are gone (a lift, then a hold again), the retention counts the writers it keeps.
        $this->connection->executeStatement("DELETE FROM mail_kit_mailbox_send WHERE mailbox_id = 'mbx-held'");
        self::assertSame(0, $this->store->purgeWriters($before, $run, 1));
        self::assertSame(6, $run->keptByKind()['writers']);
        self::assertSame(15, $run->kept());
    }

    public function testAThrowingHookKeepsTheBatchAndTheRunGoesOn(): void
    {
        $hold    = new RecordingPurgeHold(throw: true);
        $command = new CommandTester(new MailboxPurgeCommand($this->store, 'P7D', $this->clock, null, 'P365D', 'P30D', false, $hold, $this->log));

        self::assertSame(0, $command->execute([]));
        self::assertSame("0 send row(s) deleted.\n0 writer row(s) deleted.\n0 tracked link row(s) deleted.\n36 row(s) kept.\n", $command->getDisplay());
        foreach (['mbx-held', 'mbx-free', 'mbx-other'] as $mailbox) {
            self::assertSame([3, 3, 6], $this->counts($mailbox));
        }
        $warnings = [];
        foreach ($this->log->records as $record) {
            if ($record['message'] === 'Mailbox purge hold hook failed; the batch is kept.') {
                $warnings[] = $record;
                self::assertSame('warning', $record['level']);
                self::assertSame(['bundle', 'mailboxes', 'error'], array_keys($record['context']));
            }
        }
        self::assertCount(count($hold->calls), $warnings, 'one warning per failed batch');
        self::assertStringNotContainsString('secret detail', (string) json_encode($this->log->records));
    }

    public function testWithoutAHookNothingIsKept(): void
    {
        $run = new MailboxPurgeRun();
        self::assertSame([], $run->held([]));
        self::assertSame([], $run->held(['mbx-held']), 'no connection: no savepoint');
        self::assertSame([], (new NoMailboxPurgeHold())->heldMailboxes(['mbx-held']));
        self::assertSame(9, $this->store->purgeSends($this->clock->now()->getTimestamp()));
        self::assertSame(18, $this->store->purgeTrackedLinks($this->clock->now()->getTimestamp()));
        self::assertSame(0, $this->store->purgeWriters($this->clock->now()->getTimestamp()));
        self::assertSame(0, $run->kept());
    }

    /**
     * @return list<int> sends, writers, links
     */
    private function counts(string $mailbox): array
    {
        return [
            PurgeHoldFixtures::rows($this->connection, '', 'send', $mailbox),
            PurgeHoldFixtures::rows($this->connection, '', 'send_writer', $mailbox),
            PurgeHoldFixtures::rows($this->connection, '', 'send_link', $mailbox),
        ];
    }

    /**
     * @return array<mixed>
     */
    private function record(string $message): array
    {
        foreach ($this->log->records as $record) {
            if ($record['message'] === $message) {
                return $record['context'];
            }
        }
        self::fail('No log record "' . $message . '".');
    }
}
