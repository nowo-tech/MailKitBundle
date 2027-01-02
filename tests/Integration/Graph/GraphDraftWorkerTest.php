<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Graph;

use Closure;
use Nowo\MailKitBundle\Graph\Event\GraphDraftCleanupUnresolvedEvent;
use Nowo\MailKitBundle\Graph\Event\GraphDraftFoundSentEvent;
use Nowo\MailKitBundle\Graph\Event\GraphUnsentDraftDeletedEvent;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\Send\DeleteGraphDraft;
use Nowo\MailKitBundle\Graph\Send\GraphMailSender;
use Nowo\MailKitBundle\Graph\Send\GraphOutgoingMail;
use Nowo\MailKitBundle\Graph\Send\GraphRecipient;
use Nowo\MailKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\MailKitBundle\Tests\Integration\Kernel\MailKitTestKernel;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

use function array_filter;
use function array_values;
use function count;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function strlen;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function unserialize;

/**
 * 2.19.0: the clean-up of an unclear Graph send in a real Messenger worker, with the listeners of FrameworkBundle for retries
 * and the failure transport. The transports are in memory, but every message goes through the serializer, and the delays
 * follow the clock of the test.
 */
final class GraphDraftWorkerTest extends KernelTestCase
{
    private const MAX_RETRIES = 2;

    private MailKitTestKernel $kernel;

    private GraphApiMock $mock;

    private MockClock $clock;

    /** @var list<object> */
    private array $events = [];

    /** Runs before an event is recorded (throw: a failing listener). */
    private ?Closure $listener = null;

    protected function setUp(): void
    {
        $this->events   = [];
        $this->listener = null;
        $this->kernel   = $this->bootKernel(['graph' => [
            'enabled'         => true,
            'default_profile' => 'acme',
            'profiles'        => ['acme' => [
                'tenant_id'     => GraphApiMock::TENANT_A,
                'client_id'     => GraphApiMock::CLIENT_A,
                'client_secret' => GraphApiMock::secret(),
                'mailbox'       => 'projects@example.com',
            ]],
            'http_client'   => 'test.graph_http_client',
            'draft_cleanup' => ['bus' => 'messenger.default_bus'],
        ]], extra: static function (ContainerConfigurator $container): void {
            $services = $container->services();
            $services->set(GraphApiMock::class)->public();
            $services->set('test.graph_http_client', MockHttpClient::class)->factory([service(GraphApiMock::class), 'client']);
            $services->set('clock', MockClock::class)->public();
            $container->extension('framework', ['messenger' => [
                'failure_transport' => 'failed',
                'transports'        => [
                    'cleanup' => ['dsn' => 'in-memory://?serialize=true', 'retry_strategy' => ['max_retries' => self::MAX_RETRIES, 'delay' => 1000, 'multiplier' => 2]],
                    'failed'  => ['dsn' => 'in-memory://?serialize=true', 'retry_strategy' => ['max_retries' => 0]],
                ],
                'routing' => [DeleteGraphDraft::class => 'cleanup'],
            ]]);
        });
        $this->mock = $this->service($this->kernel, GraphApiMock::class);
        $clock      = $this->container($this->kernel)->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        $this->clock = $clock;
        foreach ([GraphUnsentDraftDeletedEvent::class, GraphDraftFoundSentEvent::class, GraphDraftCleanupUnresolvedEvent::class] as $class) {
            $this->dispatcher()->addListener($class, function (object $event): void {
                if ($this->listener instanceof Closure) {
                    ($this->listener)($event);
                }
                $this->events[] = $event;
            });
        }
    }

    public function testACleanUpThatCannotReadTheStateIsRetriedAndThenReports(): void
    {
        $graphId = $this->unclearSend();
        self::assertSame([], $this->events);
        self::assertSame(1, self::pending($this->transport('cleanup')));

        $this->mock->draftStates = [null, true];
        $this->work('cleanup');

        self::assertCount(1, $this->events);
        self::assertInstanceOf(GraphUnsentDraftDeletedEvent::class, $this->events[0]);
        self::assertSame([$graphId, 'own-1@example.com'], [$this->events[0]->graphId, $this->events[0]->messageId]);
        self::assertCount(1, $this->mock->matching('/messages/draft-', 'DELETE'));
        self::assertSame([0, 0], [self::pending($this->transport('cleanup')), self::pending($this->transport('failed'))]);
    }

