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
use Nowo\MailKitBundle\Tests\Support\PurgeHoldFixtures;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use Nowo\MailKitBundle\Tests\Support\RecordingPurgeHold;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

use function array_keys;
use function count;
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
