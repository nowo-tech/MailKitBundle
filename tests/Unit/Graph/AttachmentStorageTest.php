<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph;

use Closure;
use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Nowo\MailKitBundle\Graph\Inbound\GraphInboundProcessor;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundAction;
use Nowo\MailKitBundle\Graph\Inbound\InboundDecision;
use Nowo\MailKitBundle\Graph\Inbound\InboundHtmlSanitizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundLimits;
use Nowo\MailKitBundle\Graph\Send\GraphMailSender;
use Nowo\MailKitBundle\Graph\Transport\GraphTransport;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxGatewayInterface;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSession;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Graph\GraphMailboxGateway;
use Nowo\MailKitBundle\Mailbox\Html\MailHtmlSanitizer;
use Nowo\MailKitBundle\Mailbox\Html\RemoteImages;
use Nowo\MailKitBundle\Mailbox\Imap\ImapHostGuard;
use Nowo\MailKitBundle\Mailbox\Imap\ImapMailboxGateway;
use Nowo\MailKitBundle\Mailbox\Value\FetchedAttachment;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\ProviderAttachmentId;
use Nowo\MailKitBundle\Mailbox\Value\ProviderMessageId;
use Nowo\MailKitBundle\Tests\Support\FullTemporaryDisk;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\GraphInboundFixtures;
use Nowo\MailKitBundle\Tests\Support\HostGraphMailboxProvider;
use Nowo\MailKitBundle\Tests\Support\Imap\InMemoryImapServer;
use Nowo\MailKitBundle\Tests\Support\ImapMessages;
use Nowo\MailKitBundle\Tests\Support\InboundStoreTrait;
use Nowo\MailKitBundle\Tests\Support\MailboxGraphFake;
use Nowo\MailKitBundle\Tests\Support\MemoryImapAccounts;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use Nowo\MailKitBundle\Tests\Support\RecordingInboundHandler;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookupInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;
use Symfony\Component\Mime\Email;

use function fclose;
use function fopen;
use function print_r;
use function rewind;
use function str_contains;
use function stream_get_contents;
use function strlen;

use const DNS_A;

/**
 * 2.19.0: an attachment, read or to send, whose temporary file does not take every byte (a full disk) is a failure the
 * host can retry, never a shorter file, and the partial file is closed at once (PHP removes it then). The delegated
 * senders are in `GmailMailboxSenderTest` and `MailboxSenderTest`.
 */
final class AttachmentStorageTest extends TestCase
{
    use InboundStoreTrait;

    private RecordingLogger $log;

