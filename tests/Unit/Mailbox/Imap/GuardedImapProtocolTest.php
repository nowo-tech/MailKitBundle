<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap;

use Nowo\MailKitBundle\Mailbox\Imap\Client\GuardedImapProtocol;
use Nowo\MailKitBundle\Tests\Support\Imap\ScriptedImapProtocol;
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
use function fopen;
use function fwrite;
use function hrtime;
use function is_array;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function rewind;
use function str_repeat;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_socket_pair;
use function stream_socket_shutdown;
use function strlen;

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
        $long = str_repeat('x', 10_000);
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
        // Audit ZLD-v-L-1: the announcement is refused before its bytes are read. Audit ZLD-v4-M-2: the library's own
        // commands never need more than GuardedImapProtocol::LIBRARY_LINE.
        $this->send("* 1 FETCH (UID 1 BODY[]<0> {65536}\r\n* 2 FETCH (UID 2 BODY[]<0> {65537}\r\n");
        $response = new Response(0);
        self::assertSame("* 1 FETCH (UID 1 BODY[]<0> {65536}\r\n", $this->protocol->nextLine($response));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('literal over the limit');
        $this->protocol->nextLine($response);
    }

    public function testEveryLiteralFormTheLibraryReadsIsChecked(): void
    {
        // Audit ZLD-v2-L-2: the library reads a literal from any token "{...}" whose text is numeric, wherever it is.
        $forms = [
            'mid-line'       => "* 1 FETCH (BODY[] {65537} UID 1)\r\n",
            'exponent'       => "* 1 FETCH (UID 1 BODY[]<0> {5e6}\r\n",
            'trailing space' => "* 1 FETCH (UID 1 BODY[]<0> {65537} \r\n",
            'literal plus'   => "* 1 FETCH (UID 1 BODY[]<0> {65537+}\r\n",
            'no brace'       => "* 1 FETCH (UID 1 BODY[]<0> ({655371\r\n",
        ];
        foreach ($forms as $name => $line) {
            $this->send($line);
            try {
                $this->protocol->nextLine(new Response(0));
                self::fail($name);
            } catch (RuntimeException $refused) {
                self::assertSame('literal over the limit', $refused->getMessage(), $name);
            }
        }
        // Within the limit, and text that only looks like a marker.
        $this->send("* 1 FETCH (UID 1 BODY[]<0> {100}\r\n* OK {abc} {} x{999999}\r\n");
        self::assertStringEndsWith("{100}\r\n", $this->protocol->nextLine(new Response(0)));
        self::assertSame("* OK {abc} {} x{999999}\r\n", $this->protocol->nextLine(new Response(0)));
    }

    public function testALibraryLineOverItsLimitIsCut(): void
    {
        // Audit ZLD-v4-M-2: the library splits a line in quadratic time, outside the deadline: never a long one.
        $this->send('* LIST () "/" ' . str_repeat('a ', 33_000) . "\r\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('line over the limit');
        $this->protocol->nextLine(new Response(0));
    }

    public function testARealLongFlagsLineIsRead(): void
    {
        // Audit ZLD-v5-I-1: a 20.9 KB FLAGS line (many keywords) seen on a real server.
        $flags = '* FLAGS (' . str_repeat('$Keyword123 ', 1900) . ")\r\n";
        self::assertGreaterThan(20_900, strlen($flags));
        $this->send($flags);
        self::assertSame($flags, $this->protocol->nextLine(new Response(0)));
    }

    public function testASearchAnswerIsStreamedAndCapped(): void
    {
        // Audit ZLD-v4-M-2: MailKit's reader, the lowest UIDs from the cursor kept, other lines skipped.
        $this->send("* OK still here\r\n* SEARCH 5 3 9 1 7 3 x 12345678901\r\n* SEARCH\r\nTAG1 OK SEARCH done\r\n");
        self::assertSame([1, 3, 5], $this->protocol->uidSearch('UID 1:*', 3));
        self::assertStringStartsWith('TAG1 UID SEARCH UID 1:*', $this->received());
        $this->send("* SEARCH 4294967296 4294967295 2\r\nTAG2 OK\r\n");
        self::assertSame([4_294_967_295], $this->protocol->uidSearch('UID 4:*', 10, 4), 'n:* also returns the highest UID below n; no UID over 2^32 - 1');
        $this->send("* SEARCH\nTAG3 OK\r\n");
        self::assertSame([], $this->protocol->uidSearch('SINCE 01-Dec-2026', 10));
        $this->send("TAG4 NO [CANNOT] search refused\r\n");

        try {
            $this->protocol->uidSearch('ALL', 10);
            self::fail('NO is an error.');
        } catch (ImapServerErrorException $error) {
            self::assertStringStartsWith('NO', $error->getMessage());
        }
    }

    public function testAHugeSearchAnswerIsLinearAndUnderTheDeadline(): void
    {
        // 200 000 UIDs (the library took seconds, quadratically, outside the deadline): read in linear time, 100 000 kept.
        $answer = fopen('php://temp/maxmemory:0', 'w+');
        self::assertIsResource($answer);
        fwrite($answer, '* SEARCH');
        for ($uid = 200_000; $uid >= 1; --$uid) {
            fwrite($answer, ' ' . $uid);
        }
        fwrite($answer, "\r\nTAG1 OK\r\n");
        rewind($answer);
        $protocol = new ScriptedImapProtocol($answer);
        $protocol->setReadLimits(30, 1000, 16_777_216);
        $started = hrtime(true);
        $uids    = $protocol->uidSearch('UID 1:*', 100_000);
        self::assertLessThan(3_000_000_000, hrtime(true) - $started);
        self::assertCount(100_000, $uids);
        self::assertSame([1, 100_000], [$uids[0], $uids[99_999]]);

        rewind($answer);
        $late = new ScriptedImapProtocol($answer);
        $late->setDeadline((int) hrtime(true) - 1);
        try {
            $late->uidSearch('UID 1:*', 100_000);
            self::fail('The deadline stops the read.');
        } catch (RuntimeException $failure) {
            self::assertSame('operation deadline exceeded', $failure->getMessage());
        }
        $protocol->stream = false;
        $late->stream     = false;
        fclose($answer);
    }

    public function testABrokenSearchAnswer(): void
    {
        $this->send('* SEARCH 1 ' . str_repeat('9', 40));
        try {
            $this->protocol->uidSearch('ALL', 10);
            self::fail('A word longer than any UID.');
        } catch (RuntimeException $failure) {
            self::assertSame('search answer malformed', $failure->getMessage());
        }
        $this->send("\r\n* SEARCH 1 2");
        self::assertNotNull($this->server);
        stream_socket_shutdown($this->server, STREAM_SHUT_WR);
        try {
            $this->protocol->uidSearch('ALL', 10);
            self::fail('Cut by the server.');
        } catch (RuntimeException $failure) {
            self::assertSame('connection closed in a search answer', $failure->getMessage());
        }
        $memory = fopen('php://memory', 'r');
        self::assertIsResource($memory);
        $protocol         = new ScriptedImapProtocol($memory);
        $protocol->stream = false;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not connected');
        $protocol->uidSearch('ALL', 10);
    }

    public function testSectionsAreReadByTheLiteralAwareReader(): void
    {
        // Audit ZLD-v3: a body that contains literal markers is data, never checked as protocol.
        $body = "Subject: {1e9} and {99999999}\r\n\r\nline {5000000}\r\n{4}\r\n";
        $this->send("+ go ahead\r\n* OK still here\r\n* 2 FETCH (FLAGS (\\Seen))\r\n* 4 FETCH (UID 8 BODY[]<0> {3}\r\nxyz)\r\n* 3 FETCH (UID 7 BODY[]<0> {" . strlen($body) . "}\r\n" . $body . ")\r\nTAG1 OK FETCH completed\r\n");
        self::assertSame($body, $this->protocol->fetchSection(7, 'BODY.PEEK[]<0.1001>', 1000));
        self::assertStringStartsWith('TAG1 UID FETCH 7 (UID BODY.PEEK[]<0.1001>)', $this->received());

        $this->send("* 3 FETCH (BODY[HEADER]<0> \"Subject: \\\"q\\\"\" UID 7)\r\nTAG2 OK\r\n");
        self::assertSame('Subject: "q"', $this->protocol->fetchSection(7, 'BODY.PEEK[HEADER]<0.100>', 100));
        $this->send("* 3 FETCH (UID 7 BODY[]<0> NIL)\r\nTAG3 OK\r\n");
        self::assertNull($this->protocol->fetchSection(7, 'BODY.PEEK[]<0.100>', 100), 'gone');
        $this->send("TAG4 NO [EXPUNGEISSUED] Some messages were expunged\r\n");
        try {
            $this->protocol->fetchSection(7, 'BODY.PEEK[]<0.100>', 100);
            self::fail('NO is an error.');
        } catch (ImapServerErrorException $error) {
            self::assertStringStartsWith('NO', $error->getMessage());
        }
    }

    public function testAnswersAreReadByALinearScanner(): void
    {
        // Audit ZLD-v4-I-1a: no regular expression over server text; a 64 KB quoted body with escapes.
        $quoted = str_repeat('ab\\"cd\\\\', 8192);
        $this->send('* 3 FETCH (UID 7 BODY[]<0> "' . $quoted . "\")\r\nTAG1 OK\r\n");
        $started = hrtime(true);
        self::assertSame(str_repeat('ab"cd\\', 8192), $this->protocol->fetchSection(7, 'BODY.PEEK[]<0.100000>', 100_000));
        self::assertLessThan(1_000_000_000, hrtime(true) - $started);
        // Odd answers: not a FETCH, a bad sequence number, nested lists with quotes, a cut list, a cut placeholder,
        // a cut quote, a bracketed name with a list inside, the body before the UID.
        $answers = "* 2 EXPUNGE\r\n* 2 LIST () \"/\" {1}\r\na {1}\r\nb\r\n* x FETCH (UID 7 BODY[]<0> \"no\")\r\n* 3 FETCH (UID 7 BODY[]<0> \"cut\\\r\n* 3 FETCH (UID 7 FLAGS (\\Seen\r\n"
            . "* 3 FETCH (UID 7 X {}\r\n* 3 FETCH (UID 7 X {1x}\r\n* 3 FETCH (UID 7 X {#zz\r\n* 3 FETCH (FLAGS (\\Seen \"a)(\" (b)) UID 7 BODY[HEADER.FIELDS (A B)]<0> \"hd\")\r\n* 3 FETCH (UID\r\nTAG2 OK\r\n";
        $this->send($answers);
        self::assertSame('hd', $this->protocol->fetchSection(7, 'BODY.PEEK[HEADER]<0.100>', 100));
        self::assertNotNull($this->server);
        fwrite($this->server, "* 3 FETCH (BODY[]<0> {2}\r\nok UID 7)\r\nTAG3 OK\r\n");
        self::assertSame('ok', $this->protocol->fetchSection(7, 'BODY.PEEK[]<0.100>', 100), 'a literal before the UID is kept');
    }

    public function testManyLiteralsInOneAnswerAreRefusedFast(): void
    {
        // Audit ZLD-v5-L-1: 20 000 empty literals (the scan was quadratic: 16.6 s for 10 000).
        $answer = fopen('php://temp/maxmemory:0', 'w+');
        self::assertIsResource($answer);
        fwrite($answer, '* 1 FETCH (UID 7 X {0}' . "\r\n" . str_repeat(" {0}\r\n", 20_000) . ")\r\nTAG1 OK\r\n");
        rewind($answer);
        $protocol = new ScriptedImapProtocol($answer);
        $started  = hrtime(true);

        try {
            $protocol->fetchSection(7, 'BODY.PEEK[]<0.100>', 100);
            self::fail('Too many literals.');
        } catch (RuntimeException $refused) {
            self::assertSame('too many literals in one answer', $refused->getMessage());
        }
        self::assertLessThan(1_000_000_000, hrtime(true) - $started);
        $protocol->stream = false;
        fclose($answer);

        // Up to the cap the answer is read, the scan going on across literals: the UID first, the body last.
        $this->send('* 1 FETCH (UID 7 X (' . str_repeat("{1}\r\na ", 62) . ") BODY[]<0> {2}\r\nok)\r\nTAG1 OK\r\n");
        self::assertSame('ok', $this->protocol->fetchSection(7, 'BODY.PEEK[]<0.100>', 100));
        // A protocol text over the limit (lines between literals add up).
        $long = fopen('php://temp/maxmemory:0', 'w+');
        self::assertIsResource($long);
        fwrite($long, '* 1 FETCH (UID 7 X {0}' . "\r\n" . str_repeat(str_repeat('y', 600_000) . " {0}\r\n", 2));
        rewind($long);
        $scripted = new ScriptedImapProtocol($long);

        try {
            $scripted->fetchSection(7, 'BODY.PEEK[]<0.100>', 100);
            self::fail('The protocol text is over the limit.');
        } catch (RuntimeException $refused) {
            self::assertSame('answer over the limit', $refused->getMessage());
        }
        $scripted->stream = false;
        fclose($long);
    }

    public function testALiteralOfAnotherMessageIsDropped(): void
    {
        // Audit ZLD-v4-I-1b: read within the budget and never kept.
        $size   = 4_194_304;
        $answer = fopen('php://temp/maxmemory:0', 'w+');
        self::assertIsResource($answer);
        fwrite($answer, '* 1 FETCH (UID 8 BODY[]<0> {' . $size . "}\r\n");
        for ($i = 0; $i < 4096; ++$i) {
            fwrite($answer, str_repeat('z', 1024));
        }
        fwrite($answer, ")\r\n* 2 FETCH (UID 9 BODY[]<0> {2}\r\nok)\r\nTAG1 OK\r\n");
        rewind($answer);
        $protocol = new ScriptedImapProtocol($answer);
        $protocol->setReadLimits(30, $size, 2 * $size + 16_777_216);
        memory_reset_peak_usage();
        $base = memory_get_usage();
        self::assertSame('ok', $protocol->fetchSection(9, 'BODY.PEEK[]<0.' . $size . '>', $size));
        self::assertLessThan(1_048_576, memory_get_peak_usage() - $base);
        $protocol->stream = false;
        fclose($answer);

        $this->send("* 1 FETCH (UID 8 BODY[]<0> {10}\r\nabc");
        self::assertNotNull($this->server);
        stream_socket_shutdown($this->server, STREAM_SHUT_WR);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('connection closed in a literal');
        $this->protocol->fetchSection(9, 'BODY.PEEK[]<0.100>', 100);
    }

    public function testAMarkerAfterALiteralIsAProtocolLine(): void
    {
        // Audit ZLD-v3-L-2: a literal ending mid-line, then a marker over the limit.
        $this->send("* 3 FETCH (UID 7 BODY[]<0> {3}\r\nabc{5000000}\r\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('literal over the limit');
        $this->protocol->fetchSection(7, 'BODY.PEEK[]<0.1001>', 1000);
    }

    public function testALiteralOverTheRequestedSizeIsRefused(): void
    {
        $this->send("* 3 FETCH (UID 7 BODY[]<0> {101}\r\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('literal over the limit');
        $this->protocol->fetchSection(7, 'BODY.PEEK[]<0.101>', 100);
    }

    public function testALiteralCutByTheServer(): void
    {
        $this->send("* 3 FETCH (UID 7 BODY[]<0> {10}\r\nabc");
        self::assertNotNull($this->server);
        stream_socket_shutdown($this->server, STREAM_SHUT_WR);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('connection closed in a literal');
        $this->protocol->fetchSection(7, 'BODY.PEEK[]<0.100>', 100);
    }

    public function testALargeSectionIsHeldAboutTwice(): void
    {
        // A 4 MB section: the library's line-by-line response kept tens of copies; the reader about two.
        $size   = 4_194_304;
        $answer = fopen('php://temp/maxmemory:0', 'w+');
        self::assertIsResource($answer);
        fwrite($answer, '* 1 FETCH (UID 9 BODY[]<0> {' . $size . "}\r\n");
        for ($i = 0; $i < 4096; ++$i) {
            fwrite($answer, str_repeat("\r\n", 512));
        }
        fwrite($answer, ")\r\nTAG1 OK\r\n");
        rewind($answer);
        $protocol = new ScriptedImapProtocol($answer);
        $protocol->setReadLimits(30, $size, 2 * $size + 16_777_216);
        memory_reset_peak_usage();
        $base    = memory_get_usage();
        $section = $protocol->fetchSection(9, 'BODY.PEEK[]<0.' . $size . '>', $size);
        self::assertSame($size, strlen((string) $section));
        self::assertLessThan(3 * $size, memory_get_peak_usage() - $base);
        $protocol->stream = false;
        fclose($answer);
    }

    public function testNotConnectedForASection(): void
    {
        $memory = fopen('php://memory', 'r');
        self::assertIsResource($memory);
        $protocol         = new ScriptedImapProtocol($memory);
        $protocol->stream = false;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not connected');
        $protocol->fetchSection(1, 'BODY.PEEK[]<0.10>', 10);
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
