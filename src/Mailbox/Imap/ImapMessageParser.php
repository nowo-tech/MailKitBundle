<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap;

use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFailure;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeAborted;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeResult;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeRunnerInterface;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeUnavailable;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\InProcessMimeRunner;
use Nowo\MailKitBundle\Mailbox\Value\BoundReason;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;
use Webklex\PHPIMAP\Attachment;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Message;

use function array_slice;
use function count;
use function explode;
use function iconv_mime_decode;
use function in_array;
use function ini_get;
use function intdiv;
use function is_string;
use function max;
use function mb_check_encoding;
use function min;
use function preg_match;
use function preg_replace;
use function str_contains;
use function str_replace;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function substr_count;
use function trim;

use const ICONV_MIME_DECODE_CONTINUE_ON_ERROR;

/**
 * Parses a raw RFC 5322 message (2.12.0). The header section is read here (unfolded, bounded); the MIME body tree
 * (transfer encodings, charsets, nested multiparts, attachments) is decoded by `webklex/php-imap`'s offline parser.
 * A body the library cannot parse leaves the message with its headers only. Pure function of its input.
 *
 * Audit ZLD-H-1: the library strips the header lines of every MIME part with a loop that copies the rest of the part
 * per line (quadratic on a part without a blank line), splits on boundaries anywhere and recurses into any part whose
 * header names a boundary. Before the library sees a message, {@see mimeBounded()} replays that split in linear time
 * on offsets and refuses deep nesting, many parts, long part headers and a long top-level header: such a message keeps
 * its headers only and is flagged {@see ImapParsedMessage::$bounded} false (delivered like an oversized one, so it is
 * acknowledged and never redelivered for ever).
 *
 * @internal
 */
