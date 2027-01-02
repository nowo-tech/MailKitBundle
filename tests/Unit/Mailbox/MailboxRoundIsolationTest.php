<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox;

use Doctrine\DBAL\Exception\TableNotFoundException;
use InvalidArgumentException;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxGatewayInterface;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncEngine;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxTokenUnavailable;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Command\MailboxSubscriptionsCommand;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Command\MailboxSweepCommand;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\FetchMailboxMessage;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\MailboxMessageHandler;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\SyncMailboxFolder;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\MailboxAccessToken;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxSettings;
use Nowo\MailKitBundle\Tests\Support\MailboxGraphFake;
use Nowo\MailKitBundle\Tests\Support\MailboxHarness;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use Nowo\MailKitBundle\Tests\Support\StorageFailures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;
use Throwable;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function json_encode;
use function range;
use function str_contains;

/**
 * 2.18.1: in a round over every mailbox, one failing mailbox (or folder) never stops the others, a failure of
 * everybody is never reported as a success, and the log names no address, folder or exception message.
 */
final class MailboxRoundIsolationTest extends TestCase
{
    use MailboxHarness;

    /** Text of the host's failures: must never reach the log or the command output. */
    private const PRIVATE_TEXT = 'ana@example.com private-folder';

    protected function setUp(): void
    {
        $this->harness();
        foreach (['mbx-ana', 'mbx-bob', 'mbx-eve'] as $id) {
            $this->ports->add(MemoryMailboxPorts::settings($id, 'ana@example.com', ['inbox', 'archive']));
            $this->engine->start(new MailboxId($id));
        }
        $this->bus->messages = [];
        $this->log->records  = [];
    }

    public function testAMailboxOverTheFolderLimitDoesNotStopTheOthers(): void
    {
        $this->ports->beforeMailbox = static function (MailboxId $id): void {
            if ($id->value === 'mbx-ana') {
                MemoryMailboxPorts::settings($id->value, 'ana@example.com', array_map(static fn (int $n): string => 'private-folder-' . $n, range(1, MailboxSettings::MAX_FOLDERS + 1)));
            }
        };

        // Round after round.
        foreach ([1, 2] as $round) {
            $this->bus->messages = [];
            $this->log->records  = [];
            self::assertSame(4, $this->engine->sweepAll(), 'round ' . $round);
            self::assertSame(['mbx-bob/inbox', 'mbx-bob/archive', 'mbx-eve/inbox', 'mbx-eve/archive'], $this->enqueued());
            self::assertSame([[
                'level'   => 'warning',
                'message' => 'Mailbox not swept: the directory gave an invalid value; check its settings (for example, more than 100 folders).',
                'context' => ['bundle' => 'NowoMailKitBundle', 'mailbox' => 'mbx-ana', 'error' => InvalidArgumentException::class],
            ]], $this->log->records, 'one line per round');
        }

        $command = new CommandTester(new MailboxSweepCommand($this->engine));
        self::assertSame(1, $command->execute([]));
        self::assertSame("4 folder sweep(s) enqueued.\n1 mailbox(es) failed; see the log.\n", $command->getDisplay());
    }

    public function testAFailedReadOfOneMailboxIsLoggedWithTheClassOnly(): void
    {
        $this->failDirectory('mbx-bob');
        self::assertSame(4, $this->engine->sweepAll());
        self::assertSame(['mbx-ana/inbox', 'mbx-ana/archive', 'mbx-eve/inbox', 'mbx-eve/archive'], $this->enqueued());
        self::assertSame(['Mailbox not swept: the directory could not give its settings.'], array_column($this->log->records, 'message'));
        self::assertSame(['bundle' => 'NowoMailKitBundle', 'mailbox' => 'mbx-bob', 'error' => RuntimeException::class], $this->log->records[0]['context']);
        $this->assertNothingPrivate((string) json_encode($this->log->records));
    }

