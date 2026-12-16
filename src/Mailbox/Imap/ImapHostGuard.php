<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap;

use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFailure;
use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookup;
use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookupInterface;
use Nowo\OutboundUrlGuardBundle\Network\PrivateNetworkTarget;

use function array_map;
use function array_unique;
use function array_values;
use function in_array;
use function is_array;
use function is_string;
use function rtrim;
use function str_contains;
use function strtolower;
use function trim;

use const DNS_A;
use const DNS_AAAA;

/**
 * SSRF guard of an IMAP server address (2.12.0), with the rules of nowo-tech/outbound-url-guard-bundle (the same as
 * the mailer DSN host guard): the host comes from the host's settings, so an administrator must never be able to point
 * MailKit (and the mailbox credentials) at an internal service.
 *
 * Order: unparsable host → refused; cloud metadata (name or address) → always refused; explicitly allowed host or
 * `allow_private` → accepted whatever its address; localhost / `*.local` / `*.internal` / single-label names and
 * private or reserved addresses → refused; a name that resolves to no address → unresolvable; a name with **any**
 * private or reserved address → refused.
 *
 * DNS rebinding: the name is resolved **once** here and the connection is made to the returned address (the TLS
 * certificate is still checked against the host name), so a second, different DNS answer is never used.
 */
final readonly class ImapHostGuard
{
    /** @var list<string> */
    private array $allowedHosts;

    /**
     * @param list<string> $allowedHosts hosts accepted even when private (exact, case-insensitive); env-only setting
     * @param bool $allowPrivate accept private / loopback / link-local servers (cloud metadata stays refused); env-only
     */
    public function __construct(
        array $allowedHosts = [],
        private bool $allowPrivate = false,
        private HostnameDnsLookupInterface $dns = new HostnameDnsLookup(),
    ) {
        $this->allowedHosts = array_values(array_map(static fn (string $host): string => strtolower(rtrim(trim($host, '[] '), '.')), $allowedHosts));
    }

    /**
     * The checked address to connect to.
     *
     * @throws ImapFailure {@see ImapFailure::HOST_NOT_ALLOWED} or {@see ImapFailure::HOST_UNRESOLVABLE}
     */
    public function resolve(string $host): string
    {
        $ascii = PrivateNetworkTarget::asciiHost(trim($host, '[] '));
        $ascii = $ascii === null ? '' : rtrim($ascii, '.');
        $ip    = $ascii !== '' ? PrivateNetworkTarget::canonicalIp($ascii) : null;
        if ($ascii === '' || ($ip === null && !PrivateNetworkTarget::isValidHostName($ascii))) {
            throw new ImapFailure(ImapFailure::HOST_NOT_ALLOWED, 'host check');
        }
        if (PrivateNetworkTarget::isCloudMetadataHost($ascii) || ($ip !== null && PrivateNetworkTarget::isCloudMetadataIp($ip))) {
            throw new ImapFailure(ImapFailure::HOST_NOT_ALLOWED, 'host check');
        }
        $trusted = $this->allowPrivate || in_array($ascii, $this->allowedHosts, true);
        if ($ip !== null) {
            if (!$trusted && PrivateNetworkTarget::isBlockedIp($ip)) {
                throw new ImapFailure(ImapFailure::HOST_NOT_ALLOWED, 'host check');
            }

            return $ip;
        }
        // CA I2 of the DSN guard: a single-label name ("mailserver") is an internal name.
        if (!$trusted && (PrivateNetworkTarget::isBlockedHostName($ascii) || !str_contains($ascii, '.'))) {
            throw new ImapFailure(ImapFailure::HOST_NOT_ALLOWED, 'host check');
        }
        $addresses = $this->lookup($ascii);
        if ($addresses === []) {
            throw new ImapFailure(ImapFailure::HOST_UNRESOLVABLE, 'host check');
        }
        foreach ($addresses as $address) {
            if (PrivateNetworkTarget::isCloudMetadataIp($address) || (!$trusted && PrivateNetworkTarget::isBlockedIp($address))) {
                throw new ImapFailure(ImapFailure::HOST_NOT_ALLOWED, 'host check');
            }
        }

        return $addresses[0];
    }

    /**
     * Valid A and AAAA addresses of a host name (gethostbynamel fallback), through the bounded lookup.
     *
     * @return list<string>
     */
    private function lookup(string $host): array
    {
        $addresses = [];
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $field) {
            $records = $this->dns->dnsGetRecord($host, $type);
            foreach (is_array($records) ? $records : [] as $record) {
                if (is_array($record) && is_string($record[$field] ?? null)) {
                    $addresses[] = $record[$field];
                }
            }
        }
        if ($addresses === []) {
            $fallback = $this->dns->hostByNameL($host);
            foreach (is_array($fallback) ? $fallback : [] as $address) {
                if (is_string($address)) {
                    $addresses[] = $address;
                }
            }
        }
        $valid = [];
        foreach ($addresses as $address) {
            $canonical = PrivateNetworkTarget::canonicalIp($address);
            if ($canonical !== null) {
                $valid[] = $canonical;
            }
        }

        return array_values(array_unique($valid));
    }
}
