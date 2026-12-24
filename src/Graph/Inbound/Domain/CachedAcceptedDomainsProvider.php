<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound\Domain;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_is_list;
use function hash;
use function is_array;
use function is_int;
use function max;
use function min;
use function strtolower;

/**
 * Per-tenant PSR-6 cache in front of an {@see AcceptedDomainsProviderInterface} (2.15.0). The bundle always wraps the
 * configured provider with it.
 *
 * - Key `nowo_mail_kit.graph.accepted_domains.` + sha256 of the lower-cased tenant id: one entry per tenant, never per
 *   request or message; profiles of different tenants never share one.
 * - Value `{v: 1, domains, fetched_at, expires_at}`. Freshness is decided by the stored `expires_at` against the
 *   clock, so a pool that does not evict still never serves a stale list (the item also expires after the TTL).
 * - Fresh: used. Missing, expired or malformed (wrong version, not a list, a bad domain): refreshed synchronously.
 *   Refresh OK: saved and used. Refresh failed: a `{v: 1, failed_until}` marker is saved for the backoff and
 *   {@see AcceptedDomainsUnavailable} is thrown. **No stale-if-error**: the previous list is never served.
 * - During the backoff the marker answers at once (`backoff`), without calling the inner provider.
 * - Multi-pod: with a shared pool one pod's refresh serves all; concurrent refreshes are idempotent (last writer
 *   wins), no lock. Whoever can write the pool can add a domain: use a dedicated pool.
 *
 * No state of its own (FrankenPHP worker mode): the clock and the pool are the only sources of time and state.
 */
final class CachedAcceptedDomainsProvider implements AcceptedDomainsProviderInterface
{
    /** Prefix of the cache keys. */
    public const KEY_PREFIX = 'nowo_mail_kit.graph.accepted_domains.';

    /** Version of the stored value. */
    public const VERSION = 1;

    /**
     * @param int $ttlSeconds longest use of a list
     * @param int $failureBackoffSeconds no new refresh during this window after a failure (still fail closed)
     */
    public function __construct(
        private readonly AcceptedDomainsProviderInterface $inner,
        private readonly CacheItemPoolInterface $pool,
        private readonly ClockInterface $clock,
        private readonly int $ttlSeconds = 3600,
        private readonly int $failureBackoffSeconds = 60,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * The cache key of a mailbox profile's tenant.
     */
    public static function key(GraphMailbox $mailbox): string
    {
        return self::KEY_PREFIX . hash('sha256', strtolower($mailbox->tenantId));
    }

    /**
     * {@inheritDoc}
     */
    public function acceptedDomains(GraphMailbox $mailbox): AcceptedDomains
    {
        $now  = $this->clock->now();
        $item = $this->pool->getItem(self::key($mailbox));
        if ($item->isHit()) {
            $value = $item->get();
            if (is_array($value) && ($value['v'] ?? null) === self::VERSION && is_int($value['failed_until'] ?? null) && $now->getTimestamp() < $value['failed_until']) {
                throw new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::BACKOFF);
            }
            $fresh = $this->fresh($value, $now);
            if ($fresh instanceof AcceptedDomains) {
                return $fresh;
            }
        }

        try {
            $domains = $this->inner->acceptedDomains($mailbox);
            $expires = min($domains->expiresAt->getTimestamp(), $now->getTimestamp() + $this->ttlSeconds);
            if ($expires <= $now->getTimestamp()) {
                throw new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::MALFORMED);
            }
        } catch (Throwable $failure) {
            $reason = $failure instanceof AcceptedDomainsUnavailable ? $failure->reason : AcceptedDomainsUnavailable::GRAPH_ERROR;
            $item->set(['v' => self::VERSION, 'failed_until' => $now->getTimestamp() + $this->failureBackoffSeconds]);
            $item->expiresAfter($this->failureBackoffSeconds);
            $this->pool->save($item);
            $this->logger?->warning('Microsoft Graph accepted domains unavailable; internal-sender verdicts fail closed until the next refresh.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'reason' => $reason, 'error' => $failure::class]);

            throw $failure instanceof AcceptedDomainsUnavailable ? $failure : new AcceptedDomainsUnavailable($reason);
        }

        $item->set(['v' => self::VERSION, 'domains' => $domains->domains, 'fetched_at' => $now->getTimestamp(), 'expires_at' => $expires]);
        $item->expiresAfter(max(1, $expires - $now->getTimestamp()));
        $this->pool->save($item);

        return new AcceptedDomains($domains->domains, $now, (new DateTimeImmutable())->setTimestamp($expires));
    }

    /**
     * Clears the tenant's entry (list or failure marker) in the pool, for every pod sharing it.
     */
    public function invalidate(GraphMailbox $mailbox): void
    {
        $this->pool->deleteItem(self::key($mailbox));
    }

    /**
     * The stored list when its shape is valid and it has not expired, else null. An entry fetched in the future (clock
     * rollback, foreign writer) or living longer than `cache_ttl` after its fetch (a TTL lowered since, a foreign
     * writer) is a miss (audit ZPQ-6).
     */
    private function fresh(mixed $value, DateTimeImmutable $now): ?AcceptedDomains
    {
        if (!is_array($value) || ($value['v'] ?? null) !== self::VERSION
            || !is_int($value['fetched_at'] ?? null) || !is_int($value['expires_at'] ?? null)
            || !is_array($value['domains'] ?? null) || !array_is_list($value['domains']) || $value['domains'] === []
            || $now->getTimestamp() >= $value['expires_at']
            || $value['fetched_at'] > $now->getTimestamp()
            || $value['expires_at'] > $value['fetched_at'] + $this->ttlSeconds
        ) {
            return null;
        }

        try {
            return new AcceptedDomains($value['domains'], (new DateTimeImmutable())->setTimestamp($value['fetched_at']), (new DateTimeImmutable())->setTimestamp($value['expires_at']));
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
