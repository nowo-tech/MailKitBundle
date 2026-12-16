<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap;

use Nowo\MailKitBundle\Mailbox\Imap\Client\GuardedImapProtocol;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;
use Webklex\PHPIMAP\Exceptions\RuntimeException;

use function base64_encode;
use function fclose;
use function fwrite;
use function hrtime;
use function is_array;
use function str_repeat;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_socket_pair;
use function stream_socket_shutdown;

use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SHUT_WR;
use const STREAM_SOCK_STREAM;

/**
 * 2.12.0 audit ZLD: the protocol safeguards on a local socket pair (no network): chunked reads under an operation
 * deadline, XOAUTH2 without the error log (refusal vs. transient), STARTTLS that refuses injected bytes, TLS 1.2 + 1.3.
 */
final class GuardedImapProtocolTest extends TestCase
{
    /** @var resource|null */
    private $server;

    private GuardedImapProtocol $protocol;

    protected function setUp(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertTrue(is_array($pair));
        [$client, $this->server] = $pair;
        $this->protocol          = new GuardedImapProtocol(Config::make(), true, 'starttls');
        $this->protocol->stream  = $client;
    }

    protected function tearDown(): void
    {
        // No LOGOUT round trip from the destructor.
        $this->protocol->stream = false;
        if ($this->server !== null) {
            fclose($this->server);
        }
    }

    public function testLinesAreReadInChunksUnderTheDeadline(): void
    {
        $long = str_repeat('x', 70_000);
        $this->send("* OK ready\r\n" . $long . "\r\nlast");
        $response = new Response(0);
        self::assertSame("* OK ready\r\n", $this->protocol->nextLine($response));
        self::assertSame($long . "\r\n", $this->protocol->nextLine($response));
        self::assertNotNull($this->server);
        fclose($this->server);
        $this->server = null;
        self::assertSame("last\n", $this->protocol->nextLine($response), 'a line cut by the end of the stream');
        try {
            $this->protocol->nextLine($response);
            self::fail('Nothing left.');
        } catch (RuntimeException $failure) {
            self::assertSame('empty response', $failure->getMessage());
        }
        self::assertSame(GuardedImapProtocol::CRYPTO_METHOD, $this->protocol->getCryptoMethod());
    }

    public function testThePastDeadlineStopsTheRead(): void
    {
        $this->send("* OK ready\r\n");
        $this->protocol->setDeadline((int) hrtime(true) - 1);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('operation deadline exceeded');
        $this->protocol->nextLine(new Response(0));
    }

    public function testAWaitEndsAtTheDeadline(): void
    {
        // Nothing arrives: the wait is cut by the operation deadline, not by the (longer) per-read timeout.
        $this->protocol->setDeadline((int) hrtime(true) + 200_000_000);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('operation deadline exceeded');
        $this->protocol->nextLine(new Response(0));
    }

    public function testASilentReadTimesOut(): void
    {
        $this->protocol->setReadLimits(1, 1000, 10_000);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('read timed out');
        $this->protocol->nextLine(new Response(0));
    }

    public function testALiteralOverTheLimitIsRefusedUnread(): void
    {
        // Audit ZLD-v-L-1: the announcement is refused before its bytes are read.
        $this->protocol->setReadLimits(30, 100, 1_000_000);
        $this->send("* 1 FETCH (UID 1 BODY[]<0> {100}\r\n* 2 FETCH (UID 2 BODY[]<0> {101}\r\n");
        $response = new Response(0);
        self::assertSame("* 1 FETCH (UID 1 BODY[]<0> {100}\r\n", $this->protocol->nextLine($response));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('literal over the limit');
        $this->protocol->nextLine($response);
    }

    public function testEveryLiteralFormTheLibraryReadsIsChecked(): void
    {
        // Audit ZLD-v2-L-2: the library reads a literal from any token "{...}" whose text is numeric, wherever it is.
        $forms = [
            'mid-line'       => "* 1 FETCH (BODY[] {101} UID 1)\r\n",
            'exponent'       => "* 1 FETCH (UID 1 BODY[]<0> {5e6}\r\n",
            'trailing space' => "* 1 FETCH (UID 1 BODY[]<0> {101} \r\n",
            'literal plus'   => "* 1 FETCH (UID 1 BODY[]<0> {101+}\r\n",
            'no brace'       => "* 1 FETCH (UID 1 BODY[]<0> ({1011\r\n",
        ];
        foreach ($forms as $name => $line) {
            $this->protocol->setReadLimits(30, 100, 1_000_000);
            $this->send($line);
            try {
                $this->protocol->nextLine(new Response(0));
                self::fail($name);
            } catch (RuntimeException $refused) {
                self::assertSame('literal over the limit', $refused->getMessage(), $name);
            }
        }
        // Within the limit, and text that only looks like a marker.
        $this->send("* 1 FETCH (UID 1 BODY[]<0> {100}\r\n* OK {abc} {} x{999}\r\n");
        self::assertStringEndsWith("{100}\r\n", $this->protocol->nextLine(new Response(0)));
        self::assertSame("* OK {abc} {} x{999}\r\n", $this->protocol->nextLine(new Response(0)));
    }

