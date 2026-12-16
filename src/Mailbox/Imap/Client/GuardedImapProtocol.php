<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Client;

use SensitiveParameter;
use SplMaxHeap;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;
use Webklex\PHPIMAP\Exceptions\RuntimeException;

use function array_keys;
use function array_pop;
use function assert;
use function base64_encode;
use function count;
use function ctype_digit;
use function explode;
use function feof;
use function fread;
use function hrtime;
use function intdiv;
use function is_int;
use function is_numeric;
use function is_resource;
use function is_string;
use function ltrim;
use function max;
use function min;
use function rtrim;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcspn;
use function stream_get_meta_data;
use function stream_select;
use function stream_set_blocking;
use function stream_socket_enable_crypto;
use function stripos;
use function strlen;
use function strpos;
use function strrpos;
use function strspn;
use function strtoupper;
use function substr;
use function trim;

use const PHP_INT_MAX;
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

    /**
     * Longest line (and literal) of the library's own commands (folders, sizes, flags, login): the library splits a
     * line with one copy per token (quadratic), outside the operation deadline (audit ZLD-v4-M-2).
     */
    public const LIBRARY_LINE = 65_536;

    /** Most literals in one `FETCH` answer (MailKit asks for one section: one literal). */
    private const MAX_LITERALS = 64;

    /** Largest UID (RFC 3501: a 32-bit unsigned number). */
    private const MAX_UID = 4_294_967_295;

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
        $line = $this->line(self::LIBRARY_LINE);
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
     * library response. A literal of an answer for another message is read and dropped (never kept); the answer is
     * read by a linear scanner (no regular expression over server text).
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
                $this->status($line, $prefix);

                return $found;
            }
            if (!str_starts_with($line, '* ')) {
                continue;
            }
            // One untagged answer: its protocol text, each literal replaced by a "{#n}" placeholder, scanned as it
            // grows (audit ZLD-v5-L-1), with at most MAX_LITERALS literals and PROTOCOL_LINE bytes of protocol text.
            $text     = '';
            $literals = [];
            $state    = [null, null, 0];
            while (($size = self::literalSize($line)) !== null) {
                if ($size > min($maxBytes, $this->maxLiteral)) {
                    throw new RuntimeException('literal over the limit');
                }
                if (count($literals) >= self::MAX_LITERALS) {
                    throw new RuntimeException('too many literals in one answer');
                }
                $text .= substr($line, 0, (int) strrpos($line, '{')) . '{#' . count($literals) . '}';
                if (strlen($text) > self::PROTOCOL_LINE) {
                    throw new RuntimeException('answer over the limit');
                }
                $state = self::fetchItems($text, $state);
                // A literal of another message is never kept: it is read and dropped.
                $literals[] = $state[0] !== null && $state[0] !== $uid ? $this->skip($size) : $this->literal($size);
                $line       = $this->line(self::PROTOCOL_LINE);
            }
            [$owner, $body] = self::fetchItems($text . $line, $state);
            if ($owner === $uid && $body !== null) {
                $found = is_int($body) ? $literals[$body] ?? null : $body;
            }
        }
    }

    /**
     * `UID SEARCH <criteria>` read by MailKit's streaming reader (audit ZLD-v4-M-2): the `* SEARCH` answer is parsed
     * chunk by chunk in linear time under the deadline and the byte budget (never as one library line), and only the
     * `$maxUids` lowest UIDs from `$min` up are kept, so a sweep still progresses from its cursor whatever the answer's
     * size.
     *
     * @throws ImapServerErrorException the server answered `NO` / `BAD`
     * @throws RuntimeException a read failed, timed out, passed the deadline or a limit
     *
     * @return list<int> ascending, without duplicates
     */
    public function uidSearch(string $criteria, int $maxUids, int $min = 1): array
    {
        $tag = null;
        $this->sendRequest('UID SEARCH', [$criteria], $tag);
        $prefix = $tag . ' ';
        $kept   = new SplMaxHeap();
        $seen   = [];
        while (true) {
            if ($this->head(9) === '* SEARCH ' || str_starts_with($this->buffer, "* SEARCH\r") || str_starts_with($this->buffer, "* SEARCH\n")) {
                $this->searchAnswer($kept, $seen, max(1, $maxUids), $min);

                continue;
            }
            $line = $this->line(self::LIBRARY_LINE);
            if (str_starts_with($line, $prefix)) {
                $this->status($line, $prefix);
                $uids = array_keys($seen);
                sort($uids);

                return $uids;
            }
        }
    }

    /**
     * Throws unless the tagged status is `OK`.
     *
     * @throws ImapServerErrorException
     */
    private function status(string $line, string $prefix): void
    {
        $status = trim(substr($line, strlen($prefix)));
        if (!str_starts_with(strtoupper($status), 'OK')) {
            throw new ImapServerErrorException($status);
        }
    }

    /**
     * Parses one `* SEARCH` answer from the buffer and the socket, chunk by chunk.
     *
     * @param SplMaxHeap<int> $kept the lowest UIDs kept (largest on top)
     * @param array<int, true> $seen the same UIDs, as a set
     */
    private function searchAnswer(SplMaxHeap $kept, array &$seen, int $maxUids, int $min): void
    {
        $stream = $this->stream;
        assert(is_resource($stream));
        // @igor-ignore - Per-connection read state (one protocol object per call, never shared).
        $this->buffer = substr($this->buffer, 8);
        $token        = '';
        stream_set_blocking($stream, false);

        try {
            while (true) {
                $eol  = strpos($this->buffer, "\n");
                $part = $eol === false ? $this->buffer : substr($this->buffer, 0, $eol);
                // @igor-ignore - Per-connection read state.
                $this->buffer = $eol === false ? '' : substr($this->buffer, $eol + 1);
                $words        = explode(' ', $token . $part);
                $token        = $eol === false ? array_pop($words) : '';
                foreach ($words as $word) {
                    $word = trim($word);
                    if ($word === '' || strlen($word) > 10 || !ctype_digit($word) || (int) $word < $min || (int) $word > self::MAX_UID || isset($seen[(int) $word])) {
                        continue;
                    }
                    $uid        = (int) $word;
                    $seen[$uid] = true;
                    $kept->insert($uid);
                    if ($kept->count() > $maxUids) {
                        unset($seen[$kept->extract()]);
                    }
                }
                if ($eol !== false) {
                    return;
                }
                if (strlen($token) > 32) {
                    throw new RuntimeException('search answer malformed');
                }
                if (!$this->chunk($stream)) {
                    throw new RuntimeException('connection closed in a search answer');
                }
            }
        } finally {
            stream_set_blocking($stream, true);
        }
    }

    /**
     * The first `$length` bytes of the buffer, read from the socket when needed (fewer at a line end or the end).
     */
    private function head(int $length): string
    {
        $stream = $this->stream;
        if (!is_resource($stream)) {
            throw new RuntimeException('not connected');
        }
        if (strlen($this->buffer) < $length && !str_contains($this->buffer, "\n")) {
            stream_set_blocking($stream, false);

            try {
                while (strlen($this->buffer) < $length && !str_contains($this->buffer, "\n") && $this->chunk($stream)) {
                    // Reads until enough is buffered.
                }
            } finally {
                stream_set_blocking($stream, true);
            }
        }

        return substr($this->buffer, 0, $length);
    }

    /**
     * The size of the literal a protocol line announces (`{N}` at its end), or null.
     */
    private static function literalSize(string $line): ?int
    {
        $line = rtrim($line, "\r\n");
        $open = strrpos($line, '{');
        if ($open === false || !str_ends_with($line, '}')) {
            return null;
        }
        $digits = substr($line, $open + 1, -1);
        if ($digits === '' || strlen($digits) > 18 || !ctype_digit($digits)) {
            return null;
        }

        return (int) $digits;
    }

    /**
     * A linear scan of a `FETCH` answer's protocol text (`* n FETCH (NAME VALUE …)`, literals as "{#n}"): its UID and
     * its `BODY[…]` value (a quoted string, unescaped, or a literal index). Resumable (audit ZLD-v5-L-1): it goes on from
     * the state of the previous scan of the same, longer text, re-reading at most the item cut by the end of the text,
     * so an answer is scanned in linear time however many literals it has.
     *
     * @param array{0: int|null, 1: int|string|null, 2: int} $state UID and body found so far, and the offset to go on
     *                                                              from (0: the start; -1: not a `FETCH` answer)
     *
     * @return array{0: int|null, 1: int|string|null, 2: int} the same shape
     */
    private static function fetchItems(string $text, array $state = [null, null, 0]): array
    {
        [$uid, $body, $at] = $state;
        $length            = strlen($text);
        if ($at === 0) {
            $start = stripos($text, ' FETCH (');
            if (!str_starts_with($text, '* ') || $start === false || !ctype_digit(substr($text, 2, $start - 2))) {
                return [null, null, -1];
            }
            $at = $start + 8;
        }
        if ($at < 0) {
            return [$uid, $body, $at];
        }
        while ($at < $length) {
            $item = $at;
            $at += strspn($text, ' ', $at);
            if ($at >= $length || $text[$at] === ')' || $text[$at] === "\r" || $text[$at] === "\n") {
                break;
            }
            // The name: up to a space or ")" outside "[...]" (BODY[HEADER.FIELDS (A B)]<0>).
            $from  = $at;
            $depth = 0;
            while ($at < $length && ($depth > 0 || ($text[$at] !== ' ' && $text[$at] !== ')'))) {
                $depth += $text[$at] === '[' ? 1 : ($text[$at] === ']' && $depth > 0 ? -1 : 0);
                ++$at;
            }
            $name = strtoupper(substr($text, $from, $at - $from));
            $at += strspn($text, ' ', $at);
            [$value, $at] = self::fetchValue($text, $at, $length);
            if ($name === 'UID' && is_string($value) && strlen($value) <= 10 && ctype_digit($value) && (int) $value <= self::MAX_UID) {
                $uid = (int) $value;
            } elseif (str_starts_with($name, 'BODY[') && ($value instanceof QuotedValue || is_int($value))) {
                $body = $value instanceof QuotedValue ? $value->value : $value;
            }
            if ($at >= $length) {
                // Cut by the end of the text read so far: read again, whole, by the next scan.
                return [$uid, $body, $item];
            }
        }

        return [$uid, $body, $at];
    }

    /**
     * One value at `$at`: a quoted string, a literal index, a skipped list (null) or an atom.
     *
     * @return array{0: int|QuotedValue|string|null, 1: int} the value and the offset after it
     */
    private static function fetchValue(string $text, int $at, int $length): array
    {
        $char = $text[$at] ?? '';
        if ($char === '"') {
            [$value, $at] = self::quoted($text, $at, $length);

            return [new QuotedValue($value), $at];
        }
        if ($char === '{' && ($text[$at + 1] ?? '') === '#') {
            $close = strpos($text, '}', $at);
            if ($close === false) {
                return [null, $length];
            }

            return [(int) substr($text, $at + 2, $close - $at - 2), $close + 1];
        }
        if ($char === '(') {
            $depth = 0;
            while ($at < $length) {
                $at += strcspn($text, '()"', $at);
                if ($at >= $length) {
                    break;
                }
                if ($text[$at] === '"') {
                    $at = self::quoted($text, $at, $length)[1];

                    continue;
                }
                $depth += $text[$at] === '(' ? 1 : -1;
                ++$at;
                if ($depth === 0) {
                    break;
                }
            }

            return [null, $at];
        }
        $size = strcspn($text, " )\r\n", $at);

        return [substr($text, $at, $size), $at + $size];
    }

    /**
     * A quoted string at `$at` (unescaped) and the offset after its closing quote, in one linear pass.
     *
     * @return array{0: string, 1: int}
     */
    private static function quoted(string $text, int $at, int $length): array
    {
        $value = '';
        ++$at;
        while ($at < $length) {
            $run = strcspn($text, '"\\', $at);
            $value .= substr($text, $at, $run);
            $at += $run;
            if ($at >= $length) {
                break;
            }
            if ($text[$at] === '\\') {
                $value .= $text[$at + 1] ?? '';
                $at += 2;

                continue;
            }

            return [$value, $at + 1];
        }

        return [$value, $length];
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
        if ($eol >= $limit) {
            // A line read whole from the socket (its end in the last chunk) may still be over the limit.
            throw new RuntimeException('line over the limit');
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
        // A whole-string substr() returns the same string (no copy).
        $literal = substr($this->buffer, 0, $size);
        // @igor-ignore - Per-connection read state (one protocol object per call, never shared).
        $this->buffer = substr($this->buffer, $size);

        return $literal;
    }

    /**
     * Reads `$size` bytes and drops them (a literal of another message): returns "" and keeps at most one chunk.
     *
     * @throws RuntimeException the stream ended first, the deadline, a silent read or the byte budget
     */
    private function skip(int $size): string
    {
        $stream = $this->stream;
        assert(is_resource($stream));
        stream_set_blocking($stream, false);

        try {
            while ($size > 0) {
                if ($this->buffer === '' && !$this->chunk($stream)) {
                    throw new RuntimeException('connection closed in a literal');
                }
                $take = min($size, strlen($this->buffer));
                $size -= $take;
                // @igor-ignore - Per-connection read state (one protocol object per call, never shared).
                $this->buffer = substr($this->buffer, $take);
            }
        } finally {
            stream_set_blocking($stream, true);
        }

        return '';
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
            if (is_numeric($size) && (float) $size > self::LIBRARY_LINE) {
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
