<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Mime;

use Nowo\MailKitBundle\Mailbox\Value\SyncedMessage;
use ValueError;

use function array_shift;
use function base64_decode;
use function count;
use function explode;
use function function_exists;
use function iconv;
use function in_array;
use function intdiv;
use function ksort;
use function mb_convert_encoding;
use function mb_scrub;
use function mb_substr;
use function min;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function quoted_printable_decode;
use function rawurldecode;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function strspn;
use function strtolower;
use function strtoupper;
use function substr;
use function substr_compare;
use function trim;

use const PREG_SET_ORDER;

/**
 * A bounded reader of raw RFC 5322 / MIME messages in plain PHP (2.14.0, MK-RAW-MIME: RFC 5322, 2045 – 2047, 2231),
 * for raw messages from any source — an inbound webhook (SendGrid raw, Mailgun `/mime`, SES, Cloudflare Email
 * Workers) or an IMAP mailbox ({@see SyncedMessage::$rawMime}).
 *
 * Every limit of {@see RawMimeLimits} is enforced **while** reading:
 *
 * - the raw size before anything else;
 * - the part count and the nesting depth: parts are found by a bounded scan of offsets into the one message string
 *   (no copy of a part, no tree), counted as they are found, so a message with a million boundaries stops at the
 *   limit;
 * - each header block (top level and per part) in bytes and in fields;
 * - a file over the per-file size is estimated from its encoded size and not decoded (it comes out
 *   {@see RawMimeFile::$oversized}); text and HTML bodies are cut at the text limit, never refused.
 *
 * Nothing is decompressed: base64 and quoted-printable only shrink, an archive stays an opaque file and a
 * `message/rfc822` part is a file, never parsed. RFC 2047 encoded words (file names, {@see RawMimeMessage::decoded()})
 * and RFC 2231 parameters (`filename*=utf-8''…`, continuations) are decoded; charsets go to UTF-8 (unknown or invalid
 * bytes are scrubbed). A header without a valid `Content-Type` is `text/plain` (RFC 2045 §5.2).
 *
 * Stateless: every counter lives in the call (FrankenPHP worker-safe). No exception carries message content.
 */
