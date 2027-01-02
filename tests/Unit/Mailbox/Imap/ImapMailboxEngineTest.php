<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSender;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSendOptions;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncEngine;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncOptions;
use Nowo\MailKitBundle\Mailbox\Event\MailboxResyncedEvent;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Html\MailHtmlSanitizer;
use Nowo\MailKitBundle\Mailbox\Html\RemoteImages;
use Nowo\MailKitBundle\Mailbox\Imap\ImapHostGuard;
use Nowo\MailKitBundle\Mailbox\Imap\ImapMailboxGateway;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\FetchMailboxMessage;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\MailboxMessageHandler;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\SyncMailboxFolder;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Mailbox\Value\ExclusionDecision;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxSettings;
use Nowo\MailKitBundle\Mailbox\Value\MailboxStatus;
use Nowo\MailKitBundle\Mailbox\Value\MessageEnvelope;
use Nowo\MailKitBundle\Mailbox\Value\MessageOrigin;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingKind;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingMailboxMail;
use Nowo\MailKitBundle\Mailbox\Value\ProviderCall;
use Nowo\MailKitBundle\Mailbox\Value\ProviderMessageId;
use Nowo\MailKitBundle\Mailbox\Value\SyncedMessage;
use Nowo\MailKitBundle\Sender\MailAddress;
use Nowo\MailKitBundle\Tests\Support\Imap\InMemoryImapServer;
use Nowo\MailKitBundle\Tests\Support\ImapMessages;
use Nowo\MailKitBundle\Tests\Support\MemoryImapAccounts;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use Nowo\MailKitBundle\Tests\Support\RecordingBus;
use Nowo\MailKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use Nowo\MailKitBundle\Tests\Support\StorageFailures;
use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookupInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Throwable;

use function array_keys;
use function array_map;
use function array_shift;
use function array_values;

use const DNS_A;

/**
 * 2.12.0 IMAP mailbox in the engine: swept (no subscription), raw MIME to the sink, \Seen + move only after the sink
 * answered, an excluded message is left alone, a new UIDVALIDITY resyncs, a second delivery acknowledges nothing,
 * sending through the mailbox is refused (SMTP instead).
 */
final class ImapMailboxEngineTest extends TestCase
{
    private MailboxStore $store;

    private InMemoryImapServer $server;

    private MemoryMailboxPorts $ports;

    private RecordingBus $bus;

    private RecordingEventDispatcher $events;

    private MailboxSyncEngine $engine;

    private MailboxMessageHandler $handler;

    private MailboxSender $sender;

    private MailboxId $ana;

    private MemoryImapAccounts $accounts;

    protected function setUp(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $registry   = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnection')->willReturn($connection);
        $clock       = new MockClock('2026-12-15 12:00:00 UTC');
        $log         = new RecordingLogger();
        $this->store = new MailboxStore($registry, null, '', $clock, $log);
        $this->store->execute($this->store->missingTablesSql());
        $this->server = new InMemoryImapServer('inbox@example.com', 'secret');
        $this->ports  = (new MemoryMailboxPorts())->add(new MailboxSettings(new MailboxId('mbx-ana'), MailboxProvider::Imap, 'inbox@example.com', [FolderRef::inbox()]));
        $this->bus    = new RecordingBus();
        $this->events = new RecordingEventDispatcher();
        $dns          = $this->createStub(HostnameDnsLookupInterface::class);
        $dns->method('dnsGetRecord')->willReturnCallback(static fn (string $host, int $type): array => $type === DNS_A ? [['ip' => '93.184.215.14']] : []);
        $this->accounts = (new MemoryImapAccounts())->add('mbx-ana', MemoryImapAccounts::account());
        $gateway        = new ImapMailboxGateway(
            $this->server,
            $this->accounts,
            new ImapHostGuard([], false, $dns),
            new GraphMessageNormalizer(new MailHtmlSanitizer(RemoteImages::Blocked)),
            logger: $log,
        );
        $this->engine = new MailboxSyncEngine(
            $this->store,
            $this->ports,
            $this->ports,
            $this->ports,
            $this->ports,
            $this->ports,
            ['imap' => $gateway],
            $this->bus,
            new MailboxSyncOptions(notificationUrl: 'https://app.example.com/hooks/mail-kit/v1/mailbox/graph'),
            $this->events,
            $clock,
            $log,
        );
        $options       = new MailboxSendOptions();
        $this->sender  = new MailboxSender($this->engine, $this->store, $this->bus, $options, $clock, $log);
        $this->handler = new MailboxMessageHandler($this->engine, $this->bus, $log, $this->sender, $options->sentCopyAttempts, $options->sentCopyDelayMs, ($options->staleClaimSeconds + 1) * 1000);
        $this->ana     = new MailboxId('mbx-ana');
    }