    public function testACleanUpThatNeverReadsTheStateEndsInTheFailureTransportAndCanBeRunAgain(): void
    {
        $graphId                = $this->unclearSend();
        $this->mock->draftState = null;
        $reads                  = count($this->mock->matching('$select=isDraft', 'GET'));
        $this->work('cleanup');

        self::assertSame([], $this->events, 'no outcome is invented');
        self::assertCount($reads + 1 + self::MAX_RETRIES, $this->mock->matching('$select=isDraft', 'GET'));
        self::assertSame(0, self::pending($this->transport('cleanup')));
        $failed = self::queued($this->transport('failed'));
        self::assertCount(1, $failed);
        self::assertEquals(new DeleteGraphDraft('acme', $graphId, 'own-1@example.com'), $failed[0]->getMessage());

        // Somebody runs it again when Graph answers: `messenger:failed:retry`.
        $this->mock->draftState = false;
        $this->work('failed');
        self::assertCount(1, $this->events);
        self::assertInstanceOf(GraphDraftFoundSentEvent::class, $this->events[0]);
        self::assertSame($graphId, $this->events[0]->graphId);
        self::assertSame(0, self::pending($this->transport('failed')));
    }

    public function testARetryAfterAFailingListenerReportsTheSameOutcomeWhenTheDraftIsGone(): void
    {
        $this->listenerFailsOnce(false);
    }

    public function testARetryAfterAFailingListenerReportsTheSameOutcomeWhenTheDraftIsStillThere(): void
    {
        $this->listenerFailsOnce(true);
    }

    /**
     * @param bool $stillThere whether Graph still shows the deleted message as a draft (in Deleted Items)
     */
    private function listenerFailsOnce(bool $stillThere): void
    {
        $graphId              = $this->unclearSend();
        $deletes              = 0;
        $this->mock->override = function (string $method, string $url) use (&$deletes, $stillThere): ?MockResponse {
            if ($method === 'DELETE') {
                ++$deletes;
                $this->mock->draftFolder = GraphApiMock::DELETED_ITEMS;

                return new MockResponse('', ['http_code' => 204]);
            }

            return $deletes > 0 && !$stillThere && str_contains($url, '$select=isDraft') ? GraphApiMock::json(['error' => ['code' => 'ErrorItemNotFound']], 404) : null;
        };
        $calls          = 0;
        $this->listener = static function () use (&$calls): void {
            if (++$calls === 1) {
                throw new RuntimeException('listener down');
            }
        };
        $this->work('cleanup');

        self::assertSame([2, 1], [$calls, $deletes]);
        self::assertCount(1, $this->events);
        self::assertInstanceOf(GraphUnsentDraftDeletedEvent::class, $this->events[0], 'the retry carries the record of the delete');
        self::assertSame($graphId, $this->events[0]->graphId);
        self::assertSame(0, self::pending($this->transport('failed')));
    }

    public function testARetryAfterALostAnswerOfTheDeleteReportsTheDraftAsDeleted(): void
    {
        $graphId              = $this->unclearSend();
        $this->mock->override = function (string $method): ?MockResponse {
            if ($method !== 'DELETE') {
                return null;
            }
            // It worked, but the answer is a gateway error.
            $this->mock->draftFolder = GraphApiMock::DELETED_ITEMS;

            return new MockResponse('', ['http_code' => 504]);
        };
        $this->work('cleanup');

        self::assertCount(1, $this->mock->matching('/messages/draft-', 'DELETE'));
        self::assertCount(1, $this->events);
        self::assertInstanceOf(GraphUnsentDraftDeletedEvent::class, $this->events[0]);
        self::assertSame($graphId, $this->events[0]->graphId);
    }