    protected function setUp(): void
    {
        $this->log = new RecordingLogger();
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function tooLittleRoom(): iterable
    {
        yield 'none' => [0];
        yield 'part of the first piece' => [3];
        yield 'the first piece only' => [7];
        yield 'one byte short' => [13];
    }

    #[DataProvider('tooLittleRoom')]
    public function testAShortWriteIsARetryableFailure(int $room): void
    {
        $failure = FullTemporaryDisk::during($room, fn (): ?GraphException => $this->downloadFailure());

        self::assertInstanceOf(GraphException::class, $failure);
        self::assertSame([GraphException::REASON_TRANSPORT, 200, true], [$failure->reason, $failure->status, $failure->isRetryable()]);
        self::assertStringContainsString('temporary file', $failure->getMessage());
        self::assertSame('storage', $this->log->records[0]['context']['error'] ?? null);
        self::assertStringNotContainsString('chunk-', $failure->getMessage() . print_r($this->log->records, true));
    }

    public function testEnoughRoomGivesTheWholeFile(): void
    {
        self::assertNull(FullTemporaryDisk::during(14, fn (): ?GraphException => $this->downloadFailure()));
        self::assertSame([], $this->log->records);
    }

    public function testARefusedWriteIsARetryableFailure(): void
    {
        // A read-only sink: fwrite() answers false.
        $sink = fopen(__FILE__, 'r');
        self::assertIsResource($sink);

        try {
            $this->download($sink);
            self::fail('Nothing was written.');
        } catch (GraphException $failure) {
            self::assertTrue($failure->isRetryable());
        } finally {
            fclose($sink);
        }
    }

    public function testAGraphMailboxAttachmentIsNeverCut(): void
    {
        $graph                    = new MailboxGraphFake();
        $graph->attachments['m1'] = [['@odata.type' => '#microsoft.graph.fileAttachment', 'id' => 'a1', 'name' => 'plan.pdf', 'size' => strlen(GraphInboundFixtures::PDF), '_bytes' => GraphInboundFixtures::PDF]];
        $gateway                  = new GraphMailboxGateway(
            new GraphApiClient($graph->client(), null),
            new GraphMessageNormalizer(new MailHtmlSanitizer(RemoteImages::Blocked)),
            65_536,
        );
        $this->assertNeverCut($gateway, MailboxProvider::Graph, new ProviderMessageId('m1'), new ProviderAttachmentId('a1'), GraphInboundFixtures::PDF);
    }

    public function testAnImapAttachmentIsNeverCut(): void
    {
        $server = new InMemoryImapServer('inbox@example.com', 'secret');
        $dns    = $this->createStub(HostnameDnsLookupInterface::class);
        $dns->method('dnsGetRecord')->willReturnCallback(static fn (string $host, int $type): array => $host === 'imap.example.com' && $type === DNS_A ? [['ip' => '93.184.215.14']] : []);
        $dns->method('hostByNameL')->willReturn(false);
        $gateway = new ImapMailboxGateway(
            $server,
            (new MemoryImapAccounts())->add('mbx-ana', MemoryImapAccounts::account()),
            new ImapHostGuard([], false, $dns),
            new GraphMessageNormalizer(new MailHtmlSanitizer(RemoteImages::Blocked)),
            logger: $this->log,
        );
        $id = ImapMailboxGateway::messageId(1, $server->deliver('INBOX', ImapMessages::rich()));
        $this->assertNeverCut($gateway, MailboxProvider::Imap, $id, new ProviderAttachmentId($id->value . '-1'), "%PDF-1.4\n% fake\n");
        self::assertTrue($this->log->has('IMAP attachment not written to its temporary file.'));
        self::assertStringNotContainsString('report', print_r($this->log->records, true));
    }

    public function testAnInboundMessageIsKeptForTheRetryInsteadOfACutFile(): void
    {
        $mock    = new GraphApiMock();
        $handler = new RecordingInboundHandler();
        $client  = $mock->client();

        $mock->inbox['projects@example.com']['m1'] = GraphInboundFixtures::message('m1', ['hasAttachments' => true, '_attachments' => [
            ['@odata.type' => '#microsoft.graph.fileAttachment', 'id' => 'a1', 'name' => 'plan.pdf', 'contentType' => 'application/pdf', 'size' => strlen(GraphInboundFixtures::PDF), 'isInline' => false, '_bytes' => GraphInboundFixtures::PDF],
        ]]);
        $processor = new GraphInboundProcessor(
            new HostGraphMailboxProvider(),
            new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter())),
            $this->inboundStore(),
            $handler,
            new GraphMessageNormalizer(new InboundHtmlSanitizer()),
            new InboundLimits(),
            900,
            $this->log,
        );
        $failure = FullTemporaryDisk::during(20, static function () use ($processor): ?GraphException {
            try {
                $processor->process('acme', 'm1');
            } catch (GraphException $failure) {
                return $failure;
            }

            return null;
        });
        self::assertInstanceOf(GraphException::class, $failure);
        self::assertTrue($failure->isRetryable());
        self::assertSame([1, 0], [FullTemporaryDisk::$opened, FullTemporaryDisk::$open], 'the partial file is closed');
        self::assertCount(0, $handler->messages);

