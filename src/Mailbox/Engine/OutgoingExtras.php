<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Engine;

use Symfony\Component\Mime\Header\UnstructuredHeader;

use function preg_match;

/**
 * What the sender adds to a message on its way to the provider (2.11.0): the final HTML of a tracked send (already
 * sanitised by MailKit, links rewritten, open pixel appended: the gateway must not sanitise it again, which would drop
 * the pixel) and the header naming the writer (`mailboxes.send.on_behalf_header`). Immutable.
 *
 * @internal
 */
final readonly class OutgoingExtras
{
    /** Accepted header name: `X-` and 1 to 64 letters, digits or dashes. */
    public const HEADER_PATTERN = '/^X-[A-Za-z0-9-]{1,64}\z/';

    /**
     * @param string|null $html final HTML (sanitised, tracked), or null to let the gateway sanitise the host's HTML
     * @param string|null $headerName header naming the writer (matches {@see self::HEADER_PATTERN}), or null
     * @param string|null $headerValue its value (the writer's display name, validated by `OnBehalfOf`)
     */
    public function __construct(
        public ?string $html = null,
        public ?string $headerName = null,
        public ?string $headerValue = null,
    ) {
    }

    /**
     * The writer header, when one is set: name and value encoded for a header line (RFC 2047 for non-ASCII), or null.
     *
     * @return array{name: string, value: string}|null
     */
    public function header(): ?array
    {
        if ($this->headerName === null || $this->headerValue === null || preg_match(self::HEADER_PATTERN, $this->headerName) !== 1) {
            return null;
        }

        return ['name' => $this->headerName, 'value' => (new UnstructuredHeader($this->headerName, $this->headerValue))->getBodyAsString()];
    }
}
