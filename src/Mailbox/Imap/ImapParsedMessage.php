<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap;

/**
 * A message parsed by {@see ImapMessageParser} (2.12.0): raw header values by lower-cased name (topmost first), the
 * decoded text and HTML bodies (UTF-8, not sanitised yet) and the attachment parts.
 *
 * @internal
 */
final readonly class ImapParsedMessage
{
    /**
     * @param array<string, list<string>> $headers unfolded raw values (encoded words not decoded)
     * @param list<ImapParsedAttachment> $attachments
     * @param bool $bounded false when the MIME structure exceeded the parser's bounds: the body was not parsed (the
     *                      message is handled like an oversized one)
     */
    public function __construct(
        public array $headers,
        public ?string $text,
        public ?string $html,
        public array $attachments,
        public bool $bounded = true,
    ) {
    }

    /**
     * The first value of a header, or null.
     */
    public function header(string $name): ?string
    {
        return $this->headers[$name][0] ?? null;
    }
}
