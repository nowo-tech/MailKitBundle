<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph\Inbound;

use ArrayObject;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use Nowo\MailKitBundle\Concurrency\StorageConflicts;
use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Nowo\MailKitBundle\Graph\Inbound\GraphInboundProcessor;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundAction;
use Nowo\MailKitBundle\Graph\Inbound\InboundAttachment;
use Nowo\MailKitBundle\Graph\Inbound\InboundHtmlSanitizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundLimits;
use Nowo\MailKitBundle\Graph\Inbound\Store\GraphInboundStore;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\GraphInboundFixtures;
use Nowo\MailKitBundle\Tests\Support\HostGraphMailboxProvider;
use Nowo\MailKitBundle\Tests\Support\InboundStoreTrait;
use Nowo\MailKitBundle\Tests\Support\RecordingInboundHandler;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use Nowo\MailKitBundle\Tests\Support\StatementHookMiddleware;
use Nowo\MailKitBundle\Tests\Support\StorageFailures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;
use Throwable;

use function array_filter;
use function array_map;
use function array_values;
use function is_string;
use function print_r;
use function rawurldecode;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function strlen;

final class GraphInboundProcessorTest extends TestCase
{
    use InboundStoreTrait;

    private GraphApiMock $mock;

    private RecordingInboundHandler $handler;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->mock    = new GraphApiMock();
        $this->handler = new RecordingInboundHandler();
        $this->logger  = new RecordingLogger();
    }

    private function processor(?InboundLimits $limits = null, ?GraphInboundStore $store = null): GraphInboundProcessor
    {
        $client = $this->mock->client();

        return new GraphInboundProcessor(
            new HostGraphMailboxProvider(),
            new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter())),
            $store ?? $this->inboundStore(),
            $this->handler,
            new GraphMessageNormalizer(new InboundHtmlSanitizer()),
            $limits ?? new InboundLimits(),
            900,
            $this->logger,
        );
    }

    /**
     * @param list<mixed> $attachments
     * @param array<string, mixed> $overrides
     */
    private function deliver(string $id, array $attachments = [], array $overrides = []): void
    {
        $this->mock->inbox['projects@example.com'][$id] = GraphInboundFixtures::message($id, $overrides + ['hasAttachments' => $attachments !== [], '_attachments' => $attachments]);
    }

    /**
     * @return array<string, mixed>
     */
    private function file(string $id, string $name, string $bytes, string $declared = 'application/pdf', ?int $size = null, bool $inline = false, ?string $contentId = null): array
    {
        return ['@odata.type' => '#microsoft.graph.fileAttachment', 'id' => $id, 'name' => $name, 'contentType' => $declared, 'size' => $size ?? strlen($bytes), 'isInline' => $inline, '_bytes' => $bytes] + ($contentId !== null ? ['contentId' => $contentId] : []);
    }

    /**
     * Answers the Content-ID lookup of every attachment with an error (0: a network failure).
     */
    private function refuseLookups(int $status, string $code): void
    {
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, 'fileAttachment/contentId') ? ($status === 0 ? new MockResponse('', ['error' => 'connection reset']) : GraphApiMock::json(['error' => ['code' => $code, 'message' => 'secret payload']], $status)) : null;
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function refusedLookups(): iterable
    {
        yield 'bad request' => [400, 'BadRequest'];
        yield 'one attachment forbidden, not the mailbox' => [403, 'ErrorItemAccessRefused'];
        yield 'not found' => [404, 'ErrorItemNotFound'];
    }

    #[DataProvider('refusedLookups')]
    public function testARefusedContentIdLookupStillHandsTheMessageOver(int $status, string $code): void
    {
        $this->deliver('m1', [
            $this->file('a1', 'logo.png', GraphInboundFixtures::PNG, 'image/png', null, true, '<logo@client>'),
            $this->file('a2', 'plan.png', GraphInboundFixtures::PNG, 'image/png', null, true, '<plan@client>'),
        ]);
        $this->refuseLookups($status, $code);
        self::assertSame(InboundAction::Route, $this->processor()->process('acme', 'm1')?->action);

        self::assertCount(1, $this->handler->messages);
        self::assertSame([[null, true, true], [null, true, true]], array_map(static fn (InboundAttachment $a): array => [$a->contentId, $a->inline, $a->isAccepted()], $this->handler->messages[0]->attachments));
        self::assertSame(['logo.png' => GraphInboundFixtures::PNG, 'plan.png' => GraphInboundFixtures::PNG], $this->handler->bytes[0]);
        self::assertCount(2, $this->mock->matching('$select=id,isInline,microsoft.graph.fileAttachment/contentId'), 'one lookup per image');
        $warnings = array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['level'] === 'warning'));
        self::assertSame([['level' => 'warning', 'message' => 'Microsoft Graph refused the Content-ID lookup of an inline attachment; the message is delivered without it.', 'context' => ['bundle' => 'NowoMailKitBundle', 'profile' => 'acme', 'operation' => 'read attachment', 'status' => $status, 'code' => $code]]], $warnings);
    }

    /**
     * @return iterable<string, array{int, string, bool}>
     */
    public static function failedLookups(): iterable
    {
        yield 'throttled' => [429, 'TooManyRequests', true];
        yield 'unavailable' => [503, 'ServiceUnavailable', true];
        yield 'request timeout' => [408, 'RequestTimeout', true];
        yield 'too early' => [425, 'TooEarly', true];
        yield 'throttled, answer over the size limit' => [429, str_repeat('x', 70_000), true];
        yield 'server error, answer over the size limit' => [502, str_repeat('x', 70_000), true];
        yield 'network' => [0, '', true];
        yield 'token refused' => [401, 'InvalidAuthenticationToken', false];
        yield 'permission missing' => [403, 'ErrorAccessDenied', false];
    }

    #[DataProvider('failedLookups')]
    public function testAnyOtherContentIdLookupFailureIsStillThrown(int $status, string $code, bool $retryable): void
    {
        $this->deliver('m1', [$this->file('a1', 'logo.png', GraphInboundFixtures::PNG, 'image/png', null, true, '<logo@client>')]);
        $this->refuseLookups($status, $code);
        $processor = $this->processor();

        try {
            $processor->process('acme', 'm1');
            self::fail('Expected a Graph failure.');
        } catch (GraphException $failure) {
            self::assertSame([$status === 0 ? null : $status, $retryable], [$failure->status, $failure->isRetryable()]);
        }

        // The claim was released and nothing was handed over: the retry hands the message over, once.
        $this->mock->override = null;
        self::assertSame(InboundAction::Route, $processor->process('acme', 'm1')?->action);
        self::assertCount(1, $this->handler->messages);
        self::assertSame('logo@client', $this->handler->messages[0]->attachments[0]->contentId);
    }

    /**
     * @return array<string, mixed>
     */
    private static function inlineOnly(): array
    {
        return ['hasAttachments' => false, 'body' => ['contentType' => 'html', 'content' => '<img src="cid:logo@client">']];
    }

    public function testAMessageWithOnlyInlineImagesIsHandedOverOnceWithThem(): void
    {
        $this->deliver('m1', [$this->file('a1', 'logo.png', GraphInboundFixtures::PNG, 'image/png', null, true, '<logo@client>')], self::inlineOnly());
        $processor = $this->processor();
        self::assertSame(InboundAction::Route, $processor->process('acme', 'm1')?->action);
        self::assertNull($processor->process('acme', 'm1'), 'a redelivery is skipped');

        self::assertCount(1, $this->handler->messages);
        $attachments = $this->handler->messages[0]->attachments;
        self::assertSame([['logo@client', true, true]], array_map(static fn (InboundAttachment $a): array => [$a->contentId, $a->inline, $a->isAccepted()], $attachments));
        self::assertSame(['logo.png' => GraphInboundFixtures::PNG], $this->handler->bytes[0]);
    }

    public function testAMessageWithoutInlineImagesCostsNoExtraRequest(): void
    {
        $this->deliver('m1', [], ['body' => ['contentType' => 'html', 'content' => '<p>cid:logo@client</p><img src="https://cdn.example.net/a.png">']]);
        self::assertSame(InboundAction::Route, $this->processor()->process('acme', 'm1')?->action);
        self::assertCount(1, $this->mock->matching('https://graph.microsoft.com/'));
    }

    public function testARefusedListOfInlineImagesNeverKeepsTheMessageBack(): void
    {
        foreach ([400 => 'ErrorInvalidRequest', 403 => 'ErrorItemAccessRefused'] as $status => $code) {
            $this->deliver('m' . $status, [$this->file('a1', 'logo.png', GraphInboundFixtures::PNG, 'image/png', null, true, '<logo@client>')], self::inlineOnly());
            $this->handler         = new RecordingInboundHandler();
            $this->logger->records = [];
            $this->mock->override  = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/attachments?$select=') ? GraphApiMock::json(['error' => ['code' => $code, 'message' => 'secret payload']], $status) : null;
            self::assertSame(InboundAction::Route, $this->processor()->process('acme', 'm' . $status)?->action);
            self::assertSame([], $this->handler->messages[0]->attachments);
            $warnings = array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['level'] === 'warning'));
            self::assertSame([['level' => 'warning', 'message' => 'Microsoft Graph refused the inline images of a message; the message is delivered without them.', 'context' => ['bundle' => 'NowoMailKitBundle', 'profile' => 'acme', 'status' => $status, 'code' => $code]]], $warnings);
        }
    }

    public function testARefusedInlineImageIsRejectedAloneAndTheOthersAreKept(): void
    {
        foreach ([400 => 'ErrorInvalidRequest', 403 => 'ErrorItemAccessRefused'] as $status => $code) {
            $this->deliver('m' . $status, [
                $this->file('a1', 'logo.png', GraphInboundFixtures::PNG, 'image/png', null, true, '<logo@client>'),
                $this->file('a2', 'photo.png', GraphInboundFixtures::PNG, 'image/png', null, true, '<photo@client>'),
                $this->file('a3', 'sign.png', GraphInboundFixtures::PNG, 'image/png', null, true, '<sign@client>'),
            ], self::inlineOnly());
            $this->handler         = new RecordingInboundHandler();
            $this->logger->records = [];
            $this->mock->override  = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/attachments/a2/$value') ? GraphApiMock::json(['error' => ['code' => $code, 'message' => 'secret payload']], $status) : null;
            self::assertSame(InboundAction::Route, $this->processor()->process('acme', 'm' . $status)?->action);
            self::assertSame([['logo@client', null], ['photo@client', InboundAttachment::REJECTED_UNAVAILABLE], ['sign@client', null]], array_map(static fn (InboundAttachment $a): array => [$a->contentId, $a->rejection], $this->handler->messages[0]->attachments));
            $warnings = array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['level'] === 'warning'));
            self::assertSame([['level' => 'warning', 'message' => 'Microsoft Graph refused an inline image of a message; the message is delivered with it marked unavailable.', 'context' => ['bundle' => 'NowoMailKitBundle', 'profile' => 'acme', 'operation' => 'read attachment', 'status' => $status, 'code' => $code]]], $warnings);
        }
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function failedInlineDownloads(): iterable
    {
        yield 'request timeout' => [408, 'RequestTimeout'];
        yield 'throttled' => [429, 'TooManyRequests'];
        yield 'token refused' => [401, 'InvalidAuthenticationToken'];
        yield 'permission missing' => [403, 'ErrorAccessDenied'];
        yield 'mailbox gone' => [404, 'MailboxNotEnabledForRESTAPI'];
    }

    #[DataProvider('failedInlineDownloads')]
    public function testAnyOtherFailureOfAnInlineImageIsThrown(int $status, string $code): void
    {
        $this->deliver('m1', [$this->file('a1', 'logo.png', GraphInboundFixtures::PNG, 'image/png', null, true, '<logo@client>')], self::inlineOnly());
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/attachments/a1/$value') ? GraphApiMock::json(['error' => ['code' => $code]], $status) : null;

        try {
            $this->processor()->process('acme', 'm1');
            self::fail('Expected a Graph failure.');
        } catch (GraphException $failure) {
            self::assertSame($status, $failure->status);
        }
        self::assertSame([], $this->handler->messages);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function failedInlineLists(): iterable
    {
        yield 'request timeout' => [408, 'RequestTimeout'];
        yield 'token refused' => [401, 'InvalidAuthenticationToken'];
        yield 'permission missing' => [403, 'ErrorAccessDenied'];
        yield 'mailbox gone' => [404, 'MailboxNotEnabledForRESTAPI'];
    }

    #[DataProvider('failedInlineLists')]
    public function testAnyOtherFailureOfTheInlineImagesIsThrown(int $status, string $code): void
    {
        $this->deliver('m1', [$this->file('a1', 'logo.png', GraphInboundFixtures::PNG, 'image/png', null, true, '<logo@client>')], self::inlineOnly());
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/attachments?$select=') ? GraphApiMock::json(['error' => ['code' => $code]], $status) : null;

        try {
            $this->processor()->process('acme', 'm1');
            self::fail('Expected a Graph failure.');
        } catch (GraphException $failure) {
            self::assertSame($status, $failure->status);
        }
        self::assertSame([], $this->handler->messages);
    }

    public function testAGoneAttachmentIsMarkedUnavailableAndTheMessageIsHandedOverOnce(): void
    {
        $this->deliver('m1', [
            $this->file('a1', 'secret-name.pdf', GraphInboundFixtures::PDF),
            $this->file('a2', 'plan.png', GraphInboundFixtures::PNG, 'image/png'),
        ]);
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/attachments/a1/$value') ? GraphApiMock::json(['error' => ['code' => 'ErrorItemNotFound', 'message' => 'secret payload']], 404) : null;
        $processor            = $this->processor();
        self::assertSame(InboundAction::Route, $processor->process('acme', 'm1')?->action);
        self::assertNull($processor->process('acme', 'm1'));

        self::assertCount(1, $this->handler->messages);
        [$gone, $plan] = $this->handler->messages[0]->attachments;
        self::assertSame(['secret-name.pdf', InboundAttachment::REJECTED_UNAVAILABLE, false, 0, null], [$gone->filename, $gone->rejection, $gone->isAccepted(), $gone->size, $gone->contentType]);
        self::assertTrue($plan->isAccepted());
        self::assertCount(2, $this->mock->matching('/attachments/a1/$value'), 'asked again once');
        $warnings = array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['level'] === 'warning'));
        self::assertSame([['level' => 'warning', 'message' => 'Microsoft Graph no longer has an attachment of an inbound message; the message is delivered with it marked unavailable.', 'context' => ['bundle' => 'NowoMailKitBundle', 'profile' => 'acme', 'operation' => 'read attachment', 'status' => 404, 'code' => 'ErrorItemNotFound']]], $warnings);
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function changedLists(): iterable
    {
        foreach (['files' => false, 'inline images only' => true] as $name => $inline) {
            yield $name . ': replaced under another id' => [$inline, true];
            yield $name . ': deleted' => [$inline, false];
        }
    }

    /**
     * The file leaves the list between the first listing and the download: nothing is handed over, and the retry takes the
     * list as it is then.
     */
    #[DataProvider('changedLists')]
    public function testAFileThatLeftTheListIsRetriedFromTheNewList(bool $inline, bool $replaced): void
    {
        $overrides = $inline ? self::inlineOnly() : ['hasAttachments' => true];
        $type      = $inline ? 'image/png' : 'application/pdf';
        $bytes     = $inline ? GraphInboundFixtures::PNG : GraphInboundFixtures::PDF;
        $keep      = $this->file('a2', 'keep', $bytes, $type, null, $inline);
        $this->deliver('m1', [$this->file('a1', 'moved', $bytes, $type, null, $inline), $keep], $overrides);
        $changed              = false;
        $this->mock->override = function (string $method, string $url) use (&$changed, $replaced, $overrides, $bytes, $type, $inline, $keep): ?MockResponse {
            if (!$changed && str_contains($url, '/attachments/a1/$value')) {
                $changed = true;
                $this->deliver('m1', $replaced ? [$this->file('b1', 'moved', $bytes, $type, null, $inline), $keep] : [$keep], $overrides);
            }

            return null;
        };
        $processor = $this->processor();

        try {
            $processor->process('acme', 'm1');
            self::fail('Expected a Graph failure.');
        } catch (GraphException $failure) {
            self::assertSame(404, $failure->status);
        }
        self::assertSame([], $this->handler->messages);

        self::assertSame(InboundAction::Route, $processor->process('acme', 'm1')?->action);
        self::assertCount(1, $this->handler->messages);
        self::assertSame($replaced ? [['moved', null], ['keep', null]] : [['keep', null]], array_map(static fn (InboundAttachment $a): array => [$a->filename, $a->rejection], $this->handler->messages[0]->attachments));
    }

    public function testAFailedSecondListingIsThrown(): void
    {
        $this->deliver('m1', [$this->file('a1', 'a.pdf', GraphInboundFixtures::PDF)]);
        $lists                = 0;
        $this->mock->override = static function (string $method, string $url) use (&$lists): ?MockResponse {
            return match (true) {
                str_contains($url, '/attachments/a1/$value')                  => GraphApiMock::json(['error' => ['code' => 'ErrorItemNotFound']], 404),
                str_contains($url, '/attachments?$select=') && ++$lists === 2 => GraphApiMock::json(['error' => ['code' => 'TooManyRequests']], 429),
                default                                                       => null,
            };
        };

        try {
            $this->processor()->process('acme', 'm1');
            self::fail('Expected a Graph failure.');
        } catch (GraphException $failure) {
            self::assertSame([429, true], [$failure->status, $failure->isRetryable()]);
        }
        self::assertSame([], $this->handler->messages);
    }

    public function testAPassing404OfAnAttachmentLosesNothing(): void
    {
        $this->deliver('m1', [$this->file('a1', 'a.pdf', GraphInboundFixtures::PDF)]);
        $calls                = 0;
        $this->mock->override = static function (string $method, string $url) use (&$calls): ?MockResponse {
            return str_contains($url, '/attachments/a1/$value') && ++$calls === 1 ? GraphApiMock::json(['error' => ['code' => 'ErrorItemNotFound']], 404) : null;
        };
        $this->processor()->process('acme', 'm1');
        self::assertTrue($this->handler->messages[0]->attachments[0]->isAccepted());
    }

    /**
     * @return iterable<string, array{int, string, int, string}>
     */
    public static function notAGoneAttachment(): iterable
    {
        yield 'mailbox gone, by its code' => [404, 'MailboxNotEnabledForRESTAPI', 200, ''];
        yield 'mailbox gone, unknown code' => [404, 'ErrorItemNotFound', 404, 'ErrorItemNotFound'];
        yield 'permission withdrawn' => [404, 'ErrorItemNotFound', 403, 'ErrorAccessDenied'];
        yield 'token refused' => [404, 'ErrorItemNotFound', 401, 'InvalidAuthenticationToken'];
        yield 'message check throttled' => [404, 'ErrorItemNotFound', 429, 'TooManyRequests'];
        yield 'unknown 403' => [403, 'ErrorSomethingElse', 200, ''];
        yield 'permission 403' => [403, 'ErrorAccessDenied', 200, ''];
        yield 'bad request' => [400, 'ErrorInvalidRequest', 200, ''];
    }

    #[DataProvider('notAGoneAttachment')]
    public function testAnyOtherFailureIsNeverTakenForAGoneAttachment(int $status, string $code, int $messageStatus, string $messageCode): void
    {
        $this->deliver('m1', [$this->file('a1', 'a.pdf', GraphInboundFixtures::PDF)]);
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => match (true) {
            str_contains($url, '/attachments/a1/$value')                             => GraphApiMock::json(['error' => ['code' => $code]], $status),
            $messageStatus !== 200 && str_ends_with($url, '/messages/m1?$select=id') => GraphApiMock::json(['error' => ['code' => $messageCode]], $messageStatus),
            default                                                                  => null,
        };
        $processor = $this->processor();

        try {
            $processor->process('acme', 'm1');
            self::fail('Expected a Graph failure.');
        } catch (GraphException $failure) {
            self::assertSame($status, $failure->status);
        }

        $this->mock->override = null;
        self::assertSame(InboundAction::Route, $processor->process('acme', 'm1')?->action);
        self::assertCount(1, $this->handler->messages, 'nothing was handed over before the retry');
        self::assertTrue($this->handler->messages[0]->attachments[0]->isAccepted());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function transientCalls(): iterable
    {
        foreach (['read message' => '/messages/m1?$select=', 'list' => '/attachments?$select=', 'download' => '/attachments/a1/$value'] as $name => $fragment) {
            foreach ([408, 425, 429, 500, 503] as $status) {
                yield $name . ' ' . $status => [$fragment, $status];
            }
        }
    }

    /**
     * An error page larger than every limit neither turns the message into an "oversized" one nor rejects its file.
     */
    #[DataProvider('transientCalls')]
    public function testAnOversizedTransientAnswerNeverChangesTheMessage(string $fragment, int $status): void
    {
        $this->deliver('m1', [$this->file('a1', 'a.pdf', GraphInboundFixtures::PDF)]);
        $sent                 = false;
        $this->mock->override = static function (string $method, string $url) use ($fragment, $status, &$sent): ?MockResponse {
            if ($sent || !str_contains($url, $fragment)) {
                return null;
            }
            $sent = true;

            return new MockResponse(str_repeat('x', 17_000_000), ['http_code' => $status]);
        };
        $processor = $this->processor(new InboundLimits(maxAttachmentBytes: 1_000_000));

        try {
            $processor->process('acme', 'm1');
            self::fail('Expected a Graph failure.');
        } catch (GraphException $failure) {
            self::assertSame([$status, true], [$failure->status, $failure->isRetryable()]);
        }
        self::assertSame([], $this->handler->messages);

        self::assertSame(InboundAction::Route, $processor->process('acme', 'm1')?->action);
        self::assertCount(1, $this->handler->messages);
        self::assertFalse($this->handler->messages[0]->oversized);
        self::assertTrue($this->handler->messages[0]->attachments[0]->isAccepted());
    }

    public function testRoutesAMessageWithItsAttachmentsOnce(): void
    {
        $this->deliver('m1', [
            $this->file('a1', '../../offer.pdf', GraphInboundFixtures::PDF),
            $this->file('a2', 'invoice.pdf', GraphInboundFixtures::EXE),
            $this->file('a3', 'plan.png', GraphInboundFixtures::PNG, 'image/png', null, true, '<plan@client>'),
            ['@odata.type' => '#microsoft.graph.itemAttachment', 'id' => 'a4', 'name' => 'Original message', 'contentType' => null, 'size' => 900, 'isInline' => false],
            ['@odata.type' => '#microsoft.graph.referenceAttachment', 'id' => 'a5', 'name' => 'Cloud link', 'size' => 10],
            'garbage',
        ]);
        $processor = $this->processor();
        $decision  = $processor->process('acme', 'm1');

        self::assertSame(InboundAction::Route, $decision?->action);
        self::assertSame('acme:t-42', $decision->reference);
        $message = $this->handler->messages[0];
        self::assertTrue($message->forwarded, 'An attached e-mail marks the message as forwarded.');
        [$pdf, $exe, $png, $item, $reference] = $message->attachments;
        self::assertSame(['offer.pdf', 'application/pdf', true, 'offer.pdf'], [$pdf->filename, $pdf->contentType, $pdf->isAccepted(), $pdf->safeFilename]);
        self::assertSame([InboundAttachment::REJECTED_TYPE, 'application/pdf'], [$exe->rejection, $exe->declaredContentType]);
        self::assertNotSame('application/pdf', $exe->contentType);
        self::assertSame(['image/png', 'plan@client', true], [$png->contentType, $png->contentId, $png->inline]);
        self::assertSame(InboundAttachment::REJECTED_UNSUPPORTED, $item->rejection);
        self::assertSame(InboundAttachment::REJECTED_UNSUPPORTED, $reference->rejection);
        self::assertSame(['offer.pdf' => GraphInboundFixtures::PDF, 'plan.png' => GraphInboundFixtures::PNG], $this->handler->bytes[0]);

        // Streams are released when the message is done.
        try {
            $pdf->stream();
            self::fail('Released after processing.');
        } catch (LogicException) {
        }

        // The same message again (webhook + sweep): skipped.
        self::assertNull($processor->process('acme', 'm1'));
        self::assertCount(1, $this->handler->messages);

        // No subject, address or body in the logs.
        $logs = print_r($this->logger->records, true);
        foreach (['Offer', 'client@example.net', 'projects', 'Hello', 'offer.pdf', 'tok-'] as $needle) {
            self::assertStringNotContainsString($needle, $logs);
        }
        self::assertTrue($this->logger->has('already processed'));

        $read = $this->mock->matching('/messages/m1?$select=', 'GET')[0];
        self::assertStringContainsString('outlook.body-content-type="html"', $read['headers']['prefer']);
    }

    public function testLimits(): void
    {
        $this->deliver('m2', [
            $this->file('a1', 'a.pdf', GraphInboundFixtures::PDF),
            $this->file('a2', 'b.pdf', GraphInboundFixtures::PDF, size: 10_000),
            $this->file('a3', 'c.pdf', GraphInboundFixtures::PDF),
            $this->file('a4', 'd.pdf', GraphInboundFixtures::PDF),
            $this->file('a5', 'e.pdf', str_repeat('x', 300), size: 10),
        ]);
        $this->processor(new InboundLimits(maxAttachments: 3, maxAttachmentBytes: 1000, maxTotalAttachmentBytes: 100))->process('acme', 'm2');
        $rejections = [];
        foreach ($this->handler->messages[0]->attachments as $attachment) {
            $rejections[] = $attachment->rejection;
        }
        self::assertSame([null, InboundAttachment::REJECTED_SIZE, InboundAttachment::REJECTED_TOTAL_SIZE, InboundAttachment::REJECTED_COUNT, InboundAttachment::REJECTED_COUNT], $rejections);

        // The declared size lies: the download is capped.
        $this->handler->messages = [];
        $this->deliver('m3', [$this->file('a1', 'big.pdf', GraphInboundFixtures::PDF . str_repeat('x', 5000), size: 10)]);
        $this->processor(new InboundLimits(maxAttachmentBytes: 1000))->process('acme', 'm3');
        self::assertSame(InboundAttachment::REJECTED_SIZE, $this->handler->messages[0]->attachments[0]->rejection);

        // Inline parts: Content-ID from the metadata, bytes from $value; dangerous extensions are never downloaded;
        // a name whose extension disagrees with the detected type gets a safe name.
        $this->handler->messages = [];
        $this->deliver('m4', [
            self::file('a1', 'logo.png', GraphInboundFixtures::PNG, 'image/png', null, true, '<logo@client>'),
            self::file('a2', 'z.png', GraphInboundFixtures::PNG, 'image/png', null, true, 'bad cid'),
            self::file('a3', 'report.pdf.html', GraphInboundFixtures::PDF),
            self::file('a4', 'chart.svg', GraphInboundFixtures::PNG, 'image/png'),
            self::file('a5', 'photo.pdf', GraphInboundFixtures::PNG, 'application/pdf'),
            self::file('a6', 'noext', GraphInboundFixtures::PDF),
        ]);
        $this->processor()->process('acme', 'm4');
        [$logo, $badCid, $html, $svg, $photo, $noext] = $this->handler->messages[0]->attachments;
        self::assertSame(['logo@client', true, 'logo.png'], [$logo->contentId, $logo->isAccepted(), $logo->safeFilename]);
        self::assertTrue($badCid->isAccepted());
        self::assertNull($badCid->contentId);
        self::assertSame(InboundAttachment::REJECTED_EXTENSION, $html->rejection);
        self::assertSame(InboundAttachment::REJECTED_EXTENSION, $svg->rejection);
        self::assertCount(0, $this->mock->matching('/attachments/a3/$value'));
        self::assertSame(['image/png', 'photo.png'], [$photo->contentType, $photo->safeFilename]);
        self::assertSame('noext.pdf', $noext->safeFilename);
        self::assertCount(1, $this->mock->matching('/attachments/a1?$select=id,isInline,microsoft.graph.fileAttachment/contentId'));

        // Over the message cap: handed over without body or headers, flagged oversized (no endless retry).
        $this->handler->messages = [];
        $this->deliver('m5', [self::file('a1', 'a.pdf', GraphInboundFixtures::PDF)], ['body' => ['contentType' => 'text', 'content' => str_repeat('a', 100_000)]]);
        $decision = $this->processor(new InboundLimits(maxMessageBytes: 65_536))->process('acme', 'm5');
        self::assertSame(InboundAction::Route, $decision?->action);
        $oversized = $this->handler->messages[0];
        self::assertTrue($oversized->oversized);
        self::assertSame('', $oversized->text);
        self::assertSame('Re: Offer for task 42', $oversized->subject);
        self::assertNull($oversized->inReplyTo);
        self::assertTrue($this->logger->has('over the size limit'));
        self::assertSame([], $oversized->attachments, 'Attachments are not read for an oversized message.');
        self::assertCount(0, $this->mock->matching('/messages/m5/attachments'));

        // Even the envelope is over its cap (huge recipient lists): read without the recipients.
        $this->handler->messages = [];
        $this->deliver('m6', [], ['body' => ['contentType' => 'text', 'content' => str_repeat('a', 100_000)]]);
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => match (true) {
            !str_contains($url, '/messages/m6?') || str_contains(rawurldecode($url), 'body') => null,
            str_contains(rawurldecode($url), 'toRecipients')                                 => GraphApiMock::json(['id' => 'm6', 'toRecipients' => str_repeat('x', 300_000)]),
            default                                                                          => GraphApiMock::json(['id' => 'm6', 'internetMessageId' => '<m6@x>', 'subject' => 'Huge']),
        };
        $this->processor(new InboundLimits(maxMessageBytes: 65_536))->process('acme', 'm6');
        self::assertTrue($this->handler->messages[0]->oversized);
        self::assertSame([], $this->handler->messages[0]->to);
        self::assertCount(1, $this->mock->matching('/messages/m6?$select=' . GraphInboundProcessor::SELECT_MINIMAL));
        // Another error on the envelope read propagates.
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/messages/m7?')
            ? (str_contains(rawurldecode($url), 'body') ? GraphApiMock::json(['body' => str_repeat('b', 100_000)]) : GraphApiMock::json(['error' => ['code' => 'ErrorInternalServerError']], 500))
            : null;
        try {
            $this->processor(new InboundLimits(maxMessageBytes: 65_536))->process('acme', 'm7');
            self::fail('A 500 on the envelope must propagate.');
        } catch (GraphException $e) {
            self::assertSame(500, $e->status);
        }
        $this->mock->override = null;
    }

    public function testGoneInvalidAndFailingMessages(): void
    {
        $processor = $this->processor();
        self::assertNull($processor->process('acme', 'missing'));
        self::assertTrue($this->logger->has('gone before it was read'));
        self::assertNull($processor->process('acme', 'bad id!'));
        self::assertTrue($this->logger->has('message id refused'));

        // A host failure releases the claim: the next delivery processes the message.
        $this->deliver('m6');
        $this->handler->fail = true;
        try {
            $processor->process('acme', 'm6');
            self::fail('The host failure must propagate.');
        } catch (RuntimeException $e) {
            self::assertSame('Host storage unavailable.', $e->getMessage());
        }
        $this->handler->fail = false;
        self::assertSame(InboundAction::Route, $processor->process('acme', 'm6')?->action);

        // Without an internetMessageId the Graph id is the key; without a tag the host quarantines.
        $this->deliver('m7', [], ['internetMessageId' => null, 'toRecipients' => []]);
        self::assertSame(InboundAction::Quarantine, $processor->process('acme', 'm7')?->action);
        self::assertNull($processor->process('acme', 'm7'));

        // Graph errors other than 404 propagate (Messenger retries).
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/messages/m8') ? GraphApiMock::json(['error' => ['code' => 'ErrorInternalServerError']], 500) : null;
        try {
            $processor->process('acme', 'm8');
            self::fail('A 500 must propagate.');
        } catch (GraphException $e) {
            self::assertSame(500, $e->status);
        }

        // An attachment download failing for another reason propagates and releases the claim.
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/attachments/a1/$value') ? GraphApiMock::json(['error' => ['code' => 'ErrorInternalServerError']], 503) : null;
        $this->deliver('m9', [$this->file('a1', 'a.pdf', GraphInboundFixtures::PDF)]);
        try {
            $processor->process('acme', 'm9');
            self::fail('A 503 must propagate.');
        } catch (GraphException $e) {
            self::assertSame(GraphException::REASON_THROTTLED, $e->reason);
        }
        $this->mock->override = null;
        self::assertSame(InboundAction::Route, $processor->process('acme', 'm9')?->action);
    }

    public function testAFailedDecisionWriteKeepsTheClaimAndAFailedReleaseIsLogged(): void
    {
        $inject     = new ArrayObject();
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], (new Configuration())->setMiddlewares([new StatementHookMiddleware(static function (string $sql) use ($inject): void {
            $prefix  = $inject['sql'] ?? null;
            $failure = $inject['failure'] ?? null;
            if (is_string($prefix) && $failure instanceof Throwable && str_starts_with($sql, $prefix)) {
                throw $failure;
            }
        })]));
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnection')->willReturn($connection);
        $store = new GraphInboundStore($registry);
        $store->execute($store->missingTablesSql());
        $processor = $this->processor(null, $store);

        // The host handled the message, then storing its decision fails: the claim stays (no second hand-over).
        $this->deliver('m1');
        $inject->exchangeArray(['sql' => 'UPDATE mail_kit_graph_inbound SET status', 'failure' => StorageFailures::deadlock()]);
        try {
            $processor->process('acme', 'm1');
            self::fail('The failure must propagate (Messenger retries).');
        } catch (Throwable $failure) {
            self::assertTrue(StorageConflicts::isTransient($failure));
        }
        $inject->exchangeArray([]);
        self::assertCount(1, $this->handler->messages);
        self::assertNull($processor->process('acme', 'm1'), 'The retry sees the claim and skips the message.');
        self::assertCount(1, $this->handler->messages);

        // The host fails and the release fails too: the host failure propagates, the release failure is logged.
        $this->deliver('m2');
        $this->handler->fail = true;
        $inject->exchangeArray(['sql' => 'DELETE FROM mail_kit_graph_inbound', 'failure' => new RuntimeException('release failed')]);
        try {
            $processor->process('acme', 'm2');
            self::fail('The host failure must propagate.');
        } catch (RuntimeException $failure) {
            self::assertSame('Host storage unavailable.', $failure->getMessage());
        }
        self::assertTrue($this->logger->has('claim not released'));
    }
}
