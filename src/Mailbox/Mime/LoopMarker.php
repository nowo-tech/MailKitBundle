<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Mime;

use function strtolower;
use function trim;

/**
 * How a host recognises its own mail coming back (2.14.0): the header its outgoing notifications carry and the domain
 * of their Message-ID (and of its reply addresses, where no person sends from). Either may be empty (rule off).
 */
final readonly class LoopMarker
{
    /** Lower-case header name ('' = no marker header). */
    public string $header;

    /** Lower-case domain without dots or `@` around it ('' = no own-domain rules). */
    public string $domain;

    /**
     * @param string $header the marker header your notifications carry (e.g. `X-Beacon-Loop`)
     * @param string $domain the domain of your own Message-IDs and reply addresses
     */
    public function __construct(string $header = '', string $domain = '')
    {
        $this->header = strtolower(trim($header));
        $this->domain = strtolower(trim($domain, " \t.@"));
    }
}