        $decision = $processor->process('acme', 'm1');
        self::assertInstanceOf(InboundDecision::class, $decision);
        self::assertSame(InboundAction::Route, $decision->action);
        self::assertSame(['plan.pdf' => GraphInboundFixtures::PDF], $handler->bytes[0]);
    }

    public function testTheGraphTransportSendsNothingWithACutAttachment(): void
    {
        $mock      = new GraphApiMock();
        $client    = $mock->client();
        $transport = new GraphTransport(new GraphMailSender(new HostGraphMailboxProvider(), new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter()))));
        $email     = (new Email())->from('projects@example.com')->to('client@example.net')->subject('Plan')->text('Hi')->attach(GraphInboundFixtures::PDF, 'plan.pdf', 'application/pdf');

        $failure = FullTemporaryDisk::during(20, static function () use ($transport, $email): ?TransportException {
            try {
                $transport->send($email);
            } catch (TransportException $failure) {
                return $failure;
            }

            return null;
        });
        self::assertInstanceOf(TransportException::class, $failure);
        self::assertNotInstanceOf(UnrecoverableExceptionInterface::class, $failure, 'Messenger retries it');
        $cause = $failure->getPrevious();
        self::assertInstanceOf(GraphException::class, $cause);
        self::assertSame([true, null], [$cause->isRetryable(), $cause->status]);
        self::assertSame([1, 0], [FullTemporaryDisk::$opened, FullTemporaryDisk::$open], 'the partial file is closed');
        self::assertCount(0, $mock->matching('graph.microsoft.com'));

        self::assertNotNull($transport->send($email));
        self::assertCount(1, $mock->matching('/attachments'));
    }

    /**
     * Too little room: a retryable failure that does not mark the attachment unavailable, and no file left open. With
     * room again, the same call gives the whole file.
     */
    private function assertNeverCut(MailboxGatewayInterface $gateway, MailboxProvider $provider, ProviderMessageId $message, ProviderAttachmentId $attachment, string $bytes): void
    {
        $ports = new MemoryMailboxPorts();
        $open  = static fn (): FetchedAttachment => $gateway->open(new MailboxSession(new MailboxId('mbx-ana'), $provider, 'ana@example.com', null, $ports, $ports), $message, $attachment, 1000);

        foreach ([0, 5, strlen($bytes) - 1] as $room) {
            $failure = FullTemporaryDisk::during($room, self::failureOf($open));
            self::assertInstanceOf(MailboxProviderFailure::class, $failure, (string) $room);
            self::assertSame([MailboxProviderFailure::TRANSIENT, 'get_attachment', true], [$failure->reason, $failure->operation, $failure->isRetryable()]);
            self::assertNull($failure->attachmentUnavailable());
            self::assertSame([1, 0], [FullTemporaryDisk::$opened, FullTemporaryDisk::$open], 'the partial file is closed');
        }
        $file = FullTemporaryDisk::during(strlen($bytes), $open);
        self::assertSame([strlen($bytes), $bytes], [$file->size, stream_get_contents($file->stream)]);
        $file->close();
        self::assertSame(0, FullTemporaryDisk::$open);
    }

    /**
     * @param Closure(): FetchedAttachment $open
     *
     * @return Closure(): ?MailboxProviderFailure
     */
    private static function failureOf(Closure $open): Closure
    {
        return static function () use ($open): ?MailboxProviderFailure {
            try {
                $open()->close();
            } catch (MailboxProviderFailure $failure) {
                return $failure;
            }

            return null;
        };
    }

    /**
     * The failure of a 14-byte download in two pieces into the temporary file, or null when it holds all of them.
     */
    private function downloadFailure(): ?GraphException
    {
        $sink = fopen(FullTemporaryDisk::FILES . '262144', 'w+');
        self::assertIsResource($sink);

        try {
            self::assertSame(14, $this->download($sink));
            rewind($sink);
            self::assertSame('chunk-1chunk-2', stream_get_contents($sink));
        } catch (GraphException $failure) {
            return $failure;
        } finally {
            fclose($sink);
        }

        return null;
    }

    /**
     * @param resource $sink
     */
    private function download(mixed $sink): int
    {
        $mock           = new GraphApiMock();
        $mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/$value') ? new MockResponse(['chunk-1', 'chunk-2']) : null;
        $client         = $mock->client();

        return (new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter()), logger: $this->log))
            ->download(GraphApiMock::mailboxA(), '/users/x/messages/m/attachments/a/$value', $sink, 100, 'read attachment');
    }
}