    public function testAFolderThatIsNotEnqueuedStopsNeitherTheOtherFoldersNorTheOtherMailboxes(): void
    {
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox', 'archive', 'sentitems', 'drafts']));
        $this->bus->before = static function (object $message): void {
            if ($message instanceof SyncMailboxFolder && $message->mailboxId === 'mbx-ana' && ($message->folderKey === 'archive' || $message->folderKey === 'sentitems')) {
                throw new RuntimeException(self::PRIVATE_TEXT);
            }
        };
        $round = $this->engine->sweepRound();
        self::assertSame([6, 1], [$round->done, $round->failed], 'two folders of one mailbox: one failed mailbox');
        self::assertInstanceOf(RuntimeException::class, $round->failure);
        self::assertSame(['mbx-ana/inbox', 'mbx-ana/drafts', 'mbx-bob/inbox', 'mbx-bob/archive', 'mbx-eve/inbox', 'mbx-eve/archive'], $this->enqueued());
        self::assertSame(['Mailbox not fully swept: a folder could not be enqueued.'], array_column($this->log->records, 'message'));
        self::assertSame(['bundle' => 'NowoMailKitBundle', 'mailbox' => 'mbx-ana', 'error' => RuntimeException::class, 'folders' => 2], $this->log->records[0]['context']);
    }

    public function testAMessageBusThatIsDownEndsTheRoundWithItsError(): void
    {
        $down              = new TransportException(self::PRIVATE_TEXT);
        $attempts          = 0;
        $this->bus->before = static function () use (&$attempts, $down): void {
            if (++$attempts > 1) {
                throw $down;
            }
        };
        self::assertSame($down, $this->thrown(fn (): int => $this->engine->sweepAll()));
        self::assertSame(['mbx-ana/inbox'], $this->enqueued(), 'enqueued before the failure: stays');
        self::assertSame(2, $attempts, 'the next folders and mailboxes are not tried while the transport is down');
        self::assertSame([['bundle' => 'NowoMailKitBundle', 'error' => TransportException::class]], array_column($this->log->records, 'context'));

        $attempts = 0;
        $command  = new CommandTester(new MailboxSweepCommand($this->engine));
        self::assertSame(1, $command->execute([]));
        self::assertSame("1 folder sweep(s) enqueued.\nNot every mailbox was reached: " . TransportException::class . "; see the log.\n", $command->getDisplay());
    }

    public function testARoundThatEnqueuesNothingBecauseOfFailuresIsAnError(): void
    {
        $this->failDirectory('mbx-ana', 'mbx-bob', 'mbx-eve');
        self::assertInstanceOf(RuntimeException::class, $this->thrown(fn (): int => $this->engine->sweepAll()));
        self::assertCount(3, $this->log->records, 'every mailbox was tried');

        $command = new CommandTester(new MailboxSweepCommand($this->engine));
        self::assertSame(1, $command->execute([]));
        self::assertSame("0 folder sweep(s) enqueued.\n3 mailbox(es) failed; see the log.\n", $command->getDisplay());
    }

    public function testADatabaseThatIsDownEndsTheRoundWithItsError(): void
    {
        $this->mailboxConnection->executeStatement('DROP TABLE mail_kit_mailbox');
        self::assertInstanceOf(Throwable::class, $this->thrown(fn (): int => $this->engine->sweepAll()));
        self::assertInstanceOf(Throwable::class, $this->thrown(fn (): int => $this->engine->renewAll()));
        foreach ([new MailboxSweepCommand($this->engine), new MailboxSubscriptionsCommand($this->engine)] as $command) {
            foreach ([[], ['--mailbox' => 'mbx-ana']] as $input) {
                $tester = new CommandTester($command);
                self::assertSame(1, $tester->execute($input));
                self::assertStringContainsString(TableNotFoundException::class, $tester->getDisplay());
                self::assertStringNotContainsString('mail_kit_mailbox', $tester->getDisplay(), 'the class only, never the message');
            }
        }
        self::assertSame([], $this->bus->messages);
    }

