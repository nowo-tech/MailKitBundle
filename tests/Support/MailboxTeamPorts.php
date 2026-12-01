<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support;

use Nowo\MailKitBundle\Mailbox\Port\MailboxSignatureProviderInterface;
use Nowo\MailKitBundle\Mailbox\Port\MailboxTrackingPolicyInterface;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxTrackingCandidate;
use Nowo\MailKitBundle\Mailbox\Value\OnBehalfOf;
use Nowo\MailKitBundle\Tracking\TrackingDecision;

use function count;

/**
 * Host ports of a team-reply host (2.11.0): tracks every candidate for a host contact id derived from the address and
 * signs with the writer's name. Stateless apart from the call counter the tests read.
 */
final class MailboxTeamPorts implements MailboxTrackingPolicyInterface, MailboxSignatureProviderInterface
{
    /** @var list<string> recipients asked about */
    public array $asked = [];

    public function decide(MailboxTrackingCandidate $candidate): TrackingDecision
    {
        $this->asked[] = $candidate->recipient;

        return TrackingDecision::track('contact-' . count($this->asked), $candidate->mailbox->value);
    }

    public function signatureFor(MailboxId $mailbox, OnBehalfOf $writer): ?string
    {
        return $writer->name === 'Anonymous' ? null : $writer->name . ' (' . $mailbox->value . ')';
    }
}
