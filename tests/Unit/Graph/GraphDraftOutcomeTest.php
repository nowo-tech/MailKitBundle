<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph;

use Closure;
use Nowo\MailKitBundle\Graph\Event\GraphDraftCleanupUnresolvedEvent;
use Nowo\MailKitBundle\Graph\Event\GraphDraftFoundSentEvent;
use Nowo\MailKitBundle\Graph\Event\GraphUnsentDraftDeletedEvent;
use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphMailboxProviderInterface;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Nowo\MailKitBundle\Graph\Send\DeleteGraphDraft;
use Nowo\MailKitBundle\Graph\Send\DeleteGraphDraftHandler;
use Nowo\MailKitBundle\Graph\Send\GraphAttachment;
use Nowo\MailKitBundle\Graph\Send\GraphMailSender;
use Nowo\MailKitBundle\Graph\Send\GraphOutgoingMail;
use Nowo\MailKitBundle\Graph\Send\GraphRecipient;
use Nowo\MailKitBundle\Graph\Send\GraphSendLimits;
use Nowo\MailKitBundle\Graph\Transport\GraphTransport;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\RecordingBus;
use Nowo\MailKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException as HttpTransportException;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use TypeError;

use function array_column;
use function array_shift;
use function array_slice;
use function count;
use function fclose;
use function fopen;
use function fwrite;
use function json_encode;
use function serialize;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function strlen;
use function unserialize;

/**
 * 2.19.0: what the host learns about an unclear Graph send. One draft gives at most one permission to send again: a
 * retryable error (the draft is deleted, no clean-up follows) or, after `ambiguous`, the event of the clean-up. Every
 * GraphException after the draft exists carries its Graph id, the same as in the event, and never in a message or a log line.
 */
final class GraphDraftOutcomeTest extends TestCase
{
    private const DRAFT = 'draft-projects@example.com-1';

    private const MESSAGE_ID = 'own-1@example.com';

    private GraphApiMock $mock;

    private RecordingLogger $logger;

    private RecordingEventDispatcher $events;