    public function testAListenerThatAlwaysFailsKeepsTheRecordInTheFailureTransport(): void
    {
        $this->unclearSend();
        $this->mock->override = null;
        $this->listener       = static fn (): never => throw new RuntimeException('listener down');
        $this->work('cleanup');

        self::assertSame([], $this->events);
        $failed = self::queued($this->transport('failed'));
        self::assertCount(1, $failed);
        $message = $failed[0]->getMessage();
        self::assertInstanceOf(DeleteGraphDraft::class, $message);
        self::assertTrue($message->draftDeleted);
        self::assertCount(1, $this->mock->matching('/messages/draft-', 'DELETE'));
    }

    public function testAMessageQueuedByThePreviousVersionIsHandled(): void
    {
        $id      = 'draft-projects@example.com-1';
        $message = unserialize(sprintf('O:%d:"%s":2:{s:7:"profile";s:4:"acme";s:7:"graphId";s:%d:"%s";}', strlen(DeleteGraphDraft::class), DeleteGraphDraft::class, strlen($id), $id));
        self::assertInstanceOf(DeleteGraphDraft::class, $message);
        $this->transport('cleanup')->send(new Envelope($message));
        $this->work('cleanup');

        self::assertCount(1, $this->events);
        self::assertInstanceOf(GraphUnsentDraftDeletedEvent::class, $this->events[0]);
        self::assertSame([$id, null], [$this->events[0]->graphId, $this->events[0]->messageId]);
        self::assertSame(0, self::pending($this->transport('failed')));
    }

    /**
     * A send that Graph answers with a 503; returns the id of its draft.
     */
    private function unclearSend(): string
    {
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_ends_with($url, '/send') ? new MockResponse('', ['http_code' => 503]) : null;

        try {
            $this->service($this->kernel, GraphMailSender::class)->send(new GraphOutgoingMail([new GraphRecipient('client@example.net')], 'Hi', 'Hi', messageId: 'own-1@example.com'));
        } catch (GraphException $e) {
            self::assertSame(GraphException::REASON_AMBIGUOUS, $e->reason);
            self::assertIsString($e->graphId);

            return $e->graphId;
        }
        self::fail('Expected an ambiguous failure.');
    }

    /**
     * Runs one worker on a transport until nothing is left, letting the time of the delays pass.
     */
    private function work(string $name): void
    {
        $transport = $this->transport($name);
        $bus       = $this->container($this->kernel)->get('messenger.default_bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $idle      = 0;
        $onRunning = function (WorkerRunningEvent $event) use ($transport, &$idle): void {
            if (!$event->isWorkerIdle()) {
                return;
            }
            // The limit only keeps a broken test from running for ever.
            if (self::pending($transport) === 0 || ++$idle > 50) {
                $event->getWorker()->stop();
            }
            $this->clock->sleep(30);
        };
        $this->dispatcher()->addListener(WorkerRunningEvent::class, $onRunning);

        try {
            (new Worker([$name => $transport], $bus, $this->dispatcher()))->run(['sleep' => 0]);
        } finally {
            $this->dispatcher()->removeListener(WorkerRunningEvent::class, $onRunning);
        }
    }

    /**
     * Messages still queued, delayed ones included (`getMessageCount()` and `all()` exist only from Symfony 8.0 on).
     */
    private static function pending(InMemoryTransport $transport): int
    {
        return count(self::queued($transport));
    }

    /**
     * @return list<Envelope> the envelopes sent to the transport and neither acknowledged nor rejected, in order
     */
    private static function queued(InMemoryTransport $transport): array
    {
        $done = [];
        foreach ([...$transport->getAcknowledged(), ...$transport->getRejected()] as $envelope) {
            $done[self::idOf($envelope)] = true;
        }

        return array_values(array_filter($transport->getSent(), static fn (Envelope $envelope): bool => !isset($done[self::idOf($envelope)])));
    }

    private static function idOf(Envelope $envelope): int
    {
        $id = $envelope->last(TransportMessageIdStamp::class)?->getId();
        self::assertIsInt($id);

        return $id;
    }

    private function transport(string $name): InMemoryTransport
    {
        $transport = $this->container($this->kernel)->get('messenger.transport.' . $name);
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }
}
