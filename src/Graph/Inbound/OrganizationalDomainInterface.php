<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound;

/**
 * The organizational domain of a domain (2.14.0, RFC 7489 §3.2): the registrable domain under a public suffix
 * (`mail.example.co.uk` → `example.co.uk`). An optional port for relaxed alignment in {@see AuthenticationResults}:
 * MailKit ships no Public Suffix List, so without an implementation alignment is strict (the same domain only).
 * Implement it with a maintained list (for example `jeremykendall/php-domain-parser`); keep it stateless or load the
 * list once (FrankenPHP worker-safe).
 */
interface OrganizationalDomainInterface
{
    /**
     * The organizational domain, lower case; null when the domain is a public suffix itself or is not under a known one.
     */
    public function organizationalDomain(string $domain): ?string;
}
