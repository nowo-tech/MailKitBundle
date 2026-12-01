<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Infrastructure\Tracking;

use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Tracking\EmailTrackingPersonalDataInterface;
use Nowo\MailKitBundle\Tracking\Store\TrackingStore;

/**
 * Decorator of {@see EmailTrackingPersonalDataInterface} (2.11.0, audit ZFX-V-L2; registered with
 * `mailboxes.tracking_policy`): erasing a recipient's tracking rows also deletes the tracked links of those sends
 * (`mail_kit_mailbox_send_link`). The tracking store and the mailbox store may use different connections: the two
 * deletes are not one transaction; a failure of the second is rethrown, and running the erasure again finishes it (the
 * links are found through the send ids read first, so read them again by erasing again only while rows remain; the
 * retention purge removes what is left). Stateless (worker mode).
 *
 * @internal
 */
final readonly class LinkErasingTrackingPersonalData implements EmailTrackingPersonalDataInterface
{
    /**
     * Wires the decorator.
     */
    public function __construct(
        private EmailTrackingPersonalDataInterface $inner,
        private TrackingStore $tracking,
        private MailboxStore $mailboxes,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function eraseRecipient(string $recipientId): int
    {
        $sendIds = $this->tracking->sendIdsOfRecipient($recipientId);
        $this->mailboxes->forgetTrackedLinks($sendIds);

        return $this->inner->eraseRecipient($recipientId);
    }

    /**
     * {@inheritDoc}
     */
    public function exportRecipient(string $recipientId): array
    {
        return $this->inner->exportRecipient($recipientId);
    }
}
