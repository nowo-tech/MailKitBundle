<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound;

/**
 * Host-agnostic sender authentication verdict of an inbound message (2.14.0,
 * {@see AuthenticationResults::fromTrusted()}). A coarse spam / spoofing signal for a policy decision — never a user
 * authentication.
 */
enum SenderVerdict: string
{
    /** DMARC passed for the From domain, or an SPF / DKIM pass aligned with it. */
    case Pass = 'pass';

    /** DMARC failed, or SPF / DKIM passed only for domains not aligned with the From domain, or failed. */
    case Fail = 'fail';

    /** No trusted result: nothing to believe either way. */
    case None = 'none';
}
