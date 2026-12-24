<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound\Domain;

use RuntimeException;

/**
 * The accepted domains could not be read (2.15.0): the internal-sender verdict fails closed
 * (`domains_unavailable`). Carries a fixed reason code only — never a domain, an address or a Graph body.
 */
final class AcceptedDomainsUnavailable extends RuntimeException
{
    /** Graph failed (transport, 5xx, throttling, a token failure, an answer over its size cap). */
    public const GRAPH_ERROR = 'graph_error';

    /** Graph answered 403: `Domain.Read.All` is not granted. */
    public const FORBIDDEN = 'forbidden';

    /** The answer, or a stored entry, is not a usable list (no domain kept, wrong shape, already expired). */
    public const MALFORMED = 'malformed';

    /** More than `max_domains` entries or pages. */
    public const TOO_MANY = 'too_many';

    /** An `@odata.nextLink` outside Graph. */
    public const BAD_NEXT_LINK = 'bad_next_link';

    /** A refresh failed less than `failure_backoff` seconds ago: no new attempt yet. */
    public const BACKOFF = 'backoff';

    /**
     * @param string $reason one of the constants
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The accepted domains of the Microsoft Graph tenant are unavailable (' . $reason . ').');
    }
}
