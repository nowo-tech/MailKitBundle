<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph\Inbound\InternalSender;

use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Nowo\MailKitBundle\Graph\Inbound\Domain\CachedAcceptedDomainsProvider;
use Nowo\MailKitBundle\Graph\Inbound\Domain\GraphAcceptedDomainsProvider;
use Nowo\MailKitBundle\Graph\Inbound\GraphInboundProcessor;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundHtmlSanitizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundLimits;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderEvaluator;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderOptions;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderReason;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\GraphInboundFixtures;
use Nowo\MailKitBundle\Tests\Support\HostGraphMailboxProvider;
use Nowo\MailKitBundle\Tests\Support\InboundStoreTrait;
use Nowo\MailKitBundle\Tests\Support\RecordingInboundHandler;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

use function array_column;
use function str_repeat;

/**
 * 2.15.0 spec 010: the processor attaches the internal-sender verdict computed from the resource it fetched itself;
 * off by default (no evaluator, no /domains call, the same Graph requests as 2.14); oversized messages and external
 * mail never call /domains.
 */
final class GraphInboundProcessorInternalSenderTest extends TestCase
{
    use InboundStoreTrait;

    private GraphApiMock $mock;

    private RecordingInboundHandler $handler;

    protected function setUp(): void
    {
        $this->mock                                        = new GraphApiMock();
        $this->handler                                     = new RecordingInboundHandler();
        $this->mock->tenantDomains[GraphApiMock::TENANT_A] = [['id' => 'example.com', 'isVerified' => true, 'supportedServices' => ['Email']]];
    }

    private function processor(bool $internalSender, ?InboundLimits $limits = null): GraphInboundProcessor
    {
        $client = $this->mock->client();
        $api    = new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter()));
        $clock  = new MockClock();

        return new GraphInboundProcessor(
            new HostGraphMailboxProvider(),
            $api,
            $this->inboundStore(),
            $this->handler,
            new GraphMessageNormalizer(new InboundHtmlSanitizer()),
            $limits ?? new InboundLimits(),
            900,
            new RecordingLogger(),
            $internalSender ? new InternalSenderEvaluator(new CachedAcceptedDomainsProvider(new GraphAcceptedDomainsProvider($api, $clock), new ArrayAdapter(), $clock), new InternalSenderOptions(true)) : null,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function deliver(string $id, array $overrides = []): void
    {
        $this->mock->inbox['projects@example.com'][$id] = GraphInboundFixtures::message($id, ['hasAttachments' => false, '_attachments' => []] + $overrides);
    }

    private function internal(string $id): void
    {
        $this->deliver($id, [
            'internetMessageId'      => '<' . $id . '@example.com>',
            'from'                   => ['emailAddress' => ['address' => 'alice@example.com']],
            'sender'                 => ['emailAddress' => ['address' => 'alice@example.com']],
            'internetMessageHeaders' => InternalSenderEvaluatorTest::stamps(),
        ]);
    }

    public function testOffByDefaultTheGraphCallsAreThoseOf214(): void
    {
        $this->internal('m1');
        // Without an inline image: such a body costs an attachment list.
        $this->mock->inbox['projects@example.com']['m1']['body'] = ['contentType' => 'html', 'content' => '<p>Hello</p>'];
        $this->processor(false)->process('acme', 'm1');
        $message = $this->handler->messages[0];
        self::assertSame(InternalSenderReason::Disabled, $message->internalSender->reason);
        self::assertFalse($message->internalSender->isInternal());
        self::assertCount(0, $this->mock->matching('/v1.0/domains'));
        self::assertSame(['POST', 'GET'], array_column($this->mock->requests, 'method'), 'token + message read only');
    }

    public function testAnIntraTenantReplyIsInternal(): void
    {
        $this->internal('m1');
        $this->internal('m2');
        $processor = $this->processor(true);
        $processor->process('acme', 'm1');
        $processor->process('acme', 'm2');
        self::assertTrue($this->handler->messages[0]->internalSender->isInternal());
        self::assertTrue($this->handler->messages[1]->internalSender->isInternal());
        self::assertSame([null, null, null], [$this->handler->messages[0]->authentication->dmarc, $this->handler->messages[0]->authentication->spf, $this->handler->messages[0]->authentication->dkim], 'never a DMARC result');
        self::assertCount(1, $this->mock->matching('/v1.0/domains'), 'one /domains read for both (cached per tenant)');
    }

    public function testExternalAndOversizedMailNeverCallDomains(): void
    {
        // The default fixture: AuthAs Anonymous with a dmarc=pass from outside.
        $this->deliver('m1');
        $processor = $this->processor(true);
        $processor->process('acme', 'm1');
        self::assertSame(InternalSenderReason::StampNotInternal, $this->handler->messages[0]->internalSender->reason);
        self::assertSame('pass', $this->handler->messages[0]->authentication->dmarc);

        $this->internal('m2');
        $this->mock->inbox['projects@example.com']['m2']['body'] = ['contentType' => 'text', 'content' => str_repeat('a', 100_000)];
        $this->processor(true, new InboundLimits(maxMessageBytes: 65_536))->process('acme', 'm2');
        self::assertTrue($this->handler->messages[1]->oversized);
        self::assertSame(InternalSenderReason::Oversized, $this->handler->messages[1]->internalSender->reason);
        self::assertCount(0, $this->mock->matching('/v1.0/domains'));
    }

    public function testDomainsUnavailableHandsTheMessageOver(): void
    {
        $this->mock->tenantDomains = [];
        $this->internal('m1');
        $decision = $this->processor(true)->process('acme', 'm1');
        self::assertNotNull($decision, 'handed over, not retried');
        self::assertSame(InternalSenderReason::DomainsUnavailable, $this->handler->messages[0]->internalSender->reason);
    }
}
