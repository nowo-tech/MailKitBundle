<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Concurrency;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSender;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSendOptions;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncEngine;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncOptions;
use Nowo\MailKitBundle\Mailbox\Html\MailHtmlSanitizer;
use Nowo\MailKitBundle\Mailbox\Html\RemoteImages;
use Nowo\MailKitBundle\Mailbox\Imap\ImapHostGuard;
use Nowo\MailKitBundle\Mailbox\Imap\ImapMailboxGateway;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\FetchMailboxMessage;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\MailboxMessageHandler;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\SyncMailboxFolder;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxSettings;
use Nowo\MailKitBundle\Tests\Support\Imap\InMemoryImapServer;
use Nowo\MailKitBundle\Tests\Support\ImapMessages;
use Nowo\MailKitBundle\Tests\Support\MemoryImapAccounts;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use Nowo\MailKitBundle\Tests\Support\RecordingBus;
use Nowo\MailKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookupInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Throwable;

use function array_count_values;
use function array_filter;
use function array_shift;
use function array_splice;
use function array_values;
use function getenv;
use function is_string;
use function str_starts_with;

use const DNS_A;

/**
 * 2.14.0 REQ-RUNTIME-003: two IMAP pollers on two real database connections (MySQL 8.4 / MariaDB 11 / PostgreSQL;
 * MAIL_KIT_TEST_DATABASE_URL, skipped on SQLite) sweep the same folder at the same time. The second one finds the
 * folder leased (conditional `UPDATE`), lists nothing and asks for a rerun; the cursor only moves under the lease
 * (compare-and-set on its version), so no UID range is listed twice; every fetch delivered to both workers stores
 * each UID once and moves it once (the second delivery finds the message already moved and asks the sink nothing).
 */
#[Group('database')]
final class ImapPollerRaceTest extends TestCase
{
    private const PREFIX = 'imaprace_';

    private Connection $a;

    private Connection $b;

    private InMemoryImapServer $server;

    private MemoryMailboxPorts $ports;

    /** @var array{0: MailboxSyncEngine, 1: MailboxMessageHandler, 2: RecordingBus, 3: MailboxStore} */
    private array $workerA;

    /** @var array{0: MailboxSyncEngine, 1: MailboxMessageHandler, 2: RecordingBus, 3: MailboxStore} */
    private array $workerB;

