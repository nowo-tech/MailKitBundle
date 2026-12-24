<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Mime;

use Nowo\MailKitBundle\Graph\Inbound\AuthenticationResults;
use Nowo\MailKitBundle\Graph\Send\AttachmentFilename;
use Nowo\MailKitBundle\Mailbox\Value\SyncedMessage;

use function array_shift;
use function base64_decode;
use function count;
use function explode;
use function in_array;
use function intdiv;
use function ksort;
use function max;
use function mb_convert_encoding;
use function mb_list_encodings;
use function mb_scrub;
use function mb_strcut;
use function min;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function quoted_printable_decode;
use function rawurldecode;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strcasecmp;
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
 * - the part count and the nesting depth: parts are found by a scan of offsets into the one message string (no copy
 *   of a part, no tree), counted as they are found, so a message with a million boundaries stops at the limit;
 *   lines that only look like a delimiter (`--boundaryX`) count against a budget of `max_parts` × 1000 for the whole
 *   message, and a search inside a part copies at most about twice the distance to what it finds;
 * - each header block (top level and per part) in bytes and in fields;
 * - a file over the per-file size is estimated from its encoded size and not decoded (it comes out
 *   {@see RawMimeFile::$oversized}); text and HTML bodies are cut at the text limit (in UTF-8 bytes, after the charset
 *   conversion), never refused.
 *
 * An entity with more than one `Content-Type`, `Content-Transfer-Encoding` or `Content-Disposition` is refused
 * ({@see RawMimeRejection::Ambiguous}): readers that take the first and the last would see different messages.
 * File names go through {@see AttachmentFilename::neutralise()} (no directory part, no control or bidi characters, no
 * leading dots, no trailing dots or spaces); a `Content-ID` is kept only when it has RFC 2392 characters only.
 *
 * Nothing is decompressed: base64 and quoted-printable only shrink, an archive stays an opaque file and a
 * `message/rfc822` part is a file, never parsed. RFC 2047 encoded words (file names, {@see RawMimeMessage::decoded()})
 * and RFC 2231 parameters (`filename*=utf-8''…`, continuations) are decoded; charsets go to UTF-8 when they are in
 * {@see self::CHARSETS} (real text charsets only: an mbstring pseudo-encoding such as `html-entities`, `base64` or
 * `utf-7` is treated as unknown) and invalid bytes are scrubbed. A header without a valid `Content-Type` is
 * `text/plain` (RFC 2045 §5.2).
 *
 * Stateless: every counter lives in the call (FrankenPHP worker-safe). No exception carries message content.
 */
