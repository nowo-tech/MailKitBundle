<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Client;

use SensitiveParameter;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;
use Webklex\PHPIMAP\Exceptions\RuntimeException;

use function assert;
use function base64_encode;
use function count;
use function explode;
use function feof;
use function fread;
use function hrtime;
use function intdiv;
use function is_numeric;
use function is_resource;
use function is_string;
use function ltrim;
use function min;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stream_get_meta_data;
use function stream_select;
use function stream_set_blocking;
use function stream_socket_enable_crypto;
use function strlen;
use function strpos;
use function strtoupper;
use function substr;
use function trim;

use const PHP_INT_MAX;
use const PREG_OFFSET_CAPTURE;
use const STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
use const STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

/**
 * The library's IMAP protocol with MailKit's safeguards (2.12.0, audit ZLD), one object per connection:
 *
 * - **Deadline**: reads are non-blocking `fread()` calls in small chunks with a wait (`stream_select()`) bounded by the
 *   per-read timeout and an absolute deadline for the whole operation, checked between reads, so a server that drips
 *   bytes cannot hold a worker (audit ZLD-v-L-1).
 * - **Byte limits**: a line (a literal's chunk included) is cut at the literal limit plus 64 KB, a literal marker over
 *   the limit is refused before it is read (in any form the library reads: mid-line, `{5e6}`, `{N+}`), and an operation reads at most its byte budget.
 * - **STARTTLS**: TLS 1.2 or 1.3; bytes the server sent after its `OK` and before the handshake (response injection)
 *   refuse the connection instead of being read later as if they came over TLS.
 * - **XOAUTH2**: nothing is written to the PHP error log (the library logs server challenges); a `NO` / `BAD` answer
 *   throws {@see ImapServerErrorException} (a refusal), a read failure {@see RuntimeException} (transient).
 *
 * @internal
 */
class GuardedImapProtocol extends ImapProtocol
{
    /** TLS versions accepted after STARTTLS (implicit TLS takes them from the stream context). */
    public const CRYPTO_METHOD = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    /** Longest chunk read at once from the socket. */
    private const CHUNK = 8192;

    /** Longest protocol line read by {@see fetchSection()} (literals are read apart). */
    private const PROTOCOL_LINE = 1_048_576;

    /** Room a line may take beyond the literal limit (the rest of a response line after a literal). */
    private const LINE_SLACK = 65_536;

    /** Most server lines read while authenticating (continuations and untagged lines). */
    private const MAX_AUTH_LINES = 16;

    private int $deadline = PHP_INT_MAX;

    /** Nanoseconds of silence tolerated on one read. */
    private int $readTimeout = 30_000_000_000;

    /** Largest `{N}` literal accepted. */
    private int $maxLiteral = 33_554_432;

    /** Bytes the operation may still read. */
    private int $budget = PHP_INT_MAX;

    /** Bytes read from the socket and not yet returned as a line. */
    private string $buffer = '';

    /**
     * Sets the absolute deadline (`hrtime(true)` nanoseconds) of the operation on this connection.
     */
    public function setDeadline(int $deadline): void
    {
        // @igor-ignore - One protocol object per connection (built per call, closed in finally), never shared.
        $this->deadline = $deadline;
    }

    /**
     * Sets the read limits: seconds of silence on one read, the largest literal and the bytes the operation may read.
     */
    public function setReadLimits(int $readTimeout, int $maxLiteral, int $budget): void
    {
        // @igor-ignore - One protocol object per connection (built per call, closed in finally), never shared.
        $this->readTimeout = $readTimeout * 1_000_000_000;
        // @igor-ignore - Same: per-connection limits.
        $this->maxLiteral = $maxLiteral;
        // @igor-ignore - Same: per-connection limits.
        $this->budget = $budget;
    }

    /**
     * {@inheritDoc}
     */
    public function getCryptoMethod(): int
    {
        return self::CRYPTO_METHOD;
    }

    /**
     * {@inheritDoc}
     *
     * Read in small non-blocking chunks, under the per-read timeout, the operation deadline and the byte limits. Used
     * by the library's commands (folders, search, sizes, flags); message sections go through {@see fetchSection()}.
     */
    public function nextLine(Response $response): string
    {
        $line = $this->line($this->maxLiteral + self::LINE_SLACK);
        if ($this->literalOverLimit($line)) {
            throw new RuntimeException('literal over the limit');
        }
        // The library documents an array, and passes each line as a string (as here).
        // @igor-ignore - The response belongs to this one request on a per-call connection, never shared.
        $response->addResponse($line); // @phpstan-ignore argument.type

        return $line;
    }

