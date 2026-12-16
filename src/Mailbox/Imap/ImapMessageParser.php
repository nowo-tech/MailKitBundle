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
use function mb_check_encoding;
use function preg_match;
use function preg_replace;
use function str_contains;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

use const ICONV_MIME_DECODE_CONTINUE_ON_ERROR;

/**
 * Parses a raw RFC 5322 message (2.12.0). The header section is read here (unfolded, bounded); the MIME body tree
 * (transfer encodings, charsets, nested multiparts, attachments) is decoded by `webklex/php-imap`'s offline parser.
 * A body the library cannot parse leaves the message with its headers only. Pure function of its input.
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