    public function testAProviderWhoseListFailsDoesNotStopTheOtherProvidersAndTheErrorIsKept(): void
    {
        $imap = $this->createStub(MailboxGatewayInterface::class);
        $imap->method('provider')->willReturn(MailboxProvider::Imap);
        $engine                  = new MailboxSyncEngine($this->mailboxStore, $this->ports, $this->ports, $this->ports, $this->ports, $this->ports, ['imap' => $imap, 'graph' => $this->gateway], $this->bus, logger: $this->log);
        $failure                 = new RuntimeException(self::PRIVATE_TEXT);
        $this->ports->beforeList = static fn (MailboxProvider $provider): null => $provider === MailboxProvider::Imap ? throw $failure : null;

        self::assertSame($failure, $this->thrown(static fn (): int => $engine->sweepAll()));
        self::assertCount(6, $this->bus->messages, 'the Graph mailboxes were swept');
        self::assertSame(['bundle' => 'NowoMailKitBundle', 'provider' => 'imap', 'error' => RuntimeException::class], $this->log->records[0]['context']);
        $this->assertNothingPrivate((string) json_encode($this->log->records));

        $calls = count($this->graph->requests);
        self::assertSame($failure, $this->thrown(static fn (): int => $engine->renewAll()));
        self::assertGreaterThan($calls, count($this->graph->requests), 'the Graph mailboxes were renewed');

        $sweep = new CommandTester(new MailboxSweepCommand($engine));
        self::assertSame(1, $sweep->execute([]));
        self::assertSame("6 folder sweep(s) enqueued.\nNot every mailbox was reached: RuntimeException; see the log.\n", $sweep->getDisplay());
        $renew = new CommandTester(new MailboxSubscriptionsCommand($engine));
        self::assertSame(1, $renew->execute([]));
        self::assertSame("Subscriptions of 3 mailbox(es) checked.\nNot every mailbox was reached: RuntimeException; see the log.\n", $renew->getDisplay());
    }

    public function testAConflictOfAListInsideATransactionEndsTheRound(): void
    {
        // 2.19.0: MySQL may have ended the transaction; the next provider would write outside it.
        $imap = $this->createStub(MailboxGatewayInterface::class);
        $imap->method('provider')->willReturn(MailboxProvider::Imap);
        $engine                  = new MailboxSyncEngine($this->mailboxStore, $this->ports, $this->ports, $this->ports, $this->ports, $this->ports, ['imap' => $imap, 'graph' => $this->gateway], $this->bus, logger: $this->log);
        $failure                 = StorageFailures::deadlock();
        $this->ports->beforeList = static fn (MailboxProvider $provider): null => $provider === MailboxProvider::Imap ? throw $failure : null;
        $calls                   = count($this->graph->requests);

        foreach ([$engine->sweepAll(...), $engine->renewAll(...)] as $round) {
            $this->mailboxConnection->beginTransaction();
            self::assertSame($failure, $this->thrown($round));
            $this->mailboxConnection->rollBack();
        }
        self::assertSame([], $this->bus->messages);
        self::assertCount($calls, $this->graph->requests);

        // Outside a transaction the next provider goes on, as before.
        self::assertSame($failure, $this->thrown($engine->sweepAll(...)));
        self::assertCount(6, $this->bus->messages);
    }

    public function testTheCommandsOfOneMailboxNeverPrintAForeignMessage(): void
    {
        foreach ([[new RuntimeException(self::PRIVATE_TEXT), 1], [new InvalidArgumentException(self::PRIVATE_TEXT), 2]] as [$failure, $exit]) {
            $this->ports->beforeMailbox = static fn (): never => throw $failure;
            foreach ([new MailboxSweepCommand($this->engine), new MailboxSubscriptionsCommand($this->engine)] as $command) {
                $tester = new CommandTester($command);
                self::assertSame($exit, $tester->execute(['--mailbox' => 'mbx-ana']));
                self::assertStringContainsString($failure::class, $tester->getDisplay());
                $this->assertNothingPrivate($tester->getDisplay());
            }
        }
    }

    public function testInMemoryTransportsTakeEverySweep(): void
    {
        [$engine, $async] = $this->realBus([SyncMailboxFolder::class => ['async']]);
        self::assertSame(6, $engine->sweepAll());
        self::assertCount(6, $async->getSent());
        self::assertSame([], $this->graph->matching('/delta'));
    }

