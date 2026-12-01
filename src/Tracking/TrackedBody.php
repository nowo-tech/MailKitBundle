<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tracking;

/**
 * The tracked bodies of a delegated-mailbox message and its send id (2.11.0, internal result of
 * {@see EmailTracker::trackHtml()}).
 *
 * @internal
 */
final readonly class TrackedBody
{
    /**
     * @param string $sendId tracking send id (32 hexadecimal characters)
     * @param string $html HTML with rewritten links and / or the open pixel
     * @param string|null $text text with the same tracking URLs, or null to keep the host's text
     * @param array<string, string> $links tracked URL => original URL (audit ZFX-M2: restored on the sent copy)
     */
    public function __construct(
        public string $sendId,
        public string $html,
        public ?string $text,
        public array $links = [],
    ) {
    }
}