    public function testALineWithoutAnEndIsCut(): void
    {
        $this->protocol->setReadLimits(30, 10, 1_000_000);
        $this->send(str_repeat('x', 70_000));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('line over the limit');
        $this->protocol->nextLine(new Response(0));
    }

    public function testTheOperationByteBudget(): void
    {
        $this->protocol->setReadLimits(30, 1000, 30);
        $this->send("* OK one\r\n* OK two\r\n* OK three and more\r\n");
        $response = new Response(0);
        // The first read takes everything the server sent (all of it counts against the budget).
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('operation byte budget exceeded');
        $this->protocol->nextLine($response);
    }

    public function testNotConnected(): void
    {
        $this->protocol->stream = false;
        $this->expectException(RuntimeException::class);
        $this->protocol->nextLine(new Response(0));
    }

    public function testXOAuth2RefusalAndSuccess(): void
    {
        $this->send("+ eyJzdGF0dXMiOiI0MDEifQ==\r\n* BYE soon\r\nTAG1 NO [AUTHENTICATIONFAILED] Invalid token\r\n");

        try {
            $this->protocol->authenticate('inbox@example.com', 'fake-token');
            self::fail('A NO answer is a refusal.');
        } catch (ImapServerErrorException $refusal) {
            self::assertSame('NO [AUTHENTICATIONFAILED] Invalid token', $refusal->getMessage());
        }
        self::assertSame('TAG1 AUTHENTICATE XOAUTH2 ' . base64_encode("user=inbox@example.com\1auth=Bearer fake-token\1\1") . "\r\n\r\n", $this->received(), 'the challenge is answered with an empty line');

        $this->send("TAG2 OK Success\r\n");
        self::assertSame([true], $this->protocol->authenticate('inbox@example.com', 'fake-token')->data());
    }

    public function testTheTokenIsASensitiveParameter(): void
    {
        $token = (new ReflectionMethod(GuardedImapProtocol::class, 'authenticate'))->getParameters()[1];
        self::assertSame('token', $token->getName());
        self::assertCount(1, $token->getAttributes(SensitiveParameter::class));
    }

    public function testXOAuth2WithoutAnEnd(): void
    {
        $this->send(str_repeat("* NOISE\r\n", 20));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('authentication did not finish');
        $this->protocol->authenticate('inbox@example.com', 'fake-token');
    }

    public function testStartTlsRefusesInjectedBytes(): void
    {
        $this->send("TAG1 OK Begin TLS\r\n* OK injected before the handshake\r\n");
        $this->expectException(ConnectionFailedException::class);
        $this->expectExceptionMessage('unexpected data before the TLS handshake');
        $this->startTls();
    }

    public function testStartTlsFailsWithoutAHandshake(): void
    {
        $this->send("TAG1 OK Begin TLS\r\n");
        // The server stops sending: the handshake reads the end of the stream.
        self::assertNotNull($this->server);
        stream_socket_shutdown($this->server, STREAM_SHUT_WR);
        $this->expectException(ConnectionFailedException::class);
        $this->expectExceptionMessage('failed to enable TLS');
        $this->startTls();
    }

    public function testStartTlsRefusedByTheServer(): void
    {
        $this->send("TAG1 NO STARTTLS not available\r\n");
        $this->expectException(ImapServerErrorException::class);
        $this->startTls();
    }

    private function startTls(): void
    {
        (new ReflectionMethod(GuardedImapProtocol::class, 'enableStartTls'))->invoke($this->protocol);
    }

    private function send(string $bytes): void
    {
        self::assertNotNull($this->server);
        fwrite($this->server, $bytes);
    }

    private function received(): string
    {
        self::assertNotNull($this->server);
        stream_set_blocking($this->server, false);
        $bytes = (string) stream_get_contents($this->server);
        stream_set_blocking($this->server, true);

        return $bytes;
    }
}