final readonly class ImapMessageParser
{
    /** Most header fields read. */
    public const MAX_HEADERS = 1000;

    /** Longest header value kept (longer ones are dropped). */
    public const MAX_HEADER_BYTES = 65_536;

    /** Most addresses read from one header. */
    public const MAX_ADDRESSES = 500;

    /** Most attachments read from one message. */
    public const MAX_ATTACHMENTS = 100;

    /** Largest top-level header section handed to the MIME library. */
    public const MAX_MIME_HEADER_BYTES = 262_144;

    /** Most header lines of one MIME part (each costs the library a copy of the rest of the part). */
    public const MAX_PART_HEADER_LINES = 100;

    /** Largest header block of one MIME part. */
    public const MAX_PART_HEADER_BYTES = 65_536;

    /** Most MIME parts (all levels). */
    public const MAX_MIME_PARTS = 500;

    /** Deepest multipart nesting. */
    public const MAX_MIME_DEPTH = 8;

    /** Longest unfolded header field (a name and its continuation lines) in any header block given to the library. */
    public const MAX_HEADER_FIELD_BYTES = 16_384;

    /**
     * Bytes the nested multiparts may add up to beyond the message size: the library keeps about three copies of a
     * part per nesting level, so the segments it splits again (any part naming a boundary, at any depth) may not sum to
     * more than the message plus this slack (one full-size wrapper and small inner alternatives pass; repeated full-size
     * nesting does not).
     */
    public const MIME_NESTED_SLACK = 1_048_576;

    /** Default largest message given to the MIME library (`imap.max_parse_bytes`). */
    public const DEFAULT_MAX_PARSE_BYTES = 10_485_760;

    /**
     * Most "address words" in the address fields of all header blocks (audit ZLD-v2-H-1, ZLD-v3-H-1): the library
     * splits every address list and matches every address with a pattern whose cost grows with each space-separated
     * word of the display name (about 0.3 ms each). Every line of an address field is charged 1 plus its commas,
     * spaces and tabs.
     */
    public const MAX_ADDRESS_WORDS = 4000;

    /** Most bytes of all part header blocks together (the top-level header has its own bound). */
    public const MAX_PART_HEADERS_TOTAL_BYTES = 262_144;

    /** The parse cap is lowered to `memory_limit` divided by this (the library holds several copies of a message). */
    public const MEMORY_LIMIT_DIVISOR = 16;

    /** Header fields the library decodes as address lists (names lower-cased, `-` read as `_`). */
    private const ADDRESS_FIELDS = ['from', 'to', 'cc', 'bcc', 'reply_to', 'sender', 'return_path', 'envelope_from', 'envelope_to', 'delivered_to'];

    /** The library's boundary rule (its default `options.boundary`), applied to the raw header block. */
    private const BOUNDARY = '/boundary=(.*?(?=;)|(.*))/i';

    /** Largest message given to the MIME library: the configured cap, lowered to what `memory_limit` allows. */
    public int $effectiveMaxParseBytes;

    /**
     * @param ImapMimeRunnerInterface|null $runner runs the library's MIME parse (default: in this process; the bundle
     *                                             wires {@see Mime\IsolatedMimeRunner}, a child process with CPU and
     *                                             memory limits, unless `imap.parse_isolation` is off)
     * @param int $maxParseBytes largest message given to the MIME parser (`imap.max_parse_bytes`, counted after the
     *                           library's LF to CRLF conversion); a larger one keeps its headers only and is flagged
     *                           unbounded. Lowered to `memory_limit` / {@see MEMORY_LIMIT_DIVISOR} (logged once, when
     *                           the parser is built)
     * @param string|null $memoryLimit the `memory_limit` setting (null: read from the PHP configuration)
     */
    public function __construct(
        private ?ImapMimeRunnerInterface $runner = null,
        int $maxParseBytes = self::DEFAULT_MAX_PARSE_BYTES,
        private ?LoggerInterface $logger = null,
        ?string $memoryLimit = null,
    ) {
        $limit = self::bytes($memoryLimit ?? ini_get('memory_limit'));
        $cap   = $limit > 0 ? intdiv($limit, self::MEMORY_LIMIT_DIVISOR) : $maxParseBytes;
        if ($cap < $maxParseBytes) {
            $this->logger?->warning('MailKit IMAP: imap.max_parse_bytes lowered to fit memory_limit.', ['configured' => $maxParseBytes, 'effective' => $cap]);
        }
        $this->effectiveMaxParseBytes = min($maxParseBytes, $cap);
    }

    /**
     * A `memory_limit` value in bytes (`-1`: 0 = unlimited).
     */
    public static function bytes(string $setting): int
    {
        if (preg_match('/^\s*(-?\d+)\s*([kmg]?)\s*$/i', $setting, $match) !== 1 || (int) $match[1] <= 0) {
            return 0;
        }

        return (int) $match[1] * match (strtolower($match[2])) {
            'k'     => 1024,
            'm'     => 1_048_576,
            'g'     => 1_073_741_824,
            default => 1,
        };
    }

    /**
     * Headers and, when `$withBody`, bodies and attachments.
     *
     * @throws ImapFailure the isolated parse could not run (the machine, not the message: retried later)
     */
    public function parse(string $raw, bool $withBody = true): ImapParsedMessage
    {
        $end = strpos($raw, "\r\n\r\n");
        $end = $end === false ? strpos($raw, "\n\n") : $end;
        // The header section is cut at MAX_MIME_HEADER_BYTES before it is read: a larger one keeps the fields of its
        // first MAX_MIME_HEADER_BYTES and the message is handled like an oversized one (bounded false).
        $within  = ($end === false ? strlen($raw) : $end) <= self::MAX_MIME_HEADER_BYTES;
        $headers = self::headers($end === false ? $raw : substr($raw, 0, $end));
        if (!$withBody || $end === false || !$within) {
            return new ImapParsedMessage($headers, null, null, [], $within, $within ? null : BoundReason::HeadersTooLarge);
        }
        // Counted as the library holds it: a message without CRLF has every LF doubled first.
        $size  = str_contains($raw, "\r\n") ? strlen($raw) : strlen($raw) + substr_count($raw, "\n");
        $bound = $size > $this->effectiveMaxParseBytes ? BoundReason::ParseTooLarge : self::mimeBound($raw);
        if ($bound instanceof BoundReason) {
            return new ImapParsedMessage($headers, null, null, [], false, $bound);
        }

        try {
            $result = ($this->runner ?? new InProcessMimeRunner())->run($raw);
        } catch (ImapMimeAborted $aborted) {
            // Over the CPU time or memory of the isolated parse, or it crashed: like an oversized message. Every stop is
            // logged with its reason (audit ZLD-v5-M-1): a body is never dropped silently.
            $this->logger?->warning(match ($aborted->reason) {
                // Under the cap, so the child's memory_limit is too low for this message (audit ZLD-v4-M-1).
                ImapMimeAborted::MEMORY => 'MailKit IMAP: the isolated MIME parse ran out of memory on a message under imap.max_parse_bytes; it keeps its headers only.',
                ImapMimeAborted::TIME   => 'MailKit IMAP: the isolated MIME parse exceeded imap.parse_timeout; the message keeps its headers only.',
                default                 => 'MailKit IMAP: the isolated MIME parse crashed; the message keeps its headers only.',
            }, ['reason' => $aborted->reason, 'bytes' => $size]);

            return new ImapParsedMessage($headers, null, null, [], false, match ($aborted->reason) {
                ImapMimeAborted::MEMORY => BoundReason::ParseMemory,
                ImapMimeAborted::TIME   => BoundReason::ParseTimeout,
                default                 => BoundReason::ParseCrashed,
            });
        } catch (ImapMimeUnavailable $unavailable) {
            // Audit ZLD-v4-L-2: not the message's doing; the operation fails as transient and is retried.
            $this->logger?->warning('MailKit IMAP: the isolated MIME parse could not run; the message is retried.', ['reason' => ImapFailure::PARSE_UNAVAILABLE, 'detail' => $unavailable->getMessage()]);

            throw new ImapFailure(ImapFailure::PARSE_UNAVAILABLE, 'parse');
        }
        if (!$result instanceof ImapMimeResult) {
            // The library could not read the body: the message keeps its headers and raw source.
            return new ImapParsedMessage($headers, null, null, []);
        }

        return new ImapParsedMessage($headers, $result->text, $result->html, $result->attachments);
    }

    /**
     * The library's MIME parse of a whole message (what a runner executes, in this process or a child): bodies as
     * valid UTF-8 and at most {@see MAX_ATTACHMENTS} attachments.
     *
     * @throws Throwable the library could not read the message
     */
    public static function library(string $raw): ImapMimeResult
    {
        // A malformed Date header must not cost the body: the library falls back instead of throwing.
        $message     = Message::fromString($raw, Config::make(['options' => ['fallback_date' => '1970-01-01 00:00:00']]));
        $text        = $message->hasTextBody() ? $message->getTextBody() : null;
        $html        = $message->hasHTMLBody() ? $message->getHTMLBody() : null;
        $attachments = [];
        foreach ($message->getAttachments() as $attachment) {
            if (count($attachments) >= self::MAX_ATTACHMENTS) {
                break;
            }
            if ($attachment instanceof Attachment) {
                $attachments[] = self::attachment($attachment);
            }
        }

        return new ImapMimeResult(self::utf8($text), self::utf8($html), $attachments);
    }

    /**
     * True when the MIME library may parse the message: its split (CRLF normalisation, header / body, boundaries found
     * anywhere, the per-part header strip, recursion into any part header naming a boundary) is replayed on offsets in
     * linear time and stays within {@see MAX_MIME_HEADER_BYTES}, {@see MAX_PART_HEADER_LINES},
     * {@see MAX_PART_HEADER_BYTES}, {@see MAX_MIME_PARTS}, {@see MAX_MIME_DEPTH}, {@see MAX_HEADER_FIELD_BYTES} and the
     * nested byte budget ({@see MIME_NESTED_SLACK}: audit ZLD-v-H-1, the memory half).
     */
    public static function mimeBounded(string $raw): bool
    {
        return !self::mimeBound($raw) instanceof BoundReason;
    }

    /**
     * The first bound of {@see mimeBounded()} the message breaks (2.15.0), or null when the MIME library may parse it.
     */
    public static function mimeBound(string $raw): ?BoundReason
    {
        $blob   = str_contains($raw, "\r\n") ? $raw : str_replace("\n", "\r\n", $raw);
        $header = strpos($blob, "\r\n\r\n");
        $header = $header === false ? 0 : $header;
        $budget = [0, strlen($blob) + self::MIME_NESTED_SLACK, self::MAX_PART_HEADERS_TOTAL_BYTES, self::MAX_ADDRESS_WORDS];
        if ($header > self::MAX_MIME_HEADER_BYTES) {
            return BoundReason::HeadersTooLarge;
        }
        $fields = self::fieldsBound($blob, 0, $header, $budget);
        if ($fields instanceof BoundReason) {
            return $fields;
        }
        $boundary = self::boundary(substr($blob, 0, $header));

        return $boundary === null ? null : self::partsBound($blob, $boundary, $header + 4, strlen($blob), 1, $budget);
    }

    /**
     * Unfolded header values by lower-cased name, topmost first (bounded: only the first
     * {@see MAX_MIME_HEADER_BYTES} of the section, whole lines only, and at most {@see MAX_HEADERS} lines are read).
     *
     * @return array<string, list<string>>
     */
    public static function headers(string $section): array
    {
        if (strlen($section) > self::MAX_MIME_HEADER_BYTES) {
            $section = substr($section, 0, self::MAX_MIME_HEADER_BYTES);
            $section = substr($section, 0, (int) strrpos($section, "\n"));
        }
        $unfolded = (string) preg_replace('/\r?\n[ \t]+/', ' ', $section);
        $lines    = explode("\n", $unfolded, self::MAX_HEADERS + 1);
        if (count($lines) > self::MAX_HEADERS) {
            $lines = array_slice($lines, 0, self::MAX_HEADERS); // the unread rest
        }
        $headers = [];
        $count   = 0;
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0 || ++$count > self::MAX_HEADERS) {
                continue;
            }
            $name  = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));
            if (preg_match('/^[!-9;-~]{1,128}\z/', $name) === 1 && strlen($value) <= self::MAX_HEADER_BYTES) {
                $headers[$name][] = $value;
            }
        }

        return $headers;
    }

    /**
     * Decodes RFC 2047 encoded words of a header value to UTF-8 (undecodable parts are kept as they are).
     */
    public static function decode(string $value): string
    {
        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        return self::utf8(is_string($decoded) ? $decoded : $value) ?? '';
    }

    /**
     * The addresses of an address-list header value (`Name <a@b>`, `a@b`, groups, comments), display names decoded.
     *
     * @return list<array{address: string, name: string|null}>
     */
    public static function addresses(?string $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        $parts   = [];
        $current = '';
        $quoted  = false;
        $angle   = 0;
        $comment = 0;
        $length  = strlen($value);
        for ($i = 0; $i < $length; ++$i) {
            $char = $value[$i];
            if ($quoted) {
                $current .= $char;
                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $value[++$i];
                } elseif ($char === '"') {
                    $quoted = false;
                }

                continue;
            }
            if ($char === '(') {
                ++$comment;

                continue;
            }
            if ($comment > 0) {
                $comment -= $char === ')' ? 1 : 0;

                continue;
            }
            if ($char === '"') {
                $quoted = true;
            } elseif ($char === '<') {
                ++$angle;
            } elseif ($char === '>' && $angle > 0) {
                --$angle;
            } elseif ($angle === 0 && ($char === ',' || $char === ';')) {
                $parts[] = $current;
                $current = '';

                continue;
            } elseif ($angle === 0 && $char === ':') {
                // A group name ("Team: a@b, c@d;"): dropped.
                $current = '';

                continue;
            }
            $current .= $char;
        }
        $parts[] = $current;

        $addresses = [];
        foreach ($parts as $part) {
            $address = self::address($part);
            if ($address !== null) {
                $addresses[] = $address;
            }
        }

        return array_slice($addresses, 0, self::MAX_ADDRESSES);
    }

    /**
     * One `Name <a@b>` or `a@b`, or null.
     *
     * @return array{address: string, name: string|null}|null
     */
    private static function address(string $part): ?array
    {
        $part = trim($part);
        $open = strrpos($part, '<');
        $name = null;
        if ($open !== false) {
            $close   = strpos($part, '>', $open);
            $address = trim(substr($part, $open + 1, $close === false ? null : $close - $open - 1));
            $label   = trim(substr($part, 0, $open));
            if (strlen($label) >= 2 && $label[0] === '"' && $label[strlen($label) - 1] === '"') {
                $label = (string) preg_replace('/\\\\(.)/', '$1', substr($label, 1, -1));
            }
            $label = trim(self::decode($label));
            $name  = $label !== '' ? $label : null;
        } else {
            $address = $part;
        }
        if ($address === '' || strlen($address) > 320 || !str_contains($address, '@') || preg_match('/[\s<>(),;:"\\\\\x00-\x1F\x7F]/', $address) === 1) {
            return null;
        }

        return ['address' => $address, 'name' => $name];
    }

    private static function attachment(Attachment $attachment): ImapParsedAttachment
    {
        $type        = strtolower(trim((string) $attachment->getContentType()));
        $type        = trim(explode(';', $type)[0]);
        $attributes  = $attachment->getAttributes();
        $cid         = $attributes['content_id'] ?? null;
        $contentId   = is_string($cid) || $cid instanceof Stringable ? trim((string) $cid, '<> ') : null;
        $disposition = strtolower(trim((string) $attachment->getDisposition()));
        $name        = $attachment->getName();

        return new ImapParsedAttachment(
            is_string($name) && $name !== '' ? self::decode($name) : null,
            $type,
            $disposition === 'inline' || ($disposition === '' && $contentId !== null && $contentId !== ''),
            $contentId !== null && $contentId !== '' ? $contentId : null,
            (string) $attachment->getContent(),
        );
    }

    /**
     * The segments between the boundary markers of `[$start, $end)` (the library's `explode`), each checked.
     *
     * @param array{0: int, 1: int, 2: int, 3: int} $budget parts seen so far, nested segment bytes left, part header bytes left, addresses left
     */
    private static function partsBound(string $blob, string $boundary, int $start, int $end, int $depth, array &$budget): ?BoundReason
    {
        if ($depth > self::MAX_MIME_DEPTH || $start > $end) {
            return $start > $end ? null : BoundReason::TooDeep;
        }
        $marker  = '--' . $boundary;
        $markers = substr_count($blob, $marker, $start, $end - $start);
        if ($markers >= self::MAX_MIME_PARTS - $budget[0]) {
            return BoundReason::TooManyParts;
        }
        $from = $start;
        for ($i = 0; $i <= $markers; ++$i) {
            $at    = $i < $markers ? strpos($blob, $marker, $from) : false;
            $stop  = $at === false ? $end : $at;
            $bound = self::partBound($blob, $from, $stop, $depth, $budget);
            if ($bound instanceof BoundReason) {
                return $bound;
            }
            $from = $stop + strlen($marker);
        }

        return null;
    }

    /**
     * One segment as the library reads it: two characters skipped, header lines stripped up to the first empty line
     * (all of them without one), then the same split again when the header names a boundary.
     *
     * @param array{0: int, 1: int, 2: int, 3: int} $budget parts seen so far, nested segment bytes left, part header bytes left, addresses left
     */
    private static function partBound(string $blob, int $start, int $end, int $depth, array &$budget): ?BoundReason
    {
        $start += 2;
        $length = $end - $start;
        if ($length <= 0 || ($length === 2 && (substr($blob, $start, 2) === '--' || substr($blob, $start, 2) === "\r\n"))) {
            return null;
        }
        if (++$budget[0] > self::MAX_MIME_PARTS) {
            return BoundReason::TooManyParts;
        }
        if (substr($blob, $start, 2) === "\r\n") {
            $split = $start;
        } else {
            // The empty line is looked for in a window: a header block longer than it is refused below anyway.
            $blank = strpos(substr($blob, $start, min($length, self::MAX_PART_HEADER_BYTES + 4)), "\r\n\r\n");
            if ($blank !== false) {
                $split = $start + $blank + 2;
            } else {
                // No empty line: the library strips every line (each a copy of the rest).
                $lines = substr_count($blob, "\r\n", $start, $length);
                if ($lines > self::MAX_PART_HEADER_LINES) {
                    return BoundReason::PartHeadersTooLarge;
                }
                $split = $start;
                for ($i = 0; $i < $lines; ++$i) {
                    $split = (int) strpos($blob, "\r\n", $split) + 2;
                }
            }
        }
        $budget[2] -= $split - $start;
        if ($split - $start > self::MAX_PART_HEADER_BYTES || $budget[2] < 0 || substr_count($blob, "\r\n", $start, $split - $start) > self::MAX_PART_HEADER_LINES) {
            return BoundReason::PartHeadersTooLarge;
        }
        $fields = self::fieldsBound($blob, $start, $split, $budget);
        if ($fields instanceof BoundReason) {
            return $fields;
        }
        $boundary = self::boundary(substr($blob, $start, $split - $start));
        if ($boundary === null) {
            return null;
        }
        // The library drops the last two characters of the part body before splitting it again; every such segment is
        // copied again at the next level, so their sizes are budgeted.
        $stop = max($split, $end - 2);
        $budget[1] -= $stop - $split;

        return $budget[1] < 0 ? BoundReason::NestingTooLarge : self::partsBound($blob, $boundary, $split, $stop, $depth + 1, $budget);
    }

    /**
     * True when no unfolded header field of `[$start, $end)` (a line and its continuation lines) is longer than
     * {@see MAX_HEADER_FIELD_BYTES} (the library splits and decodes each field) and the address fields keep the
     * message within {@see MAX_ADDRESS_WORDS}. Every block given here ends at a line break (or is empty), so no search
     * runs past it. Fields are delimited as the library does: a line starting with any whitespace (space, tab, `\v`,
     * `\f`, `\r`, `\n`) continues the previous one, and the name runs up to the first colon wherever it is.
     *
     * @param array{0: int, 1: int, 2: int, 3: int} $budget parts seen so far, nested segment bytes left, part header bytes left, address words left
     */
    private static function fieldsBound(string $blob, int $start, int $end, array &$budget): ?BoundReason
    {
        $field   = 0;
        $address = false;
        while ($start < $end) {
            $eol    = strpos($blob, "\r\n", $start);
            $stop   = $eol === false || $eol > $end ? $end : $eol;
            $length = $stop - $start;
            if ($length > self::MAX_HEADER_FIELD_BYTES) {
                return BoundReason::HeaderFieldTooLarge;
            }
            if ($length > 0 && str_contains(" \t\x0B\f\r\n", $blob[$start])) {
                $field += $length;
            } else {
                $field   = $length;
                $line    = substr($blob, $start, $length);
                $colon   = strpos($line, ':');
                $name    = $colon === false || $colon === 0 ? '' : str_replace('-', '_', strtolower(trim(substr($line, 0, $colon))));
                $address = in_array($name, self::ADDRESS_FIELDS, true);
            }
            if ($address && $length > 0) {
                $budget[3] -= 1 + substr_count($blob, ',', $start, $length) + substr_count($blob, ' ', $start, $length) + substr_count($blob, "\t", $start, $length);
            }
            if ($field > self::MAX_HEADER_FIELD_BYTES) {
                return BoundReason::HeaderFieldTooLarge;
            }
            if ($budget[3] < 0) {
                return BoundReason::TooManyAddresses;
            }
            $start = $stop + 2;
        }

        return null;
    }

    /**
     * The boundary the library reads from a raw header block, or null.
     */
    private static function boundary(string $header): ?string
    {
        if (preg_match(self::BOUNDARY, $header, $match) !== 1) {
            return null;
        }

        return str_replace(['"', '\r', '\n', "\n", "\r", ';', '\s'], '', $match[1]);
    }

    /**
     * A string that is valid UTF-8, or null.
     */
    private static function utf8(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_check_encoding($value, 'UTF-8') ? $value : (string) preg_replace('/[\x80-\xFF]/', '?', $value);
    }
}