final readonly class RawMimeReader implements RawMimeReaderInterface
{
    /** A valid boundary (RFC 2046 §5.1.1: 1 to 70 characters, not ending with a space). */
    private const BOUNDARY = '~^[0-9A-Za-z\'()+_,\-./:=? ]{0,69}[0-9A-Za-z\'()+_,\-./:=?]$~D';

    /** One RFC 2047 encoded word. */
    private const ENCODED_WORD = '=\?[^?\s]{1,40}\?[QqBb]\?[^?\s]*\?=';

    /** Bytes searched at once when a search must stop before the end of the message. */
    private const WINDOW = 1_048_576;

    /** Parameters read from one structured header. */
    private const MAX_PARAMETERS = 64;

    /** Longest file name kept (characters). */
    private const NAME_MAX = 255;

    /**
     * @param RawMimeLimits $limits the bounds
     */
    public function __construct(private RawMimeLimits $limits = new RawMimeLimits())
    {
    }

    /**
     * {@inheritDoc}
     */
    public function read(string $raw): RawMimeMessage
    {
        $length = strlen($raw);
        if ($length > $this->limits->maxRawBytes) {
            throw new RawMimeRejected(RawMimeRejection::TooLarge);
        }
        if ($length === strspn($raw, " \t\r\n")) {
            throw new RawMimeRejected(RawMimeRejection::Unparsable);
        }
        $raw                  = str_replace("\r\n", "\n", $raw);
        [$headers, $bodyFrom] = $this->headerBlock($raw, 0, strlen($raw));
        if ($headers === []) {
            throw new RawMimeRejected(RawMimeRejection::Unparsable);
        }
        $parts = 0;
        $text  = null;
        $html  = null;
        $files = [];
        $this->walk($raw, $headers, $bodyFrom, strlen($raw), 1, $parts, $text, $html, $files);

        return new RawMimeMessage($headers, $text ?? '', $html, $files);
    }

    /**
     * RFC 2047 encoded words of a header value (a subject, a display name, a file name) decoded to UTF-8, adjacent
     * words joined, control and format characters replaced by a space. For display text only: never parse an
     * address from the result.
     */
    public static function decodeWords(string $value): string
    {
        if (str_contains($value, '=?')) {
            $value = preg_replace_callback(
                '/' . self::ENCODED_WORD . '(?:[ \t\n]*' . self::ENCODED_WORD . ')*/',
                static fn (array $run): string => self::decodeRun($run[0]),
                $value,
            ) ?? $value;
        }

        return trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', mb_scrub($value, 'UTF-8')));
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @param list<RawMimeFile> $files
     */
    private function walk(string $raw, array $headers, int $from, int $end, int $depth, int &$parts, ?string &$text, ?string &$html, array &$files): void
    {
        if ($depth > $this->limits->maxDepth) {
            throw new RawMimeRejected(RawMimeRejection::TooDeep);
        }
        if (++$parts > $this->limits->maxParts) {
            throw new RawMimeRejected(RawMimeRejection::TooManyParts);
        }
        [$type, $params] = $this->parameters($this->first($headers, 'content-type') ?? '');
        if (!str_contains($type, '/')) {
            $type = 'text/plain';
        }
        if (str_starts_with($type, 'multipart/')) {
            foreach ($this->children($raw, $params['boundary'] ?? '', $from, $end) as [$start, $stop]) {
                [$childHeaders, $childFrom] = $this->headerBlock($raw, $start, $stop);
                $this->walk($raw, $childHeaders, $childFrom, $stop, $depth + 1, $parts, $text, $html, $files);
            }

            return;
        }
        $encoding                          = strtolower(trim($this->first($headers, 'content-transfer-encoding') ?? ''));
        [$disposition, $dispositionParams] = $this->parameters($this->first($headers, 'content-disposition') ?? '');
        $name                              = self::decodeWords($dispositionParams['filename'] ?? $params['name'] ?? '');
        if (($type === 'text/plain' || $type === 'text/html') && $disposition !== 'attachment' && $name === '') {
            if ($type === 'text/plain') {
                $text = $this->append($text, $raw, $from, $end, $encoding, $params['charset'] ?? '');
            } else {
                $html = $this->append($html, $raw, $from, $end, $encoding, $params['charset'] ?? '');
            }

            return;
        }
        $contentId = trim($this->first($headers, 'content-id') ?? '', " \t<>");
        $bytes     = $this->file($raw, $from, $end - $from, $encoding);
        $files[]   = new RawMimeFile(
            $name === '' ? 'attachment' : mb_substr($name, 0, self::NAME_MAX, 'UTF-8'),
            $type,
            $bytes ?? '',
            $disposition === 'inline' || $contentId !== '',
            $contentId === '' ? null : mb_substr(mb_scrub($contentId, 'UTF-8'), 0, self::NAME_MAX, 'UTF-8'),
            $bytes === null,
        );
    }

    /**
     * A body part joined to the bodies of its kind read so far, within the text limit in all.
     */
    private function append(?string $current, string $raw, int $from, int $end, string $encoding, string $charset): ?string
    {
        $room = $this->limits->maxTextBytes - ($current === null ? 0 : strlen($current) + 1);
        if ($room <= 0) {
            return $current;
        }
        // A bounded slice: quoted-printable needs at most three bytes per decoded byte, base64 4 per 3.
        $slice   = substr($raw, $from, min($end - $from, $room * 3 + 4));
        $decoded = self::utf8(substr($this->decode($slice, $encoding), 0, $room), $charset);

        return $current === null ? $decoded : $current . "\n" . $decoded;
    }

    /**
     * The decoded bytes of a file, or null when they would be over the per-file limit (then not decoded).
     */
    private function file(string $raw, int $from, int $size, string $encoding): ?string
    {
        $max = $this->limits->maxFileBytes;
        switch ($encoding) {
            case 'base64':
                // Estimated before any copy: every 4 encoded characters are 3 bytes, line breaks add about 3 %.
                if (intdiv($size, 4) * 3 > $max + intdiv($max, 16) + 1024) {
                    return null;
                }
                $bytes = $this->decode(substr($raw, $from, $size), 'base64');
                break;
            case 'quoted-printable':
                if ($size > $max * 3) {
                    return null;
                }
                $bytes = quoted_printable_decode(substr($raw, $from, $size));
                break;
            default:
                if ($size > $max) {
                    return null;
                }
                $bytes = substr($raw, $from, $size);
        }

        return strlen($bytes) > $max ? null : $bytes;
    }

    private function decode(string $body, string $encoding): string
    {
        return match ($encoding) {
            'base64'           => base64_decode((string) preg_replace('/[^A-Za-z0-9+\/=]+/', '', $body), false),
            'quoted-printable' => quoted_printable_decode($body),
            default            => $body,
        };
    }

    /**
     * The parts of a multipart body as offsets: delimiters (`--boundary` at a line start, then only spaces or tabs) are
     * found by a bounded scan; the preamble and the epilogue are dropped; more parts than the limit refuse the message.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function children(string $raw, string $boundary, int $from, int $end): array
    {
        if (preg_match(self::BOUNDARY, $boundary) !== 1) {
            throw new RawMimeRejected(RawMimeRejection::Unparsable);
        }
        $delimiter = "\n--" . $boundary;
        $length    = strlen($delimiter);
        // The body starts right after a line break (the blank line), so a delimiter on its first line is found too.
        $position = $from > 0 && $raw[$from - 1] === "\n" ? $from - 1 : $from;
        $children = [];
        $current  = null;
        while (($hit = $this->find($raw, $delimiter, $position, $end)) !== false) {
            $after   = $hit + $length;
            $lineEnd = $this->find($raw, "\n", $after, $end);
            $lineEnd = $lineEnd === false ? $end : $lineEnd;
            if ($after + 2 <= $end && substr_compare($raw, '--', $after, 2) === 0) {
                if ($current !== null) {
                    $children[] = [$current, $hit];
                }

                return $children; // the close delimiter: the rest is the epilogue
            }
            if (strspn($raw, " \t", $after, $lineEnd - $after) !== $lineEnd - $after) {
                $position = $hit + 1; // `--boundaryXYZ` is not this delimiter

                continue;
            }
            if ($current !== null) {
                $children[] = [$current, $hit];
                if (count($children) >= $this->limits->maxParts) {
                    throw new RawMimeRejected(RawMimeRejection::TooManyParts);
                }
            }
            $current  = min($lineEnd + 1, $end);
            $position = $lineEnd;
        }
        if ($current !== null) {
            $children[] = [$current, $end];
        }

        return $children;
    }

    /**
     * The header fields of the entity starting at `$from` and the offset of its body.
     *
     * @return array{0: list<array{0: string, 1: string}>, 1: int}
     */
    private function headerBlock(string $raw, int $from, int $end): array
    {
        if ($from >= $end) {
            return [[], $end];
        }
        if ($raw[$from] === "\n") {
            return [[], $from + 1];
        }
        $max   = $this->limits->maxHeaderBytes;
        $blank = $this->find($raw, "\n\n", $from, min($end, $from + $max + 2));
        if ($blank === false) {
            if ($end - $from > $max) {
                throw new RawMimeRejected(RawMimeRejection::HeadersTooLarge);
            }

            return [$this->headers(substr($raw, $from, $end - $from)), $end];
        }

        return [$this->headers(substr($raw, $from, $blank - $from)), $blank + 2];
    }

    /**
     * Offset of `$needle` between `$from` and `$end` (the whole needle before `$end`), searched in bounded windows when
     * `$end` is not the end of the message.
     */
    private function find(string $raw, string $needle, int $from, int $end): int|false
    {
        $length = strlen($needle);
        if ($end === strlen($raw)) {
            return $from + $length <= $end ? strpos($raw, $needle, $from) : false;
        }
        while ($from + $length <= $end) {
            $span = min(self::WINDOW, $end - $from);
            $hit  = strpos(substr($raw, $from, $span), $needle);
            if ($hit !== false) {
                return $from + $hit;
            }
            if ($from + $span >= $end) {
                return false;
            }
            $from += $span - $length + 1;
        }

        return false;
    }

    /**
     * Unfolded name / value pairs of a header block, in order (an mbox `From ` line and lines that are no field are
     * skipped).
     *
     * @return list<array{0: string, 1: string}>
     */
    private function headers(string $block): array
    {
        $lines = explode("\n", (string) preg_replace('/\n[ \t]+/', ' ', $block), $this->limits->maxHeaders + 2);
        if ($lines !== [] && $lines[count($lines) - 1] === '') {
            unset($lines[count($lines) - 1]);
        }
        if (count($lines) > $this->limits->maxHeaders) {
            throw new RawMimeRejected(RawMimeRejection::TooManyHeaders);
        }
        $headers = [];
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                continue;
            }
            $name = substr($line, 0, $colon);
            if (preg_match('/^[!-9;-~]{1,76}$/D', $name) !== 1) {
                continue;
            }
            $headers[] = [$name, substr(trim(substr($line, $colon + 1)), 0, $this->limits->maxHeaderValueBytes)];
        }

        return $headers;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function first(array $headers, string $name): ?string
    {
        foreach ($headers as [$header, $value]) {
            if (strtolower($header) === $name) {
                return $value;
            }
        }

        return null;
    }

    /**
     * A structured header (`type/subtype; key=value; key="quoted"`, RFC 2231 `key*=charset'lang'%xx` and `key*0*=` /
     * `key*1=` continuations) as its lower-case main value and its parameters (keys lower case). Split by a linear
     * scan that honours quoted strings.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function parameters(string $value): array
    {
        $segments  = $this->segments($value);
        $main      = strtolower(trim((string) array_shift($segments)));
        $plain     = [];
        $continued = [];
        foreach ($segments as $segment) {
            $eq = strpos($segment, '=');
            if ($eq === false) {
                continue;
            }
            $key = strtolower(trim(substr($segment, 0, $eq)));
            $val = trim(substr($segment, $eq + 1));
            if (strlen($val) >= 2 && str_starts_with($val, '"') && str_ends_with($val, '"')) {
                $val = (string) preg_replace('/\\\\(.)/s', '$1', substr($val, 1, -1));
            }
            if (preg_match('/^([a-z0-9\-_.]+)\*(\d{1,2})?\*?$/D', $key, $match) === 1) {
                $continued[$match[1]][(int) ($match[2] ?? 0)] = [$val, str_ends_with($key, '*')];

                continue;
            }
            $plain[$key] = $val;
        }
        foreach ($continued as $key => $chunks) {
            ksort($chunks);
            $charset = 'utf-8';
            $joined  = '';
            foreach ($chunks as $index => [$chunk, $extended]) {
                if ($extended) {
                    if ($index === 0 && preg_match("/^([^']*)'[^']*'(.*)$/sD", $chunk, $parts) === 1) {
                        $charset = $parts[1] === '' ? 'utf-8' : $parts[1];
                        $chunk   = $parts[2];
                    }
                    $chunk = rawurldecode($chunk);
                }
                $joined .= $chunk;
            }
            $plain[$key] = self::utf8($joined, $charset);
        }

        return [$main, $plain];
    }

    /**
     * `;`-separated segments outside quoted strings, at most {@see self::MAX_PARAMETERS} + 1.
     *
     * @return list<string>
     */
    private function segments(string $value): array
    {
        $segments = [];
        $start    = 0;
        $quoted   = false;
        $length   = strlen($value);
        for ($i = 0; $i < $length; ++$i) {
            $char = $value[$i];
            if ($quoted && $char === '\\') {
                ++$i;

                continue;
            }
            if ($char === '"') {
                $quoted = !$quoted;

                continue;
            }
            if ($char === ';' && !$quoted) {
                $segments[] = substr($value, $start, $i - $start);
                $start      = $i + 1;
                if (count($segments) > self::MAX_PARAMETERS) {
                    return $segments;
                }
            }
        }
        $segments[] = substr($value, $start);

        return $segments;
    }

    /**
     * One run of adjacent encoded words: the bytes of consecutive words in one charset are joined before the
     * conversion (a character split over two words survives).
     */
    private static function decodeRun(string $run): string
    {
        preg_match_all('/=\?([^?\s]{1,40})\?([QqBb])\?([^?\s]*)\?=/', $run, $words, PREG_SET_ORDER);
        $out     = '';
        $charset = null;
        $bytes   = '';
        foreach ($words as [, $wordCharset, $encoding, $payload]) {
            $wordCharset = strtolower(explode('*', $wordCharset, 2)[0]); // RFC 2231 language suffix
            $decoded     = strtoupper($encoding) === 'B'
                ? base64_decode($payload, false)
                : quoted_printable_decode(str_replace('_', ' ', $payload));
            if ($charset !== null && $charset !== $wordCharset) {
                $out .= self::utf8($bytes, $charset);
                $bytes = '';
            }
            $charset = $wordCharset;
            $bytes .= $decoded;
        }

        return $out . ($charset === null ? '' : self::utf8($bytes, $charset));
    }

    /**
     * Bytes in a declared charset as valid UTF-8 (unknown charsets and invalid bytes are scrubbed).
     */
    private static function utf8(string $bytes, string $charset): string
    {
        if ($bytes === '') {
            return '';
        }
        $charset = strtolower(trim($charset, " \t\"'"));
        if (in_array($charset, ['', 'utf-8', 'utf8', 'us-ascii', 'ascii'], true)) {
            return mb_scrub($bytes, 'UTF-8');
        }

        try {
            $converted = mb_convert_encoding($bytes, 'UTF-8', $charset);
        } catch (ValueError) {
            $converted = function_exists('iconv') ? @iconv($charset, 'UTF-8//IGNORE', $bytes) : false;
        }

        return mb_scrub($converted === false ? $bytes : $converted, 'UTF-8');
    }
}