    protected function setUp(): void
    {
        $url = getenv('MAIL_KIT_TEST_DATABASE_URL');
        if (!is_string($url) || $url === '' || str_starts_with($url, 'sqlite')) {
            self::markTestSkipped('Needs MAIL_KIT_TEST_DATABASE_URL on MySQL, MariaDB or PostgreSQL.');
        }
        $params  = (new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql']))->parse($url);
        $this->a = DriverManager::getConnection($params);
        $this->b = DriverManager::getConnection($params);
        foreach ([$this->a, $this->b] as $connection) {
            $connection->executeStatement($connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');
        }
        foreach (['mail_kit_mailbox_held', 'mail_kit_mailbox_send_link', 'mail_kit_mailbox_send_writer', 'mail_kit_mailbox_send', 'mail_kit_mailbox_subscription', 'mail_kit_mailbox_cursor', 'mail_kit_mailbox'] as $table) {
            $this->a->executeStatement('DROP TABLE IF EXISTS ' . self::PREFIX . $table);
        }
        $this->server = new InMemoryImapServer('inbox@example.com', 'secret');
        $this->ports  = (new MemoryMailboxPorts())->add(new MailboxSettings(new MailboxId('mbx-race'), MailboxProvider::Imap, 'inbox@example.com', [FolderRef::inbox()]));
        $date         = new DateTimeImmutable('2026-12-24 09:00 UTC');
        for ($i = 1; $i <= 5; ++$i) {
            $this->server->deliver('INBOX', ImapMessages::text('message ' . $i, 'body ' . $i, 'Pedro <pedro@example.org>', 'm' . $i . '@example.org'), [], $date);
        }
        $this->workerA = $this->worker($this->a);
        $this->workerB = $this->worker($this->b);
        $this->workerA[3]->execute($this->workerA[3]->missingTablesSql());
    }

    protected function tearDown(): void
    {
        if (isset($this->a)) {
            $this->a->close();
            $this->b->close();
        }
    }

    public function testTwoPollersNeverListOrProcessTheSameUidTwice(): void
    {
        [$engineA, $handlerA, $busA] = $this->workerA;
        [, $handlerB, $busB]         = $this->workerB;
        $engineA->start(new MailboxId('mbx-race'));
        array_splice($busA->messages, 0);
        array_splice($busA->stamps, 0);

        // Worker B sweeps the same folder while worker A is listing it.
        $searches             = 0;
        $this->server->onStep = static function (string $operation) use (&$searches, $handlerB): void {
            if ($operation !== 'search' || $searches++ > 0) {
                return;
            }
            $handlerB->sync(new SyncMailboxFolder('mbx-race', 'inbox'));
        };
        $handlerA->sync(new SyncMailboxFolder('mbx-race', 'inbox'));
        $this->server->onStep = null;

        self::assertSame(1, $searches, 'B never listed: the folder was leased');
        self::assertSame([], $this->fetches($busB), 'B enqueued no fetch');
        self::assertCount(5, $this->fetches($busA));
        self::assertNotEmpty(array_filter($busA->messages, static fn (object $m): bool => $m instanceof SyncMailboxFolder), 'B asked for a rerun: A sweeps once more');

        // Every fetch is delivered to both workers (a redelivery, a second consumer): one store and one move per UID.
        $fetches        = $this->fetches($busA);
        $busA->messages = array_values(array_filter($busA->messages, static fn (object $m): bool => $m instanceof SyncMailboxFolder));
        $busA->stamps   = [];
        foreach ($fetches as $fetch) {
            $handlerB->fetch($fetch);
            $handlerA->fetch($fetch);
        }
        // A's rerun lists from the advanced cursor: nothing new.
        self::assertSame([], $this->drain($handlerA, $busA));

        self::assertCount(5, $this->ports->stored);
        self::assertSame([], $this->ports->duplicates, 'the second delivery finds the message moved: the sink is not asked again');
        self::assertSame([], $this->server->messages('INBOX'));
        self::assertCount(5, $this->server->messages('Processed'));
        $moves = array_count_values(array_values(array_filter($this->server->log, static fn (string $line): bool => str_starts_with($line, 'move '))));
        self::assertCount(5, $moves);
        foreach ($moves as $line => $times) {
            self::assertSame(1, $times, $line);
        }
        self::assertSame(1, (int) $this->a->fetchOne('SELECT COUNT(*) FROM ' . self::PREFIX . 'mail_kit_mailbox_cursor'));
        self::assertSame(0, $this->server->open, 'every connection closed (worker mode)');
    }

    /**
     * @return array{0: MailboxSyncEngine, 1: MailboxMessageHandler, 2: RecordingBus, 3: MailboxStore}
     */
    private function worker(Connection $connection): array
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnection')->willReturn($connection);
        $clock = new MockClock('2026-12-24 12:00:00 UTC');
        $log   = new RecordingLogger();
        $store = new MailboxStore($registry, null, self::PREFIX, $clock, $log);
        $dns   = $this->createStub(HostnameDnsLookupInterface::class);
        $dns->method('dnsGetRecord')->willReturnCallback(static fn (string $host, int $type): array => $type === DNS_A ? [['ip' => '93.184.215.14']] : []);
        $bus     = new RecordingBus();
        $gateway = new ImapMailboxGateway(
            $this->server,
            (new MemoryImapAccounts())->add('mbx-race', MemoryImapAccounts::account()),
            new ImapHostGuard([], false, $dns),
            new GraphMessageNormalizer(new MailHtmlSanitizer(RemoteImages::Blocked)),
            logger: $log,
        );
        $engine = new MailboxSyncEngine(
            $store,
            $this->ports,
            $this->ports,
            $this->ports,
            $this->ports,
            $this->ports,
            ['imap' => $gateway],
            $bus,
            new MailboxSyncOptions(notificationUrl: 'https://app.example.com/hooks/mail-kit/v1/mailbox/graph'),
            new RecordingEventDispatcher(),
            $clock,
            $log,
        );
        $options = new MailboxSendOptions();
        $sender  = new MailboxSender($engine, $store, $bus, $options, $clock, $log);

        return [$engine, new MailboxMessageHandler($engine, $bus, $log, $sender, $options->sentCopyAttempts, $options->sentCopyDelayMs, ($options->staleClaimSeconds + 1) * 1000), $bus, $store];
    }

    /**
     * @return list<FetchMailboxMessage>
     */
    private function fetches(RecordingBus $bus): array
    {
        return array_values(array_filter($bus->messages, static fn (object $m): bool => $m instanceof FetchMailboxMessage));
    }

    /**
     * Runs the queued sweeps of one worker (fetches were delivered by hand).
     *
     * @return list<Throwable>
     */
    private function drain(MailboxMessageHandler $handler, RecordingBus $bus): array
    {
        $failures = [];
        for ($i = 0; $i < 20 && $bus->messages !== []; ++$i) {
            $message = array_shift($bus->messages);
            array_shift($bus->stamps);

            self::assertInstanceOf(SyncMailboxFolder::class, $message, 'the rerun found nothing new to fetch');

            try {
                $handler->sync($message);
            } catch (Throwable $failure) {
                $failures[] = $failure;
            }
        }

        return $failures;
    }
}
