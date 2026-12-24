<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

use function array_keys;
use function in_array;
use function is_string;
use function preg_match;
use function str_ends_with;
use function strlen;
use function strtolower;
use function substr;

/**
 * The accepted domains of one tenant (2.15.0), with when they were read and until when they may be used.
 *
 * {@see self::contains()} is an exact match after normalisation: a listed `contoso.com` does not cover
 * `mail.contoso.com`, and a listed subdomain does not cover its parent.
 */
final class AcceptedDomains
{
    /** An ASCII LDH domain name of at least two labels of at most 63 characters (lower case, no trailing dot). */
    public const LDH_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/';

    /** Longest domain name. */
    public const MAX_LENGTH = 253;

    /** @var list<string> distinct normalised domains */
    public readonly array $domains;

    /**
     * @param list<string> $domains lower-case ASCII LDH, no trailing dot (normalised and deduplicated here)
     * @param DateTimeImmutable $fetchedAt when the list was read
     * @param DateTimeImmutable $expiresAt until when it may be used
     *
     * @throws InvalidArgumentException for a value that is not an ASCII LDH domain name
     */
    public function __construct(
        array $domains,
        public readonly DateTimeImmutable $fetchedAt,
        public readonly DateTimeImmutable $expiresAt,
    ) {
        $kept = [];
        foreach ($domains as $domain) {
            $normalized = is_string($domain) ? self::normalize($domain) : null;
            if ($normalized === null) {
                throw new InvalidArgumentException('An accepted domain must be an ASCII LDH domain name.');
            }
            $kept[$normalized] = true;
        }
        $this->domains = array_keys($kept);
    }

    /**
     * True when the domain, normalised, is exactly one of the list (no suffix or parent match).
     */
    public function contains(string $domain): bool
    {
        $normalized = self::normalize($domain);

        return $normalized !== null && in_array($normalized, $this->domains, true);
    }

    /**
     * A domain lower-cased with one trailing dot removed when it is an ASCII LDH name of at least two labels (at most
     * {@see MAX_LENGTH} characters); null otherwise (non-ASCII, IDN in Unicode, empty labels, leading or trailing
     * hyphens, a single label).
     */
    public static function normalize(string $domain): ?string
    {
        $domain = strtolower($domain);
        if (str_ends_with($domain, '.')) {
            $domain = substr($domain, 0, -1);
        }

        return strlen($domain) <= self::MAX_LENGTH && preg_match(self::LDH_PATTERN, $domain) === 1 ? $domain : null;
    }
}