    public function testATransportThatIsDownEndsTheRoundOnARealBus(): void
    {
        [$engine] = $this->realBus([SyncMailboxFolder::class => ['down']]);
        $round    = $engine->sweepRound();
        self::assertSame([0, 0], [$round->done, $round->failed]);
        self::assertInstanceOf(TransportException::class, $round->general);
        self::assertCount(1, $this->log->records);
    }

    public function testATransportThatIsDownBehindASynchronousSweepEndsTheRound(): void
    {
        // The inbox passes; the sweep of the archive finds a message whose fetch cannot be enqueued.
        $this->graph->delta['archive'] = [[['id' => 'm1']]];
        [$engine]                      = $this->realBus([SyncMailboxFolder::class => ['sync'], FetchMailboxMessage::class => ['down']]);
        $round                         = $engine->sweepRound();
        self::assertSame([1, 0], [$round->done, $round->failed]);
        self::assertInstanceOf(HandlerFailedException::class, $round->general);
        self::assertCount(2, $this->graph->matching('/delta'), 'only the two folders of the first mailbox');
        self::assertSame(['bundle' => 'NowoMailKitBundle', 'error' => TransportException::class], $this->log->records[count($this->log->records) - 1]['context']);

        self::assertInstanceOf(HandlerFailedException::class, $this->thrown(static fn () => $engine->sweepAll()), 'an error although one folder was swept');
        $command = new CommandTester(new MailboxSweepCommand($engine));
        self::assertSame(1, $command->execute([]));
        $this->assertNothingPrivate($command->getDisplay());
    }

