<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Port;

use Nowo\MailKitBundle\Mailbox\Value\MailboxTrackingCandidate;
use Nowo\MailKitBundle\Tracking\TrackingDecision;

/**
 * Host port (2.11.0, `nowo_mail_kit.mailboxes.tracking_policy`; needs `tracking.enabled`): decides whether one message
 * sent through a delegated mailbox gets MailKit's open pixel and / or link rewriting. Without it no mailbox send is ever
 * tracked (the privacy-safe default).
 *
 * Called once per send attempt, after the idempotency key is claimed and before the message reaches the provider.
 * Answer {@see TrackingDecision::none()} for anything that must not be tracked (consent withdrawn, security or billing
 * templates, tracking switched off for the organisation); {@see TrackingDecision::track()} with the host recipient id
 * and tenant stores one row in `mail_kit_tracking_send` (erased / exported by recipient id like Mailer sends). An
 * exception counts as {@see TrackingDecision::none()} (logged). Keep no per-recipient state (FrankenPHP worker mode).
 */
interface MailboxTrackingPolicyInterface
{
    /**
     * Track this message, or not.
     */
    public function decide(MailboxTrackingCandidate $candidate): TrackingDecision;
}