final readonly class RawMimeReader implements RawMimeReaderInterface
{
    /** A valid boundary (RFC 2046 §5.1.1: 1 to 70 characters, not ending with a space). */
    private const BOUNDARY = '~^[0-9A-Za-z\'()+_,\-./:=? ]{0,69}[0-9A-Za-z\'()+_,\-./:=?]$~D';

    /** One RFC 2047 encoded word. */
    private const ENCODED_WORD = '=\?[^?\s]{1,40}\?[QqBb]\?[^?\s]*\?=';

    /** Bytes searched first when a search must stop before the end of the message (doubled up to {@see self::WINDOW}). */
    private const FIRST_WINDOW = 512;

    /** Most bytes copied by one step of a search that must stop before the end of the message. */
    private const WINDOW = 1_048_576;

    /** Lines that look like a delimiter but are not one, allowed per {@see RawMimeLimits::$maxParts} part. */
    private const FALSE_DELIMITERS_PER_PART = 1000;

    /** RFC 2392 `Content-ID` characters (printable ASCII except `<`, `>`, `"` and `\`), at most 255. */
    private const CONTENT_ID = '/^[!#-;=?-\[\]-~]{1,255}$/D';

    /**
     * Text charsets converted to UTF-8 (lower-case label => mbstring name). Anything else, mbstring pseudo-encodings
     * included, is read as UTF-8 and scrubbed.
     */
    private const CHARSETS = [
        'iso-8859-1'   => 'ISO-8859-1', 'latin1' => 'ISO-8859-1', 'iso8859-1' => 'ISO-8859-1',
        'iso-8859-2'   => 'ISO-8859-2', 'iso-8859-3' => 'ISO-8859-3', 'iso-8859-4' => 'ISO-8859-4',
        'iso-8859-5'   => 'ISO-8859-5', 'iso-8859-6' => 'ISO-8859-6', 'iso-8859-7' => 'ISO-8859-7',
        'iso-8859-8'   => 'ISO-8859-8', 'iso-8859-8-i' => 'ISO-8859-8', 'iso-8859-9' => 'ISO-8859-9',
        'iso-8859-10'  => 'ISO-8859-10', 'iso-8859-13' => 'ISO-8859-13', 'iso-8859-14' => 'ISO-8859-14',
        'iso-8859-15'  => 'ISO-8859-15', 'iso-8859-16' => 'ISO-8859-16',
        'windows-1251' => 'Windows-1251', 'cp1251' => 'Windows-1251',
        'windows-1252' => 'Windows-1252', 'cp1252' => 'Windows-1252',
        'windows-1254' => 'Windows-1254', 'cp1254' => 'Windows-1254',
        'cp850'        => 'CP850', 'cp866' => 'CP866', 'ibm866' => 'CP866',
        'koi8-r'       => 'KOI8-R', 'koi8-u' => 'KOI8-U',
        'shift_jis'    => 'SJIS', 'shift-jis' => 'SJIS', 'sjis' => 'SJIS', 'windows-31j' => 'SJIS-win', 'cp932' => 'SJIS-win',
        'euc-jp'       => 'EUC-JP', 'iso-2022-jp' => 'ISO-2022-JP',
        'euc-kr'       => 'EUC-KR', 'ks_c_5601-1987' => 'UHC', 'cp949' => 'UHC', 'iso-2022-kr' => 'ISO-2022-KR',
        'big5'         => 'BIG-5', 'big-5' => 'BIG-5',
        'gb2312'       => 'EUC-CN', 'euc-cn' => 'EUC-CN', 'gbk' => 'CP936', 'cp936' => 'CP936', 'gb18030' => 'GB18030',
        'utf-16'       => 'UTF-16', 'utf-16le' => 'UTF-16LE', 'utf-16be' => 'UTF-16BE',
    ];

    /** Parameters read from one structured header. */
    private const MAX_PARAMETERS = 64;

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
        $parts  = 0;
        $budget = $this->limits->maxParts * self::FALSE_DELIMITERS_PER_PART;
        $text   = null;
        $html   = null;
        $files  = [];
        $this->walk($raw, $headers, $bodyFrom, strlen($raw), 1, $parts, $budget, $text, $html, $files);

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
    private function walk(string $raw, array $headers, int $from, int $end, int $depth, int &$parts, int &$budget, ?string &$text, ?string &$html, array &$files): void
    {
        if ($depth > $this->limits->maxDepth) {
            throw new RawMimeRejected(RawMimeRejection::TooDeep);
        }
        if (++$parts > $this->limits->maxParts) {
            throw new RawMimeRejected(RawMimeRejection::TooManyParts);
        }
        [$type, $params] = $this->parameters($this->single($headers, 'content-type') ?? '');
        if (!str_contains($type, '/')) {
            $type = 'text/plain';
        }
        if (str_starts_with($type, 'multipart/')) {
            foreach ($this->children($raw, $params['boundary'] ?? '', $from, $end, $budget) as [$start, $stop]) {
                [$childHeaders, $childFrom] = $this->headerBlock($raw, $start, $stop);
                $this->walk($raw, $childHeaders, $childFrom, $stop, $depth + 1, $parts, $budget, $text, $html, $files);
            }

            return;
        }
        $encoding                          = strtolower(trim($this->single($headers, 'content-transfer-encoding') ?? ''));
        [$disposition, $dispositionParams] = $this->parameters($this->single($headers, 'content-disposition') ?? '');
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
        $contentId = preg_match(self::CONTENT_ID, $contentId) === 1 ? $contentId : null;
        $bytes     = $this->file($raw, $from, $end - $from, $encoding);
        $files[]   = new RawMimeFile(
            AttachmentFilename::neutralise($name),
            $type,
            $bytes ?? '',
            $disposition === 'inline' || $contentId !== null,
            $contentId,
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
        // A bounded slice: quoted-printable needs at most three bytes per decoded byte, base64 4 per 3. The limit is
        // in UTF-8 bytes, so the cut comes after the conversion (on a character boundary).
        $slice   = substr($raw, $from, min($end - $from, $room * 3 + 4));
        $decoded = mb_strcut(self::utf8($this->decode($slice, $encoding), $charset), 0, $room, 'UTF-8');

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
     * found by a bounded scan; the preamble and the epilogue are dropped; more parts than the limit, or more lines that
     * only look like a delimiter than `$budget` (shared by the whole message), refuse the message.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function children(string $raw, string $boundary, int $from, int $end, int &$budget): array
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
                if (--$budget < 0) {
                    throw new RawMimeRejected(RawMimeRejection::TooManyParts);
                }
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
     * Offset of `$needle` between `$from` and `$end` (the whole needle before `$end`). When `$end` is not the end of
     * the message, the search runs in windows that start small and double (a search copies about twice the distance to
     * its hit, never a fixed large window) and never reads past `$end`.
     */
    private function find(string $raw, string $needle, int $from, int $end): int|false
    {
        $length = strlen($needle);
        if ($end === strlen($raw)) {
            return $from + $length <= $end ? strpos($raw, $needle, $from) : false;
        }
        $window = self::FIRST_WINDOW;
        while ($from + $length <= $end) {
            $span = min($window, $end - $from);
            $hit  = strpos(substr($raw, $from, $span), $needle);
            if ($hit !== false) {
                return $from + $hit;
            }
            if ($from + $span >= $end) {
                return false;
            }
            $from += $span - $length + 1;
            $window = min($window * 2, self::WINDOW);
        }

        return false;
    }

    /**
     * Unfolded name / value pairs of a header block, in order (an mbox `From ` line and lines that are no field are
     * skipped). Spaces before the colon (RFC 5322 obsolete syntax) are accepted, so `From :` is a From field too. A
     * bare CR or a NUL in a value becomes a space. Values are cut at `max_header_value_bytes`, except
     * `Authentication-Results`, kept whole up to {@see AuthenticationResults::MAX_HEADER} (a longer one is cut one byte
     * past it, so it is not believed).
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
            $name = rtrim(substr($line, 0, $colon), " \t");
            if (preg_match('/^[!-9;-~]{1,76}$/D', $name) !== 1) {
                continue;
            }
            $max       = strcasecmp($name, 'authentication-results') === 0 ? max($this->limits->maxHeaderValueBytes, AuthenticationResults::MAX_HEADER + 1) : $this->limits->maxHeaderValueBytes;
            $headers[] = [$name, substr(trim(str_replace(["\r", "\0"], ' ', substr($line, $colon + 1))), 0, $max)];
        }

        return $headers;
    }

    /**
     * The value of a field an entity may have once; more than one refuses the message.
     *
     * @param list<array{0: string, 1: string}> $headers
     */
    private function single(array $headers, string $name): ?string
    {
        $found = null;
        foreach ($headers as [$header, $value]) {
            if (strtolower($header) === $name) {
                if ($found !== null) {
                    throw new RawMimeRejected(RawMimeRejection::Ambiguous);
                }
                $found = $value;
            }
        }

        return $found;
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
     * Bytes in a declared charset as valid UTF-8: a charset of {@see self::CHARSETS} that this mbstring knows is
     * converted; any other (UTF-8, ASCII, unknown, a pseudo-encoding) is read as UTF-8; invalid bytes are scrubbed.
     */
    private static function utf8(string $bytes, string $charset): string
    {
        if ($bytes === '') {
            return '';
        }
        $encoding = self::CHARSETS[strtolower(trim($charset, " \t\"'"))] ?? null;
        if ($encoding === null || !in_array($encoding, mb_list_encodings(), true)) {
            return mb_scrub($bytes, 'UTF-8');
        }

        return mb_scrub(mb_convert_encoding($bytes, 'UTF-8', $encoding), 'UTF-8');
    }
}