    #[DataProvider('transientFailures')]
    public function testAThrottledProviderBehindSynchronousTransportsGetsNoMoreCalls(bool $token): void
    {
        $this->graph->delta['inbox'] = [[['id' => 'm1']]];
        [$engine]                    = $this->realBus([SyncMailboxFolder::class => ['sync'], FetchMailboxMessage::class => ['sync']]);
        if ($token) {
            // The sweep gets its token; the fetch does not.
            $asked                      = 0;
            $this->ports->tokenOverride = static function () use (&$asked): ?MailboxAccessToken {
                return ++$asked > 1 ? throw new MailboxTokenUnavailable() : null;
            };
        } else {
            $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/messages/m1') ? MailboxGraphFake::json(['error' => ['code' => 'x']], 429) : null;
        }
        $round = $engine->sweepRound();
        self::assertSame([0, 1], [$round->done, $round->failed]);
        self::assertInstanceOf(HandlerFailedException::class, $round->general);
        self::assertCount(1, $this->graph->matching('/delta'), 'no other folder and no other mailbox');
        self::assertCount($token ? 0 : 1, $this->graph->matching('/messages/m1'));
        self::assertSame(
            ['bundle' => 'NowoMailKitBundle', 'provider' => 'graph', 'error' => $token ? MailboxTokenUnavailable::class : MailboxProviderFailure::class],
            $this->log->records[count($this->log->records) - 1]['context'],
        );
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function transientFailures(): iterable
    {
        yield 'the provider throttles' => [false];
        yield 'no token right now' => [true];
    }

    public function testADefiniteFailureBehindSynchronousTransportsLetsTheRoundGoOn(): void
    {
        $this->graph->delta['inbox'] = [[['id' => 'm1']]];
        $this->graph->override       = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/messages/m1') ? MailboxGraphFake::json(['error' => ['code' => 'x']], 400) : null;
        [$engine]                    = $this->realBus([SyncMailboxFolder::class => ['sync'], FetchMailboxMessage::class => ['sync']]);
        $round                       = $engine->sweepRound();
        self::assertSame([3, 3], [$round->done, $round->failed], 'every inbox fails, every archive is swept');
        self::assertNull($round->general);
        self::assertCount(3, $this->graph->matching('/messages/m1'));
    }

    public function testAThrottledProviderDoesNotStopTheNextProvider(): void
    {
        $imap = $this->createStub(MailboxGatewayInterface::class);
        $imap->method('provider')->willReturn(MailboxProvider::Imap);
        $this->ports->add(new MailboxSettings(new MailboxId('mbx-imap'), MailboxProvider::Imap, 'ana@example.com', [new FolderRef('inbox')]));
        $this->mailboxStore->insertMailbox(new MailboxId('mbx-imap'), MailboxProvider::Imap);
        $engine            = new MailboxSyncEngine($this->mailboxStore, $this->ports, $this->ports, $this->ports, $this->ports, $this->ports, ['graph' => $this->gateway, 'imap' => $imap], $this->bus, logger: $this->log);
        $this->bus->before = static function (object $message): void {
            if ($message instanceof SyncMailboxFolder && $message->mailboxId !== 'mbx-imap') {
                throw new HandlerFailedException(new Envelope($message), [new HandlerFailedException(new Envelope($message), [new MailboxProviderFailure('x', MailboxProviderFailure::TRANSIENT)])]);
            }
        };
        $round = $engine->sweepRound();
        self::assertSame([1, 1], [$round->done, $round->failed]);
        self::assertSame(['mbx-imap/inbox'], $this->enqueued());
        self::assertInstanceOf(HandlerFailedException::class, $this->thrown(static fn (): int => $engine->sweepAll()));
    }

    /**
     * The engine on a real MessageBus with its Messenger handler: `sync` (SyncTransport), `async` (in memory) and `down`
     * (refuses everything).
     *
     * @param array<class-string, list<string>> $routing
     *
     * @return array{0: MailboxSyncEngine, 1: InMemoryTransport}
     */
    private function realBus(array $routing): array
    {
        $transports = new Container();
        // The handler needs the bus and the bus calls the handler: a typed holder, filled once both exist.
        $holder = new class {
            public ?MailboxMessageHandler $handler = null;
        };
        $bus = new MessageBus([
            new SendMessageMiddleware(new SendersLocator($routing, $transports)),
            new HandleMessageMiddleware(new HandlersLocator([
                SyncMailboxFolder::class => [static function (SyncMailboxFolder $message) use ($holder): void {
                    self::assertInstanceOf(MailboxMessageHandler::class, $holder->handler);
                    $holder->handler->sync($message);
                }],
                FetchMailboxMessage::class => [static function (FetchMailboxMessage $message) use ($holder): void {
                    self::assertInstanceOf(MailboxMessageHandler::class, $holder->handler);
                    $holder->handler->fetch($message);
                }],
            ])),
        ]);
        $async = new InMemoryTransport();
        $transports->set('sync', new SyncTransport($bus));
        $transports->set('async', $async);
        $transports->set('down', new class(self::PRIVATE_TEXT) implements SenderInterface {
            public function __construct(private readonly string $text)
            {
            }

            public function send(Envelope $envelope): Envelope
            {
                throw new TransportException($this->text);
            }
        });
        $engine                = new MailboxSyncEngine($this->mailboxStore, $this->ports, $this->ports, $this->ports, $this->ports, $this->ports, ['graph' => $this->gateway], $bus, clock: $this->clock, logger: $this->log);
        $holder->handler       = new MailboxMessageHandler($engine, $bus, $this->log);
        $this->graph->requests = [];

        return [$engine, $async];
    }

    private function failDirectory(string ...$mailboxes): void
    {
        $this->ports->beforeMailbox = static function (MailboxId $id) use ($mailboxes): void {
            if (in_array($id->value, $mailboxes, true)) {
                throw new RuntimeException(self::PRIVATE_TEXT);
            }
        };
    }

    private function assertNothingPrivate(string $text): void
    {
        self::assertStringNotContainsString('example.com', $text);
        self::assertStringNotContainsString('private-folder', $text);
    }

    /**
     * @return list<string> mailbox/folder of the sweeps enqueued
     */
    private function enqueued(): array
    {
        return array_map(static fn (SyncMailboxFolder $m): string => $m->mailboxId . '/' . $m->folderKey, array_values(array_filter($this->bus->messages, static fn (object $m): bool => $m instanceof SyncMailboxFolder)));
    }

    /**
     * @param callable(): mixed $work
     */
    private function thrown(callable $work): ?Throwable
    {
        try {
            $work();
        } catch (Throwable $failure) {
            return $failure;
        }

        return null;
    }
}