    private RecordingBus $bus;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->mock   = new GraphApiMock();
        $this->logger = new RecordingLogger();
        $this->events = new RecordingEventDispatcher();
        $this->bus    = new RecordingBus();
        $this->clock  = new MockClock('2026-12-31 10:00:00 UTC');
    }

    public function testARefusedSendIsRetryableAndLeavesNoCleanUp(): void
    {
        $this->sendAnswers(429, 30);

        $failure = $this->failure();
        self::assertSame([GraphException::REASON_THROTTLED, 429, 30, self::DRAFT, 0], [$failure->reason, $failure->status, $failure->retryAfter, $failure->graphId, $failure->clientRetries]);
        self::assertTrue($failure->isRetryable());
        self::assertCount(1, $this->reads());
        self::assertCount(1, $this->deletes());
        self::assertSame([], $this->bus->messages, 'a clean-up would give a second permission');
        self::assertSame([], $this->events->events);
    }

    /**
     * Everything but a clean 429 with a proven delete goes to the clean-up.
     *
     * @return iterable<string, array{0: int, 1: bool|null, 2: int|null, 3: int}> send status, isDraft, DELETE status, DELETE calls
     */
    public static function unclearSends(): iterable
    {
        yield '429, the delete fails' => [429, true, 500, 1];
        yield '429, the draft is gone at the delete' => [429, true, 404, 1];
        yield '429, the state cannot be read' => [429, null, null, 0];
        yield '503, still a draft' => [503, true, null, 0];
        yield '500, the state cannot be read' => [500, null, null, 0];
        yield '408, still a draft' => [408, true, null, 0];
    }

    #[DataProvider('unclearSends')]
    public function testAnUnclearSendIsAmbiguousAndTheCleanUpDecides(int $status, ?bool $isDraft, ?int $delete, int $deletes): void
    {
        $this->sendAnswers($status, null, $delete);
        $this->mock->draftState = $isDraft;

        $failure = $this->failure();
        self::assertSame([GraphException::REASON_AMBIGUOUS, $status, self::DRAFT], [$failure->reason, $failure->status, $failure->graphId]);
        self::assertFalse($failure->isRetryable());
        self::assertCount($deletes, $this->deletes());
        self::assertEquals([new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID)], $this->bus->messages);
        self::assertEquals([[new DelayStamp(5000)]], $this->bus->stamps);
        self::assertSame([], $this->events->events, 'the event comes from the clean-up only');
        self::assertTrue($this->logger->has('the delayed clean-up decides'));
    }

    public function testAGoneDraftAfterTheSendIsAmbiguousToo(): void
    {
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => match (true) {
            str_ends_with($url, '/send')          => new MockResponse('', ['http_code' => 429]),
            str_contains($url, '$select=isDraft') => GraphApiMock::json(['error' => ['code' => 'ErrorItemNotFound']], 404),
            default                               => null,
        };

        self::assertSame(GraphException::REASON_AMBIGUOUS, $this->failure()->reason);
        self::assertCount(1, $this->bus->messages);
        self::assertCount(0, $this->deletes());
    }

    public function testA429AfterARetryOfTheHttpClientIsNotAProvenRefusal(): void
    {
        // The client repeated the POST after a 503: that first attempt may have been accepted.
        $sends                = 0;
        $this->mock->override = static function (string $method, string $url) use (&$sends): ?MockResponse {
            if (!str_ends_with($url, '/send')) {
                return null;
            }

            return new MockResponse('', ['http_code' => ++$sends === 1 ? 503 : 429]);
        };
        $client = new RetryableHttpClient($this->mock->client(), new GenericRetryStrategy([429, 503], 0), 1);

        $failure = $this->failure($this->sender($client));
        self::assertSame(2, $sends);
        self::assertSame([GraphException::REASON_AMBIGUOUS, 429, 1, self::DRAFT], [$failure->reason, $failure->status, $failure->clientRetries, $failure->graphId]);
        self::assertCount(0, $this->deletes());
        self::assertCount(1, $this->bus->messages);
    }

    /**
     * The HTTP client repeats a 503 by itself, and that first attempt may have been accepted: no later answer is a refusal.
     *
     * @return iterable<string, array{0: list<int>, 1: int}> answers of POST …/send, last status
     */
    public static function answersAfterARepeat(): iterable
    {
        yield 'gone, as for a message that is no longer a draft' => [[503, 404], 404];
        yield 'a bad request' => [[503, 400], 400];
        yield 'forbidden' => [[503, 403], 403];
        yield 'unauthorized twice' => [[503, 401, 401], 401];
        yield 'a clean 429 after a new token' => [[503, 401, 429], 429];
        yield 'a refusal after a new token' => [[503, 401, 404], 404];
        yield 'the repeat comes with the new token' => [[401, 503, 404], 404];
    }

    /**
     * @param list<int> $answers
     */
    #[DataProvider('answersAfterARepeat')]
    public function testNoAnswerAfterARepeatOfTheHttpClientIsARefusal(array $answers, int $last): void
    {
        $this->sendsAnswer($answers);

        $failure = $this->failure($this->sender($this->retrying()));
        self::assertCount(count($answers), $this->mock->matching('/send', 'POST'));
        self::assertSame([GraphException::REASON_AMBIGUOUS, $last, 1, self::DRAFT], [$failure->reason, $failure->status, $failure->clientRetries, $failure->graphId]);
        self::assertFalse($failure->isRetryable());
        self::assertCount(1, $this->reads());
        self::assertCount(0, $this->deletes(), 'a blind delete would move a sent message to Deleted Items');
        self::assertCount(1, $this->bus->messages);
    }

    public function testARepeatedSendThatWasAcceptedIsASuccess(): void
    {
        $this->sendsAnswer([503, 404]);
        $this->mock->draftState = false;

        self::assertSame(self::DRAFT, $this->sender($this->retrying())->send($this->mail())->graphId);
        self::assertCount(0, $this->deletes());
        self::assertSame([], $this->bus->messages);
    }

    public function testARepeatedSendWithoutABusIsReadBeforeTheDelete(): void
    {
        $this->sendsAnswer([503, 404, 503, 404]);
        $sender = $this->sender($this->retrying(), bus: false);

        // Gone or unreadable: kept, and not retried.
        $this->mock->draftState = null;
        self::assertSame(GraphException::REASON_AMBIGUOUS, $this->failure($sender)->reason);
        self::assertCount(0, $this->deletes());

        // Still a draft at both reads: as for a 503.
        $this->mock->draftState = true;
        $failure                = $this->failure($sender);
        self::assertSame([GraphException::REASON_API, 404, 1], [$failure->reason, $failure->status, $failure->clientRetries]);
        self::assertCount(1, $this->deletes());
    }

    public function testTheRepeatCountsWhenTheNewTokenOrTheSecondAttemptFails(): void
    {
        // 503 (repeated by the client), 401, and then no new token.
        $this->sendsAnswer([503, 401]);
        $sends  = $this->mock->override;
        $tokens = 0;
        self::assertInstanceOf(Closure::class, $sends);
        $this->mock->override = static function (string $method, string $url) use (&$tokens, $sends): ?MockResponse {
            if (str_contains($url, '/oauth2/')) {
                return ++$tokens === 1 ? null : GraphApiMock::json(['error' => 'invalid_client'], 401);
            }

            return $sends($method, $url, [], '');
        };
        $failure = $this->failure($this->sender($this->retrying()));
        self::assertSame([GraphException::REASON_AMBIGUOUS, 401, 1], [$failure->reason, $failure->status, $failure->clientRetries]);
        self::assertCount(0, $this->deletes());
        self::assertCount(1, $this->bus->messages);

        // The second attempt ends with an answer that is too large.
        $this->sendsAnswer([503, 401, 400], str_repeat('x', GraphApiClient::MAX_RESPONSE_BYTES + 1));
        $failure = $this->failure($this->sender($this->retrying()));
        self::assertSame([GraphException::REASON_AMBIGUOUS, 400, 1], [$failure->reason, $failure->status, $failure->clientRetries]);
        self::assertCount(2, $this->bus->messages);
    }

    /**
     * @return iterable<string, array{0: int, 1: bool}> status without any repeat, whether it is a refusal
     */
    public static function answersWithoutARepeat(): iterable
    {
        yield '400' => [400, true];
        yield '403' => [403, true];
        yield '404' => [404, true];
        yield 'an unexpected 200' => [200, false];
        yield 'a redirect' => [302, false];
    }

    #[DataProvider('answersWithoutARepeat')]
    public function testOnlyA4xxWithoutARepeatIsARefusal(int $status, bool $refusal): void
    {
        $this->sendAnswers($status);

        $failure = $this->failure();
        self::assertSame([$refusal ? GraphException::REASON_API : GraphException::REASON_AMBIGUOUS, $status, 0], [$failure->reason, $failure->status, $failure->clientRetries]);
        self::assertCount($refusal ? 0 : 1, $this->reads());
        self::assertCount($refusal ? 1 : 0, $this->deletes());
        self::assertCount($refusal ? 0 : 1, $this->bus->messages);
    }

    public function testASendThatNeverGotATokenIsARefusal(): void
    {
        // The first token works for the draft only: Graph refuses it for the send and Entra gives no usable new one.
        $tokens               = 0;
        $this->mock->override = static function (string $method, string $url) use (&$tokens): ?MockResponse {
            if (str_contains($url, '/oauth2/')) {
                return ++$tokens === 2 ? GraphApiMock::json(['token_type' => 'Bearer']) : null;
            }

            return str_ends_with($url, '/send') ? new MockResponse('', ['http_code' => 401]) : null;
        };

        $failure = $this->failure();
        self::assertSame([GraphException::REASON_AUTHENTICATION, 200, self::DRAFT], [$failure->reason, $failure->status, $failure->graphId]);
        self::assertCount(1, $this->deletes());
        self::assertSame([], $this->bus->messages);
    }

    public function testADispatchThatFailsAfterTheMessageMayBeStoredIsNeverRetryable(): void
    {
        // The queue stored the clean-up and lost the connection: its event may still come.
        foreach ([503, 429] as $status) {
            $this->sendAnswers($status, null, $status === 429 ? 500 : null);
            $this->mock->requests = [];
            $this->bus->messages  = [];
            $this->bus->before    = function (object $message): never {
                $this->bus->messages[] = $message;

                throw new RuntimeException('own-1@example.com lost');
            };

            $failure = $this->failure();
            self::assertSame([GraphException::REASON_AMBIGUOUS, $status], [$failure->reason, $failure->status]);
            self::assertCount(1, $this->reads(), 'nothing is decided at once');
            self::assertCount($status === 429 ? 1 : 0, $this->deletes());

            $stored = $this->firstDispatched();
            self::assertInstanceOf(DeleteGraphDraft::class, $stored);
            $this->mock->override = null;
            $this->events->events = [];
            $this->handler()($stored);
            self::assertSame($failure->graphId, $this->events->of(GraphUnsentDraftDeletedEvent::class)[0]->graphId, 'the only permission');
        }
        self::assertTrue($this->logger->has('may not be scheduled'));
        self::assertStringNotContainsString(self::MESSAGE_ID, (string) json_encode($this->logger->records));
    }

    public function testAFailureThatIsNotOfGraphHasNoIdAndTheDraftIsDeleted(): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        fwrite($stream, 'x');
        $attachment = GraphAttachment::fromStream($stream, 'a.txt');
        fclose($stream);

        try {
            $this->sender()->send($this->mail([$attachment]));
            self::fail('Expected the failure of the closed stream.');
        } catch (TypeError) {
            self::assertCount(0, $this->mock->matching('/send', 'POST'));
            self::assertCount(1, $this->deletes());
            self::assertSame([], $this->bus->messages);
        }
    }

    public function testTheMessageIdOfTheHostTravelsWithoutBracketsAndIsNeverGraphsOwn(): void
    {
        $this->sendAnswers(503);
        $this->mock->reportedMessageId = '<graph@outlook.example>';
        foreach (['<a@b.example>' => 'a@b.example', 'a@b.example' => 'a@b.example'] as $given => $expected) {
            $this->bus->messages = [];
            $this->failure(mail: new GraphOutgoingMail([new GraphRecipient('client@example.net')], 'S', 'T', messageId: $given));
            $dispatched = $this->firstDispatched();
            self::assertInstanceOf(DeleteGraphDraft::class, $dispatched);
            self::assertSame($expected, $dispatched->messageId);
        }
        $this->bus->messages = [];
        $this->failure(mail: new GraphOutgoingMail([new GraphRecipient('client@example.net')], 'S', 'T'));
        $dispatched = $this->firstDispatched();
        self::assertInstanceOf(DeleteGraphDraft::class, $dispatched);
        self::assertNull($dispatched->messageId);
    }

    /**
     * @return iterable<string, array{0: int|null, 1: int}> Retry-After, expected delay in ms
     */
    public static function delays(): iterable
    {
        yield 'none' => [null, 5000];
        yield 'shorter than the configured delay' => [2, 5000];
        yield 'longer' => [30, 30_000];
        yield 'over the maximum' => [86_400, 600_000];
    }

    #[DataProvider('delays')]
    public function testTheCleanUpWaitsForRetryAfterWithALimit(?int $retryAfter, int $delay): void
    {
        $this->sendAnswers(503, $retryAfter);

        $this->failure();
        self::assertEquals([[new DelayStamp($delay)]], $this->bus->stamps);
    }

    public function testACleanUpThatRanAtOnceAndFailedDoesNotGiveASecondPermission(): void
    {
        // sync:// transport: the handler may have deleted the draft and reported it before its listener failed.
        $this->sendAnswers(503);
        $this->bus->before = static fn (object $message): never => throw new HandlerFailedException(new Envelope($message), [new RuntimeException('own-1@example.com')]);

        $failure = $this->failure();
        self::assertSame([GraphException::REASON_AMBIGUOUS, self::DRAFT], [$failure->reason, $failure->graphId]);
        self::assertCount(0, $this->deletes());
        self::assertCount(1, $this->reads());
        self::assertTrue($this->logger->has('Route DeleteGraphDraft to an asynchronous transport.'));
        self::assertStringNotContainsString(self::MESSAGE_ID, (string) json_encode($this->logger->records));
    }

    public function testWithoutABusTheStateIsDecidedAtOnceAndNoEventFollows(): void
    {
        $this->sendAnswers(429);
        $sender = $this->sender(bus: false);

        $failure = $this->failure($sender);
        self::assertSame([GraphException::REASON_THROTTLED, self::DRAFT], [$failure->reason, $failure->graphId]);
        self::assertCount(2, $this->reads());
        self::assertCount(1, $this->deletes());

        $this->mock->draftState = null;
        $failure                = $this->failure($sender);
        self::assertSame([GraphException::REASON_AMBIGUOUS, 'draft-projects@example.com-2'], [$failure->reason, $failure->graphId]);
        self::assertSame([], $this->events->events);
    }

    public function testEveryFailureAfterTheDraftCarriesItsGraphId(): void
    {
        // Filling the draft: bcc, then an attachment without upload URL. The draft is deleted.
        $this->mock->override = static fn (string $method): ?MockResponse => $method === 'PATCH' ? GraphApiMock::json(['error' => ['code' => 'ErrorInvalidRecipients']], 400) : null;
        $failure              = $this->failure(mail: $this->mail(bcc: [new GraphRecipient('hidden@example.net')]));
        self::assertSame([GraphException::REASON_API, self::DRAFT], [$failure->reason, $failure->graphId]);
        self::assertNull($failure->getPrevious());

        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, 'createUploadSession') ? GraphApiMock::json([], 201) : null;
        $failure              = $this->failure(mail: $this->mail([GraphAttachment::fromString(str_repeat('x', GraphMailSender::LARGE_ATTACHMENT_BYTES), 'big.bin')]));
        self::assertSame('draft-projects@example.com-2', $failure->graphId);
        self::assertCount(2, $this->deletes());

        // A definite refusal, with the delete refused as well: every other field stays.
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => match (true) {
            $method === 'DELETE'         => new MockResponse('', ['http_code' => 500]),
            str_ends_with($url, '/send') => GraphApiMock::json(['error' => ['code' => 'ErrorSendAsDenied']], 403, ['request-id' => 'req-9']),
            default                      => null,
        };
        $failure = $this->failure();
        self::assertSame(['draft-projects@example.com-3', 403, 'ErrorSendAsDenied', 'req-9'], [$failure->graphId, $failure->status, $failure->graphCode, $failure->requestId]);
        self::assertSame('Microsoft Graph send failed with HTTP 403 (ErrorSendAsDenied), request-id req-9.', $failure->getMessage());
        self::assertSame([], $this->bus->messages);
    }

    public function testAFailureBeforeTheDraftHasNoGraphId(): void
    {
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => $method === 'POST' && str_ends_with($url, '/messages') ? new MockResponse('', ['http_code' => 503]) : null;
        self::assertNull($this->failure()->graphId);
        self::assertNull(GraphException::invalidMessage('x')->graphId);
        self::assertNull(GraphException::ambiguous(GraphException::invalidMessage('x'))->graphId);
    }

    public function testTheGraphIdIsTheOneOfTheEventThatFollows(): void
    {
        $this->sendAnswers(503);
        $failure = $this->failure();
        $message = $this->bus->messages[0];
        self::assertInstanceOf(DeleteGraphDraft::class, $message);

        $this->handler()($message);
        self::assertEquals([new GraphUnsentDraftDeletedEvent('acme', self::DRAFT, self::MESSAGE_ID, $this->clock->now())], $this->events->events);
        self::assertSame($this->events->of(GraphUnsentDraftDeletedEvent::class)[0]->graphId, $failure->graphId);
        self::assertCount(1, $this->deletes());
        self::assertTrue($this->logger->has('draft of an unsent message deleted'));
    }

    public function testTheGraphIdIsNeverInAMessageALogLineOrMessengersErrorDetails(): void
    {
        $this->sendAnswers(503);
        $failure = $this->failure();
        self::assertStringNotContainsString(self::DRAFT, $failure->getMessage());
        self::assertStringNotContainsString(self::DRAFT, (string) json_encode($this->logger->records));

        // Messenger stores this stamp with a failed message. The trace arguments of the test process are not part of it.
        $wrapped = new HandlerFailedException(new Envelope(new DeleteGraphDraft('acme', 'other')), [$failure]);
        self::assertStringNotContainsString(self::DRAFT, serialize(ErrorDetailsStamp::create($wrapped)));

        // The mailer transport keeps the exception as the previous one, with its id.
        try {
            (new GraphTransport($this->sender()))->send((new Email())->from('app@example.com')->to('client@example.net')->subject('Hi')->text('Hi'));
            self::fail('Expected a transport failure.');
        } catch (TransportException $e) {
            self::assertStringNotContainsString('draft-projects', $e->getMessage());
            $previous = $e->getPrevious();
            self::assertInstanceOf(GraphException::class, $previous);
            self::assertSame('draft-projects@example.com-2', $previous->graphId);
        }
    }

    public function testACopyWithTheGraphIdKeepsEveryField(): void
    {
        $original = GraphException::status('send', 429, 'TooManyRequests', 'req-1', 7, 'AADSTS50011', 2);
        $copy     = $original->withGraphId('abc');
        self::assertSame(
            [$original->getMessage(), $original->reason, 429, 'TooManyRequests', 'req-1', 7, 'AADSTS50011', 2, 'abc'],
            [$copy->getMessage(), $copy->reason, $copy->status, $copy->graphCode, $copy->requestId, $copy->retryAfter, $copy->entraCode, $copy->clientRetries, $copy->graphId],
        );
        self::assertNull($original->graphId);
        $ambiguous = GraphException::ambiguous($copy);
        self::assertSame([429, 'TooManyRequests', 'req-1', 2, 'abc'], [$ambiguous->status, $ambiguous->graphCode, $ambiguous->requestId, $ambiguous->clientRetries, $ambiguous->graphId]);
    }

    public function testTheCleanUpReportsAMessageThatWasSent(): void
    {
        $this->mock->draftState = false;
        foreach ([['conv-9', 'conv-9'], ['', null], [null, null]] as [$reported, $expected]) {
            $this->events->events          = [];
            $this->mock->draftConversation = $reported;
            $this->handler()(new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID));
            self::assertEquals([new GraphDraftFoundSentEvent('acme', self::DRAFT, self::MESSAGE_ID, $this->clock->now(), $expected)], $this->events->events);
        }
        self::assertCount(3, $this->reads(), 'one read each: no extra call for the conversation');
        self::assertCount(0, $this->deletes());
        self::assertTrue($this->logger->has('the message was sent; nothing deleted'));
        self::assertStringNotContainsString(self::DRAFT, (string) json_encode($this->logger->records));
        self::assertStringNotContainsString(self::MESSAGE_ID, (string) json_encode($this->logger->records));
    }

    /**
     * @return iterable<string, array{0: int, 1: int}> status of the read, status of the delete
     */
    public static function missingMessages(): iterable
    {
        yield 'gone at the read' => [404, 204];
        yield 'gone at the delete' => [200, 404];
    }

    #[DataProvider('missingMessages')]
    public function testAMissingMessageIsUnresolvedNeverSent(int $read, int $delete): void
    {
        $this->cleanUpAnswers(static fn (): MockResponse => GraphApiMock::json($read === 200 ? ['isDraft' => true, 'parentFolderId' => 'folder-drafts'] : ['error' => ['code' => 'ErrorItemNotFound']], $read), $delete);

        self::assertFalse($this->sender()->deleteDraftIfStillDraft('acme', self::DRAFT));
        self::assertEquals([new GraphDraftCleanupUnresolvedEvent('acme', self::DRAFT, null, GraphDraftCleanupUnresolvedEvent::REASON_NOT_FOUND, $this->clock->now())], $this->events->events);
        self::assertTrue($this->logger->has('whether the message was sent is unknown'));
        self::assertStringNotContainsString(self::DRAFT, (string) json_encode($this->logger->records));
    }

    /**
     * @return iterable<string, array{0: Closure(): MockResponse, 1: int}> the answer of the read, status of the delete
     */
    public static function undecided(): iterable
    {
        yield 'the read fails' => [static fn (): MockResponse => new MockResponse('', ['http_code' => 503]), 204];
        yield 'no answer' => [static fn (): MockResponse => throw new HttpTransportException('timeout'), 204];
        yield 'no flag' => [static fn (): MockResponse => GraphApiMock::json(['id' => 'x']), 204];
        yield 'a flag that is not a boolean' => [static fn (): MockResponse => GraphApiMock::json(['isDraft' => 'false']), 204];
        yield 'the delete fails' => [static fn (): MockResponse => GraphApiMock::json(['isDraft' => true, 'parentFolderId' => 'folder-drafts']), 500];
        yield 'no folder' => [static fn (): MockResponse => GraphApiMock::json(['isDraft' => true]), 204];
    }

    /**
     * @param Closure(): MockResponse $read
     */
    #[DataProvider('undecided')]
    public function testAnUndecidedCleanUpFailsItsMessageAndReportsNothing(Closure $read, int $delete): void
    {
        $this->cleanUpAnswers($read, $delete);

        try {
            $this->handler()(new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID));
            self::fail('Messenger must retry this message.');
        } catch (GraphException) {
            self::assertSame([], $this->events->events);
        }
    }

    public function testA404OfTheTokenEndpointSaysNothingAboutTheMessage(): void
    {
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/oauth2/') ? GraphApiMock::json(['error' => 'not_found'], 404) : null;

        $this->expectException(GraphException::class);
        try {
            $this->sender()->deleteDraftIfStillDraft('acme', self::DRAFT);
        } finally {
            self::assertSame([], $this->events->events);
        }
    }

    public function testANewDeliveryWithoutTheRecordOfTheDeleteIsUnresolved(): void
    {
        // The worker died before the retry was stored, or the transport sent the received body again.
        $deleted              = false;
        $this->mock->override = static function (string $method, string $url) use (&$deleted): ?MockResponse {
            if ($method === 'DELETE') {
                $deleted = true;

                return new MockResponse('', ['http_code' => 204]);
            }

            return $deleted && str_contains($url, '$select=isDraft') ? GraphApiMock::json(['error' => ['code' => 'ErrorItemNotFound']], 404) : null;
        };
        $this->events->throw = new RuntimeException('listener down');
        $message             = new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID);

        try {
            $this->handler()($message);
            self::fail('The failure of a listener must reach Messenger.');
        } catch (RuntimeException $e) {
            self::assertSame('listener down', $e->getMessage());
        }
        $this->events->throw = null;
        $this->handler()(new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID));
        self::assertCount(1, $this->events->events);
        self::assertCount(1, $this->events->of(GraphDraftCleanupUnresolvedEvent::class), 'a person decides: never a second permission');
    }

    /**
     * What Graph may answer for a message that MailKit deleted: not documented, so both must end the same.
     *
     * @return iterable<string, array{0: bool}>
     */
    public static function answersForADeletedMessage(): iterable
    {
        yield 'not found' => [false];
        yield 'still there, as a draft in Deleted Items' => [true];
    }

    #[DataProvider('answersForADeletedMessage')]
    public function testARetryThatKnowsItsOwnDeleteReportsItAgain(bool $stillThere): void
    {
        $deleted              = false;
        $this->mock->override = function (string $method, string $url) use (&$deleted, $stillThere): ?MockResponse {
            if ($method === 'DELETE') {
                $deleted                 = true;
                $this->mock->draftFolder = GraphApiMock::DELETED_ITEMS;

                return new MockResponse('', ['http_code' => 204]);
            }

            return $deleted && !$stillThere && str_contains($url, '$select=isDraft') ? GraphApiMock::json(['error' => ['code' => 'ErrorItemNotFound']], 404) : null;
        };
        $message             = new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID);
        $this->events->throw = new RuntimeException('listener down');
        try {
            $this->handler()($message);
            self::fail('The failure of a listener must reach Messenger.');
        } catch (RuntimeException) {
            self::assertTrue($message->draftDeleted);
        }

        // Messenger sends the same object for the retry.
        $this->events->throw  = null;
        $this->events->events = [];
        $retried              = unserialize(serialize($message));
        self::assertInstanceOf(DeleteGraphDraft::class, $retried);
        $this->handler()($retried);
        self::assertEquals([new GraphUnsentDraftDeletedEvent('acme', self::DRAFT, self::MESSAGE_ID, $this->clock->now())], $this->events->events);
        self::assertCount(1, $this->deletes(), 'deleted once');

        // A message that was sent after all is still the last word.
        $this->mock->override    = null;
        $this->mock->draftState  = false;
        $this->mock->draftFolder = 'folder-sentitems';
        $this->handler()($retried);
        self::assertCount(1, $this->events->of(GraphDraftFoundSentEvent::class));
    }

    public function testADraftInDeletedItemsThatMailKitDidNotDeleteIsUnresolvedAndStaysThere(): void
    {
        // A person threw it away, or a clean-up whose worker died.
        $this->mock->draftFolder = GraphApiMock::DELETED_ITEMS;

        $this->handler()(new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID));
        self::assertEquals([new GraphDraftCleanupUnresolvedEvent('acme', self::DRAFT, self::MESSAGE_ID, 'draft_in_deleted_items', $this->clock->now())], $this->events->events);
        self::assertCount(0, $this->deletes());
        self::assertCount(1, $this->folderReads());
    }

    /**
     * @return iterable<string, array{0: Closure(): MockResponse, 1: bool}> answer of the folder read, whether it may work later
     */
    public static function unreadableFolders(): iterable
    {
        yield 'throttled' => [static fn (): MockResponse => new MockResponse('', ['http_code' => 429]), true];
        yield 'a gateway error' => [static fn (): MockResponse => new MockResponse('', ['http_code' => 504]), true];
        yield 'no answer' => [static fn (): MockResponse => throw new HttpTransportException('timeout'), true];
        yield 'forbidden' => [static fn (): MockResponse => new MockResponse('', ['http_code' => 403]), false];
        yield 'no id' => [static fn (): MockResponse => GraphApiMock::json(['displayName' => 'x']), false];
    }

    /**
     * @param Closure(): MockResponse $answer
     */
    #[DataProvider('unreadableFolders')]
    public function testWithoutTheFolderADraftIsNotDeletedAndTheMessageFails(Closure $answer, bool $transient): void
    {
        $this->folderAnswers($answer);

        try {
            $this->handler()(new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID));
            self::fail('Messenger must retry this message.');
        } catch (GraphException $e) {
            self::assertSame($transient, $e->isRetryable());
            self::assertSame([], $this->events->events);
            self::assertCount(0, $this->deletes());
        }
    }

    /**
     * @param Closure(): MockResponse $answer
     */
    #[DataProvider('unreadableFolders')]
    public function testWithoutTheFolderNothingIsReportedAsSent(Closure $answer, bool $transient): void
    {
        $this->mock->draftState = false;
        $this->folderAnswers($answer);
        $message = new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID);

        if (!$transient) {
            $this->handler()($message);
            self::assertEquals([new GraphDraftCleanupUnresolvedEvent('acme', self::DRAFT, self::MESSAGE_ID, 'sent_unconfirmed', $this->clock->now())], $this->events->events);

            return;
        }
        try {
            $this->handler()($message);
            self::fail('Messenger must retry this message.');
        } catch (GraphException) {
            self::assertSame([], $this->events->events);
        }
        $this->mock->override = null;
        $this->handler()($message);
        self::assertCount(1, $this->events->events);
        self::assertCount(1, $this->events->of(GraphDraftFoundSentEvent::class), 'the retry settles it');
    }

    /**
     * @param Closure(): MockResponse $answer
     */
    #[DataProvider('unreadableFolders')]
    public function testTheFolderDoesNotMatterWhenTheMessageIsGoneOrItsDeleteIsRecorded(Closure $answer, bool $transient): void
    {
        $this->folderAnswers($answer);
        $message               = new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID);
        $message->draftDeleted = true;
        $this->handler()($message);
        self::assertCount(1, $this->events->of(GraphUnsentDraftDeletedEvent::class));

        $this->mock->override = static fn (string $method, string $url): ?MockResponse => match (true) {
            str_contains($url, '/mailFolders/deleteditems') => $answer(),
            str_contains($url, '$select=isDraft')           => GraphApiMock::json(['error' => ['code' => 'ErrorItemNotFound']], 404),
            default                                         => null,
        };
        $this->handler()(new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID));
        self::assertSame('not_found', $this->events->of(GraphDraftCleanupUnresolvedEvent::class)[0]->reason);
        self::assertCount(0, $this->deletes());
    }

    public function testATokenErrorDuringTheFolderReadIsRetriedWhenItMayPass(): void
    {
        foreach ([502 => true, 400 => false] as $status => $transient) {
            $this->events->events   = [];
            $this->mock->draftState = false;
            $tokens                 = 0;
            // Only the folder read gets no token.
            $this->mock->override = static function (string $method, string $url) use (&$tokens, $status): ?MockResponse {
                return str_contains($url, '/oauth2/') && ++$tokens === 1 ? GraphApiMock::json(['error' => 'server_error'], $status) : null;
            };
            $handler = $this->handler();
            $message = new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID);
            $failure = null;
            try {
                $handler($message);
            } catch (GraphException $failure) {
                self::assertSame([GraphException::REASON_AUTHENTICATION, $status, false], [$failure->reason, $failure->status, $failure->isRetryable()]);
                self::assertSame([], $this->events->events);
                $handler($message);
            }
            self::assertSame($transient, $failure instanceof GraphException);
            self::assertCount(1, $this->events->events);
            self::assertInstanceOf($transient ? GraphDraftFoundSentEvent::class : GraphDraftCleanupUnresolvedEvent::class, $this->events->events[0]);
        }
    }

    public function testASendCompletedDuringTheFolderReadIsNotDeleted(): void
    {
        $this->folderAnswers(function (): MockResponse {
            $this->mock->draftState = false;

            return GraphApiMock::json(['id' => GraphApiMock::DELETED_ITEMS]);
        });

        $this->handler()(new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID));
        self::assertCount(0, $this->deletes());
        self::assertCount(1, $this->events->events);
        self::assertCount(1, $this->events->of(GraphDraftFoundSentEvent::class));
    }

    public function testNoCallStandsBetweenTheStateOfTheDraftAndItsDelete(): void
    {
        $this->handler()(new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID));

        self::assertSame(['GET', 'DELETE'], array_column(array_slice($this->mock->requests, -2), 'method'));
        self::assertStringContainsString('$select=isDraft', $this->mock->requests[count($this->mock->requests) - 2]['url']);
    }

    public function testAMessageInDeletedItemsIsNeverReportedAsSent(): void
    {
        $this->mock->draftState = false;
        foreach ([GraphApiMock::DELETED_ITEMS, null] as $folder) {
            foreach ([false, true] as $deletedByMailKit) {
                $this->mock->draftFolder = $folder;
                $this->events->events    = [];
                $message                 = new DeleteGraphDraft('acme', self::DRAFT);
                $message->draftDeleted   = $deletedByMailKit;
                $this->handler()($message);
                self::assertEquals([new GraphDraftCleanupUnresolvedEvent('acme', self::DRAFT, null, GraphDraftCleanupUnresolvedEvent::REASON_SENT_UNCONFIRMED, $this->clock->now())], $this->events->events);
            }
        }
        self::assertCount(4, $this->folderReads(), 'read before the message, so always');
        self::assertCount(0, $this->deletes());
    }

    /**
     * @return iterable<string, array{0: int, 1: bool}> status of the delete without a confirmation, whether it may have worked
     */
    public static function unconfirmedDeletes(): iterable
    {
        yield 'a gateway error' => [504, true];
        yield 'throttled' => [429, true];
        yield 'refused' => [403, false];
    }

    #[DataProvider('unconfirmedDeletes')]
    public function testADraftFoundInDeletedItemsAfterALostAnswerWasDeletedByMailKit(int $status, bool $mayHaveWorked): void
    {
        $this->cleanUpAnswers(static fn (): MockResponse => GraphApiMock::json(['isDraft' => true, 'parentFolderId' => 'folder-drafts']), $status);
        $message = new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID);
        try {
            $this->handler()($message);
            self::fail('Messenger must retry this message.');
        } catch (GraphException) {
            self::assertSame([$mayHaveWorked, false], [$message->deleteTried, $message->draftDeleted]);
        }

        $this->mock->override    = null;
        $this->mock->draftFolder = GraphApiMock::DELETED_ITEMS;
        $this->handler()($message);
        self::assertCount(1, $this->events->events);
        self::assertInstanceOf($mayHaveWorked ? GraphUnsentDraftDeletedEvent::class : GraphDraftCleanupUnresolvedEvent::class, $this->events->events[0]);
        self::assertCount(1, $this->deletes(), 'not deleted a second time');
    }

    public function testADeleteWithoutAnAnswerThatDidNotWorkIsRepeated(): void
    {
        $message              = new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID);
        $message->deleteTried = true;

        $this->handler()($message);
        self::assertCount(1, $this->deletes());
        self::assertCount(1, $this->events->of(GraphUnsentDraftDeletedEvent::class));
    }

    public function testARedeliveryCanFindSentWhatWasReportedAsDeleted(): void
    {
        // Exchange completed the send at the moment of the delete: the later event is the last word.
        $message = new DeleteGraphDraft('acme', self::DRAFT, self::MESSAGE_ID);
        $this->handler()($message);
        $this->mock->draftState = false;
        $this->handler()($message);

        [$first, $second] = $this->events->events;
        self::assertInstanceOf(GraphUnsentDraftDeletedEvent::class, $first);
        self::assertInstanceOf(GraphDraftFoundSentEvent::class, $second);
        self::assertSame($first->graphId, $second->graphId);
    }

    public function testAMessageQueuedBefore2190IsStillHandled(): void
    {
        // The native serializer leaves a property the stored message did not have uninitialised.
        $message = unserialize(sprintf('O:%d:"%s":2:{s:7:"profile";s:4:"acme";s:7:"graphId";s:%d:"%s";}', strlen(DeleteGraphDraft::class), DeleteGraphDraft::class, strlen(self::DRAFT), self::DRAFT));
        self::assertInstanceOf(DeleteGraphDraft::class, $message);

        $this->handler()($message);
        self::assertEquals([new GraphUnsentDraftDeletedEvent('acme', self::DRAFT, null, $this->clock->now())], $this->events->events);
    }

    public function testABadIdReadsAndDeletesNothing(): void
    {
        try {
            $this->handler()(new DeleteGraphDraft('acme', 'not an id'));
            self::fail('Expected an unrecoverable failure.');
        } catch (UnrecoverableMessageHandlingException) {
            self::assertSame([], $this->mock->requests);
        }

        try {
            $this->sender()->deleteDraftIfStillDraft('acme', '');
            self::fail('Expected a refusal.');
        } catch (GraphException $e) {
            self::assertSame(GraphException::REASON_INVALID_MESSAGE, $e->reason);
            self::assertSame([], $this->mock->requests);
        }
    }

    public function testTheCleanUpWorksWithoutDispatcherAndClock(): void
    {
        $plain = $this->sender(events: false);
        self::assertTrue($plain->deleteDraftIfStillDraft('acme', self::DRAFT));
        $this->mock->draftState = false;
        self::assertFalse($plain->deleteDraftIfStillDraft('acme', self::DRAFT));
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '$select=isDraft') ? new MockResponse('{}', ['http_code' => 404]) : null;
        self::assertFalse($plain->deleteDraftIfStillDraft('acme', self::DRAFT));

        // Without a clock the time of the event is the system time.
        $this->mock->override = null;
        $sender               = new GraphMailSender($this->mailboxes(), $this->api(), new GraphSendLimits(), dispatcher: $this->events);
        $sender->deleteDraftIfStillDraft('acme', self::DRAFT);
        self::assertGreaterThan(0, $this->events->of(GraphDraftFoundSentEvent::class)[0]->occurredAt->getTimestamp());
    }

    /**
     * `POST …/send` answers this status; `DELETE` too when given.
     */
    private function sendAnswers(int $status, ?int $retryAfter = null, ?int $delete = null): void
    {
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => match (true) {
            str_ends_with($url, '/send')             => new MockResponse('', ['http_code' => $status, 'response_headers' => $retryAfter !== null ? ['Retry-After' => (string) $retryAfter] : []]),
            $method === 'DELETE' && $delete !== null => new MockResponse('{}', ['http_code' => $delete]),
            default                                  => null,
        };
    }

    /**
     * `POST …/send` answers these statuses in turn.
     *
     * @param list<int> $statuses
     */
    private function sendsAnswer(array $statuses, string $lastBody = ''): void
    {
        $this->mock->override = static function (string $method, string $url) use (&$statuses, $lastBody): ?MockResponse {
            if (!str_ends_with($url, '/send')) {
                return null;
            }
            $status = array_shift($statuses);
            self::assertIsInt($status, 'one send too many');

            return new MockResponse($statuses === [] ? $lastBody : '', ['http_code' => $status]);
        };
    }

    /**
     * Symfony's client that repeats a 503 once by itself.
     */
    private function retrying(): HttpClientInterface
    {
        return new RetryableHttpClient($this->mock->client(), new GenericRetryStrategy([503], 0), 1);
    }

    /**
     * @param Closure(): MockResponse $read
     */
    private function cleanUpAnswers(Closure $read, int $delete): void
    {
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => match (true) {
            str_contains($url, '$select=isDraft') => $read(),
            $method === 'DELETE'                  => new MockResponse($delete === 204 ? '' : '{}', ['http_code' => $delete]),
            default                               => null,
        };
    }

    private function failure(?GraphMailSender $sender = null, ?GraphOutgoingMail $mail = null): GraphException
    {
        try {
            ($sender ?? $this->sender())->send($mail ?? $this->mail());
        } catch (GraphException $e) {
            return $e;
        }
        self::fail('Expected a Graph failure.');
    }

    /**
     * @return list<array{method: string, url: string, headers: array<string, string>, body: string}>
     */
    private function reads(): array
    {
        return $this->mock->matching('$select=isDraft,conversationId,parentFolderId', 'GET');
    }

    /**
     * @return list<array{method: string, url: string, headers: array<string, string>, body: string}>
     */
    private function deletes(): array
    {
        return $this->mock->matching('/messages/draft-', 'DELETE');
    }

    /**
     * @param Closure(): MockResponse $answer
     */
    private function folderAnswers(Closure $answer): void
    {
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/mailFolders/deleteditems') ? $answer() : null;
    }

    /**
     * @return list<array{method: string, url: string, headers: array<string, string>, body: string}>
     */
    private function folderReads(): array
    {
        return $this->mock->matching('/mailFolders/deleteditems', 'GET');
    }

    /**
     * The first message given to the bus (read through a method: the closures of the bus fill the list).
     */
    private function firstDispatched(): object
    {
        self::assertArrayHasKey(0, $this->bus->messages);

        return $this->bus->messages[0];
    }

    private function handler(): DeleteGraphDraftHandler
    {
        return new DeleteGraphDraftHandler($this->sender());
    }

    private function sender(?HttpClientInterface $client = null, bool $bus = true, bool $events = true): GraphMailSender
    {
        return new GraphMailSender($this->mailboxes(), $this->api($client), new GraphSendLimits(), $this->logger, $bus ? $this->bus : null, 5000, $events ? $this->events : null, $events ? $this->clock : null);
    }

    private function api(?HttpClientInterface $client = null): GraphApiClient
    {
        $client ??= $this->mock->client();

        return new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter()), GraphApiClient::DEFAULT_UPLOAD_HOSTS, 5.0, $this->logger);
    }

    private function mailboxes(): GraphMailboxProviderInterface
    {
        return new class implements GraphMailboxProviderInterface {
            public function mailbox(string $profile): GraphMailbox
            {
                return GraphApiMock::mailboxA();
            }

            public function defaultProfile(): string
            {
                return 'acme';
            }
        };
    }

    /**
     * @param list<GraphAttachment> $attachments
     * @param list<GraphRecipient> $bcc
     */
    private function mail(array $attachments = [], array $bcc = []): GraphOutgoingMail
    {
        return new GraphOutgoingMail([new GraphRecipient('client@example.net')], 'Subject', 'Text', bcc: $bcc, attachments: $attachments, messageId: self::MESSAGE_ID);
    }
}