    /**
     * `UID FETCH <uid> (UID <item>)` read by MailKit's literal-aware reader (audit ZLD-v3): protocol lines are read as
     * lines and only they are checked for a literal marker (`{N}` at the end of the line, N within `$maxBytes` and the
     * literal limit); a literal is read as exactly N bytes into one string, never split into lines, never stored in a
     * library response. Untagged answers for other messages are read and dropped.
     *
     * @throws ImapServerErrorException the server answered `NO` / `BAD`
     * @throws RuntimeException a read failed, timed out, passed the deadline or a limit
     *
     * @return string|null the section the server answered for `$uid` (`BODY[...]` as a literal or a quoted string), or
     *                     null when it answered none (the message is gone)
     */
    public function fetchSection(int $uid, string $item, int $maxBytes): ?string
    {
        $tag = null;
        $this->sendRequest('UID FETCH', [(string) $uid, '(UID ' . $item . ')'], $tag);
        $prefix = $tag . ' ';
        $found  = null;
        while (true) {
            $line = $this->line(self::PROTOCOL_LINE);
            if (str_starts_with($line, $prefix)) {
                $status = trim(substr($line, strlen($prefix)));
                if (str_starts_with(strtoupper($status), 'OK')) {
                    return $found;
                }

                throw new ImapServerErrorException($status);
            }
            if (!str_starts_with($line, '* ')) {
                continue;
            }
            // One untagged answer: its protocol text, each literal replaced by a "{#n}" placeholder.
            $text     = '';
            $literals = [];
            while (preg_match('/\{(\d{1,19})\}\r?\n\z/', $line, $marker, PREG_OFFSET_CAPTURE) === 1) {
                if ((float) $marker[1][0] > min($maxBytes, $this->maxLiteral)) {
                    throw new RuntimeException('literal over the limit');
                }
                $text .= substr($line, 0, $marker[0][1]) . '{#' . count($literals) . '}';
                $literals[] = $this->literal((int) $marker[1][0]);
                $line       = $this->line(self::PROTOCOL_LINE);
            }
            $found = $this->section($text . $line, $literals, $uid) ?? $found;
        }
    }

    /**
     * The `BODY[...]` value of a `FETCH` answer for `$uid`, or null.
     *
     * @param list<string> $literals
     */
    private function section(string $text, array $literals, int $uid): ?string
    {
        if (preg_match('/^\* \d+ FETCH \(/i', $text) !== 1 || preg_match('/[( ]UID (\d+)[ )]/i', $text, $id) !== 1 || (int) $id[1] !== $uid) {
            return null;
        }
        if (preg_match('/BODY\[[^\]]*\](?:<\d+>)? (?:\{#(\d+)\}|"((?:[^"\\\\]|\\\\.)*)")/i', $text, $value) !== 1) {
            return null;
        }

        return isset($value[2]) ? (string) preg_replace('/\\\\(.)/', '$1', $value[2]) : $literals[(int) $value[1]] ?? null;
    }

    /**
     * One line from the buffer and the socket (with its line break; a last line without one gets "\n").
     *
     * @throws RuntimeException not connected, nothing left, a line over `$limit`, the deadline, a silent read or the
     *                          byte budget
     */
    private function line(int $limit): string
    {
        $stream = $this->stream;
        if (!is_resource($stream)) {
            throw new RuntimeException('not connected');
        }
        $eol = strpos($this->buffer, "\n");
        if ($eol === false) {
            stream_set_blocking($stream, false);

            try {
                $eol = $this->fill($stream, $limit);
            } finally {
                stream_set_blocking($stream, true);
            }
        }
        if ($eol === null) {
            $line = $this->buffer;
            // @igor-ignore - Per-connection read state (one protocol object per call, never shared).
            $this->buffer = '';
            if ($line === '') {
                throw new RuntimeException('empty response');
            }

            return $line . "\n";
        }
        $line = substr($this->buffer, 0, $eol + 1);
        // @igor-ignore - Per-connection read state (one protocol object per call, never shared).
        $this->buffer = substr($this->buffer, $eol + 1);

        return $line;
    }

    /**
     * Exactly `$size` bytes (a literal), read into one string: at most about twice the literal in memory at once.
     *
     * @throws RuntimeException the stream ended first, the deadline, a silent read or the byte budget
     */
    private function literal(int $size): string
    {
        // Read right after a line of the same answer: the stream is open.
        $stream = $this->stream;
        assert(is_resource($stream));
        stream_set_blocking($stream, false);

        try {
            while (strlen($this->buffer) < $size) {
                if (!$this->chunk($stream)) {
                    throw new RuntimeException('connection closed in a literal');
                }
            }
        } finally {
            stream_set_blocking($stream, true);
        }
        if (strlen($this->buffer) === $size) {
            $literal = $this->buffer;
            // @igor-ignore - Per-connection read state (one protocol object per call, never shared).
            $this->buffer = '';

            return $literal;
        }
        $literal = substr($this->buffer, 0, $size);
        // @igor-ignore - Per-connection read state (one protocol object per call, never shared).
        $this->buffer = substr($this->buffer, $size);

        return $literal;
    }

