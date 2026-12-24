<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Mime;

use Nowo\MailKitBundle\Mailbox\Html\MailHtmlSanitizer;

use function strtolower;

/**
 * What {@see RawMimeReader} read from a raw message (2.14.0). Untrusted sender data throughout.
 *
 * - `headers`: the top-level header fields in order (topmost first), unfolded, values **as written** (RFC 2047 words
 *   are not decoded here: decoding before an address is parsed could turn an encoded `<` into a real one; use
 *   {@see self::decoded()} for display text such as the subject);
 * - `text` / `html`: the body parts outside attachments in UTF-8 (several parts of one kind are joined by a new line),
 *   cut at {@see RawMimeLimits::$maxTextBytes} in all; HTML is raw: sanitise it before display
 *   ({@see MailHtmlSanitizer});
 * - `files`: every other leaf part, decoded.
 */
final readonly class RawMimeMessage
{
    /**
     * @param list<array{0: string, 1: string}> $headers name / value pairs, topmost first
     * @param string $text plain-text body ('' when none)
     * @param string|null $html HTML body (null when none)
     * @param list<RawMimeFile> $files attachments, inline parts and embedded messages
     */
    public function __construct(
        public array $headers,
        public string $text,
        public ?string $html,
        public array $files,
    ) {
    }

    /**
     * Every value of a header field (any case), topmost first.
     *
     * @return list<string>
     */
    public function header(string $name): array
    {
        $name   = strtolower($name);
        $values = [];
        foreach ($this->headers as [$header, $value]) {
            if (strtolower($header) === $name) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * The first value of a header field with its RFC 2047 words decoded to UTF-8 and control characters removed
     * (display text only: never parse addresses from it); null when the field is absent.
     */
    public function decoded(string $name): ?string
    {
        $values = $this->header($name);

        return $values === [] ? null : RawMimeReader::decodeWords($values[0]);
    }
}
