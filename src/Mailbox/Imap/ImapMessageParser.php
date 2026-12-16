<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap;

use Closure;
use Stringable;
use Throwable;
use Webklex\PHPIMAP\Attachment;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Message;

use function array_slice;
use function count;
use function explode;
use function iconv_mime_decode;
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

    /** The library's boundary rule (its default `options.boundary`), applied to the raw header block. */
    private const BOUNDARY = '/boundary=(.*?(?=;)|(.*))/i';

    /**
     * @param (Closure(string): Message)|null $mime MIME parser of a whole message (default: the library's offline parser)
     */
    public function __construct(private ?Closure $mime = null)
    {
    }

    /**
     * Headers and, when `$withBody`, bodies and attachments.
     */
    public function parse(string $raw, bool $withBody = true): ImapParsedMessage
    {
        $end     = strpos($raw, "\r\n\r\n");
        $end     = $end === false ? strpos($raw, "\n\n") : $end;
        $section = $end === false ? $raw : substr($raw, 0, $end);
        $headers = self::headers($section);
        if (!$withBody || $end === false) {
            return new ImapParsedMessage($headers, null, null, []);
        }
        if (!$this->mime instanceof Closure && !self::mimeBounded($raw)) {
            return new ImapParsedMessage($headers, null, null, [], false);
        }

        try {
            // A malformed Date header must not cost the body: the library falls back instead of throwing.
            $message     = $this->mime instanceof Closure ? ($this->mime)($raw) : Message::fromString($raw, Config::make(['options' => ['fallback_date' => '1970-01-01 00:00:00']]));
            $text        = $message->hasTextBody() ? $message->getTextBody() : null;
            $html        = $message->hasHTMLBody() ? $message->getHTMLBody() : null;
            $attachments = [];
            foreach ($message->getAttachments() as $attachment) {
                if (count($attachments) >= self::MAX_ATTACHMENTS) {
                    break;
                }
                if ($attachment instanceof Attachment) {
                    $attachments[] = $this->attachment($attachment);
                }
            }
        } catch (Throwable) {
            return new ImapParsedMessage($headers, null, null, []);
        }

        return new ImapParsedMessage($headers, self::utf8($text), self::utf8($html), $attachments);
    }

    /**
     * True when the MIME library may parse the message: its split (CRLF normalisation, header / body, boundaries found
     * anywhere, the per-part header strip, recursion into any part header naming a boundary) is replayed on offsets in
     * linear time and stays within {@see MAX_MIME_HEADER_BYTES}, {@see MAX_PART_HEADER_LINES},
     * {@see MAX_PART_HEADER_BYTES}, {@see MAX_MIME_PARTS} and {@see MAX_MIME_DEPTH}.
     */
    public static function mimeBounded(string $raw): bool
    {
        $blob   = str_contains($raw, "\r\n") ? $raw : str_replace("\n", "\r\n", $raw);
        $header = strpos($blob, "\r\n\r\n");
        $header = $header === false ? 0 : $header;
        if ($header > self::MAX_MIME_HEADER_BYTES) {
            return false;
        }
        $boundary = self::boundary(substr($blob, 0, $header));
        $parts    = 0;

        return $boundary === null || self::partsBounded($blob, $boundary, $header + 4, strlen($blob), 1, $parts);
    }

    /**
     * Unfolded header values by lower-cased name, topmost first (bounded).
     *
     * @return array<string, list<string>>
     */
    public static function headers(string $section): array
    {
        $unfolded = (string) preg_replace('/\r?\n[ \t]+/', ' ', $section);
        $headers  = [];
        $count    = 0;
        foreach (explode("\n", $unfolded) as $line) {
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

    private function attachment(Attachment $attachment): ImapParsedAttachment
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
     */
    private static function partsBounded(string $blob, string $boundary, int $start, int $end, int $depth, int &$parts): bool
    {
        if ($depth > self::MAX_MIME_DEPTH || $start > $end) {
            return $start > $end;
        }
        $marker  = '--' . $boundary;
        $markers = substr_count($blob, $marker, $start, $end - $start);
        if ($markers >= self::MAX_MIME_PARTS - $parts) {
            return false;
        }
        $from = $start;
        for ($i = 0; $i <= $markers; ++$i) {
            $at   = $i < $markers ? strpos($blob, $marker, $from) : false;
            $stop = $at === false ? $end : $at;
            if (!self::partBounded($blob, $from, $stop, $depth, $parts)) {
                return false;
            }
            $from = $stop + strlen($marker);
        }

        return true;
    }

    /**
     * One segment as the library reads it: two characters skipped, header lines stripped up to the first empty line
     * (all of them without one), then the same split again when the header names a boundary.
     */
    private static function partBounded(string $blob, int $start, int $end, int $depth, int &$parts): bool
    {
        $start += 2;
        $length = $end - $start;
        if ($length <= 0 || ($length === 2 && (substr($blob, $start, 2) === '--' || substr($blob, $start, 2) === "\r\n"))) {
            return true;
        }
        if (++$parts > self::MAX_MIME_PARTS) {
            return false;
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
                    return false;
                }
                $split = $start;
                for ($i = 0; $i < $lines; ++$i) {
                    $split = (int) strpos($blob, "\r\n", $split) + 2;
                }
            }
        }
        if ($split - $start > self::MAX_PART_HEADER_BYTES || substr_count($blob, "\r\n", $start, $split - $start) > self::MAX_PART_HEADER_LINES) {
            return false;
        }
        $boundary = self::boundary(substr($blob, $start, $split - $start));

        // The library drops the last two characters of the part body before splitting it again.
        return $boundary === null || self::partsBounded($blob, $boundary, $split, max($split, $end - 2), $depth + 1, $parts);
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