    /**
     * True when the line holds a literal marker the library would read that announces more than the limit. The library
     * takes any space-separated token starting with `{` (after `(`) whose text up to the first `}` (all but the last
     * character without one) passes `is_numeric()`: also `{5e6}`, a marker mid-line or followed by spaces. `{N+}`
     * (LITERAL+) is checked as `{N}`. Tokens inside quoted strings are checked too (stricter than the library).
     */
    private function literalOverLimit(string $line): bool
    {
        if (!str_contains($line, '{')) {
            return false;
        }
        foreach (explode(' ', rtrim($line)) as $token) {
            $token = ltrim($token, '(');
            if (!str_starts_with($token, '{')) {
                continue;
            }
            // As the library reads it: up to the first "}", or (without one) all but the last character.
            $end  = strpos($token, '}');
            $size = $end === false ? substr($token, 1, -1) : substr($token, 1, $end - 1);
            $size = str_ends_with($size, '+') ? substr($size, 0, -1) : $size;
            if (is_numeric($size) && (float) $size > $this->maxLiteral) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads until the buffer holds a line break (its offset) or the stream ended (null).
     *
     * @param resource $stream
     *
     * @throws RuntimeException on the deadline, a silent read, a line over `$limit` or the byte budget
     */
    private function fill($stream, int $limit): ?int
    {
        $offset = strlen($this->buffer);
        while ($this->chunk($stream)) {
            $eol = strpos($this->buffer, "\n", $offset);
            if ($eol !== false) {
                return $eol;
            }
            if (strlen($this->buffer) > $limit) {
                throw new RuntimeException('line over the limit');
            }
            $offset = strlen($this->buffer);
        }

        return null;
    }

    /**
     * Appends one non-blocking read to the buffer (true), or false when the stream ended; waits with `stream_select()`
     * between reads, bounded by the per-read timeout and the operation deadline.
     *
     * @param resource $stream
     *
     * @throws RuntimeException on the deadline, a silent read or the byte budget
     */
    private function chunk($stream): bool
    {
        while (true) {
            $now = (int) hrtime(true);
            if ($now > $this->deadline) {
                throw new RuntimeException('operation deadline exceeded');
            }
            $chunk = fread($stream, self::CHUNK);
            if (is_string($chunk) && $chunk !== '') {
                // @igor-ignore - Per-connection read state (one protocol object per call, never shared).
                $this->budget -= strlen($chunk);
                // @igor-ignore - Per-connection read buffer.
                $this->buffer .= $chunk;
                if ($this->budget < 0) {
                    throw new RuntimeException('operation byte budget exceeded');
                }

                return true;
            }
            if (feof($stream)) {
                return false;
            }
            $wait  = min($this->deadline - $now, $this->readTimeout);
            $read  = [$stream];
            $write = $except = null;
            if (@stream_select($read, $write, $except, intdiv($wait, 1_000_000_000), intdiv($wait % 1_000_000_000, 1000)) !== 1) {
                throw new RuntimeException((int) hrtime(true) > $this->deadline ? 'operation deadline exceeded' : 'read timed out');
            }
        }
    }

    /**
     * {@inheritDoc}
     *
     * XOAUTH2 (RFC 7628 framing): a continuation is answered with an empty line (the server then refuses); nothing is
     * logged.
     *
     * @throws ImapServerErrorException the server answered `NO` / `BAD` (its status line, without the request)
     * @throws RuntimeException a read failed, timed out or the deadline passed
     */
    public function authenticate(string $user, #[SensitiveParameter] string $token): Response
    {
        $tag      = null;
        $response = $this->sendRequest('AUTHENTICATE', ['XOAUTH2', base64_encode("user={$user}\1auth=Bearer {$token}\1\1")], $tag);
        $prefix   = $tag . ' ';
        for ($i = 0; $i < self::MAX_AUTH_LINES; ++$i) {
            $line = $this->nextLine($response);
            if (str_starts_with($line, '+')) {
                $this->write($response, '');

                continue;
            }
            if (!str_starts_with($line, $prefix)) {
                continue;
            }
            $status = trim(substr($line, strlen($prefix)));
            if (str_starts_with(strtoupper($status), 'OK')) {
                // @igor-ignore - The response belongs to this one request on a per-call connection, never shared.
                return $response->setResult([true]);
            }

            throw new ImapServerErrorException($status);
        }

        throw new RuntimeException('authentication did not finish');
    }

    /**
     * {@inheritDoc}
     *
     * Refuses bytes received after the `OK` and before the handshake; TLS 1.2 or 1.3.
     */
    protected function enableStartTls(): void
    {
        $this->requestAndResponse('STARTTLS');
        $stream = $this->stream;
        if (!is_resource($stream) || $this->buffer !== '' || stream_get_meta_data($stream)['unread_bytes'] !== 0) {
            throw new ConnectionFailedException('unexpected data before the TLS handshake');
        }
        if (@stream_socket_enable_crypto($stream, true, self::CRYPTO_METHOD) !== true) {
            throw new ConnectionFailedException('failed to enable TLS');
        }
    }
}