    public function testMessagesReachTheSinkThenAreFlaggedAndMoved(): void
    {
        $date = new DateTimeImmutable('2026-12-15 09:00 UTC');
        $this->server->deliver('INBOX', ImapMessages::text('one', 'first', 'Pedro <pedro@example.org>', 'one@example.org'), [], $date);
        $this->server->deliver('INBOX', ImapMessages::rich(), [], $date);
        $this->server->deliver('INBOX', ImapMessages::text('spam', 'x', 'news@spam.example', 'spam@example.org'), [], $date);
        $this->ports->policy = static fn (MessageEnvelope $e): ExclusionDecision => $e->from?->email === 'news@spam.example' ? ExclusionDecision::exclude('spam-domain') : ExclusionDecision::keep();

        $status = $this->engine->start($this->ana);
        self::assertSame(MailboxStatus::Active, $status->status);
        self::assertSame(MailboxProvider::Imap, $status->provider);
        self::assertSame([], $this->store->subscriptions($this->ana), 'no change notifications: swept only');
        self::assertSame([], $this->drain());

        $stored = array_values($this->ports->stored);
        self::assertCount(2, $stored);
        self::assertSame(['one', 'Re: ñandú'], array_map(static fn (SyncedMessage $m): string => $m->subject, $stored));
        self::assertSame(ImapMessages::rich(), $stored[1]->rawMime);
        self::assertCount(2, $stored[1]->attachments);
        self::assertSame([3], array_keys($this->server->messages('INBOX')), 'the excluded message stays, unread');
        self::assertSame([], $this->server->messages('INBOX')[3]['flags']);
        self::assertCount(2, $this->server->messages('Processed'));
        foreach ($this->server->messages('Processed') as $message) {
            self::assertSame(['\Seen'], $message['flags']);
        }
        self::assertSame(0, $this->server->open, 'every connection closed (worker mode)');

        // The same fetch again (a redelivered Messenger message): the message is gone, nothing acknowledged twice.
        $this->server->log     = [];
        $this->bus->messages[] = new FetchMailboxMessage('mbx-ana', 'inbox', '1-1');
        self::assertSame([], $this->drain());
        self::assertNotContains('move 1 Processed', $this->server->log);
        self::assertCount(2, $this->server->messages('Processed'));
    }

    public function testAnObserverConflictAfterTheMoveKeepsTheStoredMessage(): void
    {
        // 2.19.0: the fetch runs in a transaction of the host; the sink and the observer write on the same connection.
        $connection = $this->store->connection();
        $connection->executeStatement('CREATE TABLE host_message (id VARCHAR(64) NOT NULL PRIMARY KEY)');
        $this->ports->beforeStore = static function (SyncedMessage $message) use ($connection): void {
            $connection->insert('host_message', ['id' => $message->id->value]);
        };
        $this->engine->start($this->ana);
        self::assertSame([], $this->drain());
        $this->server->deliver('INBOX', ImapMessages::text('one'), [], new DateTimeImmutable('2026-12-15 09:00 UTC'));

        // Before the move the conflict stops the fetch, and the rollback loses nothing: the message is still in the folder.
        $failsOn                   = 'get_message';
        $this->ports->beforeCalled = static function (ProviderCall $call) use (&$failsOn): void {
            if ($call->operation === $failsOn) {
                throw StorageFailures::lockWaitTimeout();
            }
        };
        $connection->beginTransaction();
        $thrown = false;

        try {
            $this->engine->fetchMessage($this->ana, 'inbox', new ProviderMessageId('1-1'), MessageOrigin::Sync);
        } catch (Throwable) {
            $thrown = true;
        }
        $connection->rollBack();
        self::assertTrue($thrown);
        self::assertCount(1, $this->server->messages('INBOX'));

        // After the move it does not: the message is stored after the commit.
        $failsOn = 'acknowledge';
        $connection->beginTransaction();
        $this->engine->fetchMessage($this->ana, 'inbox', new ProviderMessageId('1-1'), MessageOrigin::Sync);
        $connection->commit();
        self::assertSame(['1-1'], $connection->fetchFirstColumn('SELECT id FROM host_message'));
        self::assertSame([], $this->server->messages('INBOX'));
        self::assertCount(1, $this->server->messages('Processed'));
    }

