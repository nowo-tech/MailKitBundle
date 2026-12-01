<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Value;

use Nowo\MailKitBundle\Mailbox\Port\MailboxTrackingPolicyInterface;

/**
 * One delegated-mailbox message the host tracking policy is asked about (2.11.0,
 * {@see MailboxTrackingPolicyInterface}). Only a message with an HTML body and exactly
 * one recipient (To + Cc + Bcc) whose template id matches no never-track pattern reaches the policy.
 *
 * Plain PHP value object (no Doctrine, Symfony or HTTP types).
 */
final readonly class MailboxTrackingCandidate
{
    /**
     * @param MailboxId $mailbox the sending mailbox (the host resolves its owner and tenant)
     * @param string $recipient the only recipient address, lower-cased
     * @param string|null $templateId `OutgoingMailboxMail::$templateId` as the host set it (checked for length and control
     *                                characters only; it already matched no never-track pattern)
     * @param OnBehalfOf|null $onBehalfOf the writer, when the host gave one
     */
    public function __construct(
        public MailboxId $mailbox,
        public OutgoingKind $kind,
        public string $recipient,
        public ?string $templateId = null,
        public ?OnBehalfOf $onBehalfOf = null,
    ) {
    }
}
