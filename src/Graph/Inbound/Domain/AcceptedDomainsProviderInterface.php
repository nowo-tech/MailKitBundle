<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound\Domain;

use Nowo\MailKitBundle\Graph\GraphMailbox;

/**
 * Port (2.15.0): the accepted (verified e-mail) domains of a Graph mailbox profile's tenant. The bundle wraps every
 * implementation in {@see CachedAcceptedDomainsProvider}; the default one is {@see GraphAcceptedDomainsProvider}.
 */
interface AcceptedDomainsProviderInterface
{
    /**
     * The tenant's accepted domains, fresh: an implementation never returns a stale list.
     *
     * @throws AcceptedDomainsUnavailable when the list cannot be read (the verdict then fails closed)
     */
    public function acceptedDomains(GraphMailbox $mailbox): AcceptedDomains;
}
