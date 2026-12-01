<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Infrastructure\Tracking;

use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Tracking\EmailTrackingPersonalDataInterface;
use Nowo\MailKitBundle\Tracking\Store\TrackingStore;

/**
 * Decorator of {@see EmailTrackingPersonalDataInterface} (2.11.0, audit ZFX-V-L2; registered with
 * `mailboxes.tracking_policy`): erasing a recipient's tracking rows also deletes the tracked links of those sends
 * (`mail_kit_mailbox_send_link`).
 *
 * Order: the recipient's send ids are read from the tracking store, their links are deleted, then the inner port
 * erases the tracking rows. The tracking store and the mailbox store may use different connections, so the two deletes
 * are not one transaction: a failure of either is rethrown. When the link delete fails, nothing else was erased and
 * running the erasure again finishes it, as long as the recipient's tracking rows remain. Once they are gone, a retry
 * finds no send id (2.11.1, audit ZGA-I2): links left behind — recorded by a concurrent send after the link delete, or
 * whose tracking rows were removed another way — are only removed by the tracked-link retention purge
 * (`nowo:mail-kit:mailbox:purge`, `tracking.retention`) or by `disconnect()`. Stateless (worker mode).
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