    public function testAFetchThatMeetsAPauseArrivesAfterTheResume(): void
    {
        $this->engine->start($this->ana);
        self::assertSame([], $this->drain());
        $this->server->deliver('INBOX', ImapMessages::text('one'), [], new DateTimeImmutable('2026-12-15 09:00 UTC'));
        $this->engine->sweepFolder($this->ana, 'inbox');
        $this->engine->pause($this->ana);
        self::assertSame([], $this->drain());
        self::assertSame([], $this->ports->stored);
        $this->engine->resume($this->ana);
        self::assertSame([], $this->drain());
        self::assertCount(1, $this->ports->stored);
    }

    public function testANewUidValidityResyncsTheWindow(): void
    {
        $date                = new DateTimeImmutable('2026-12-15 09:00 UTC');
        $this->ports->policy = static fn (): ExclusionDecision => ExclusionDecision::exclude('keep-on-server');
        $this->server->deliver('INBOX', ImapMessages::text('one'), [], $date);
        $this->engine->start($this->ana);
        self::assertSame([], $this->drain());
        $this->server->renumber('INBOX', 9);
        $this->bus->messages[] = new SyncMailboxFolder('mbx-ana', 'inbox');
        self::assertSame([], $this->drain());
        self::assertCount(1, $this->events->of(MailboxResyncedEvent::class));
        self::assertSame('imap1:9:1', $this->store->cursor($this->ana, 'inbox')['cursor'] ?? null);
    }

    public function testRefusedCredentialsAtTheAcknowledgementPauseTheMailbox(): void
    {
        $this->server->deliver('INBOX', ImapMessages::text('one'), [], new DateTimeImmutable('2026-12-15 09:00 UTC'));
        $accounts            = $this->accounts;
        $this->ports->policy = static function () use ($accounts): ExclusionDecision {
            // The password is changed while the message is being delivered.
            $accounts->override = static fn (): never => throw new MailboxGrantFailure(GrantFailureReason::Revoked, 'Password changed.');

            return ExclusionDecision::keep();
        };
        self::assertSame(MailboxStatus::Active, $this->engine->start($this->ana)->status);
        $this->drain();
        self::assertCount(1, $this->ports->stored, 'stored first; the acknowledgement runs again after resume()');
        self::assertCount(1, $this->server->messages('INBOX'));
        self::assertSame(MailboxStatus::PausedGrant, $this->engine->status($this->ana)->status);
    }

    public function testSendingThroughAnImapMailboxIsRefused(): void
    {
        self::assertSame(MailboxStatus::Active, $this->engine->start($this->ana)->status);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('This mailbox is read-only (imap)');
        $this->sender->send($this->ana, new OutgoingMailboxMail(OutgoingKind::New, null, [new MailAddress('pedro@example.org')], [], [], 'S', 'T', null, [], 'imap-send-refused-key-0001'));
    }

    /**
     * @return list<Throwable>
     */
    private function drain(): array
    {
        $failures = [];
        for ($i = 0; $i < 100 && $this->bus->messages !== []; ++$i) {
            $message = array_shift($this->bus->messages);
            array_shift($this->bus->stamps);

            try {
                match (true) {
                    $message instanceof SyncMailboxFolder   => $this->handler->sync($message),
                    $message instanceof FetchMailboxMessage => $this->handler->fetch($message),
                    default                                 => null,
                };
            } catch (Throwable $failure) {
                $failures[] = $failure;
            }
        }

        return $failures;
    }
}
