<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound;

/**
 * The internal-sender verdict of a Graph inbound message (2.15.0, {@see InternalSenderEvaluator}): did Exchange Online
 * of the mailbox's own tenant authenticate the message as internal, with a From domain that is one of the tenant's
 * verified e-mail domains? A separate signal from {@see SenderVerdict}: never a DMARC pass, never a user
 * authentication.
 */
enum InternalSenderVerdict: string
{
    /** Every row of the decision table passed (see {@see InternalSenderEvaluator}). */
    case Internal = 'internal';

    /** Not internal, or not evaluated: the reason is in {@see InternalSenderResult::$reason}. */
    case None = 'none';
}
