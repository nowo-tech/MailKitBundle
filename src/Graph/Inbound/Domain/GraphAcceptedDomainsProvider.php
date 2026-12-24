<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound\Domain;

use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

use function array_is_list;
use function count;
use function in_array;
use function is_array;
use function is_string;

/**
 * Default {@see AcceptedDomainsProviderInterface} (2.15.0): `GET /v1.0/domains?$select=id,isVerified,supportedServices`
 * with the profile's own app-only credential (application permission `Domain.Read.All`).
 *
 * - No `$filter` / `$top` (a documented known issue on `/domains`): the list is filtered here. A domain is kept when
 *   `isVerified` is exactly `true`, its `id` is an ASCII LDH name and, with `$requireEmailService`, its
 *   `supportedServices` contains `Email` (`EmailInternalRelayOnly` alone does not count).
 * - Paging through `@odata.nextLink`, on Graph only ({@see GraphApiClient::callUrl()}; another host is
 *   `bad_next_link`), at most {@see MAX_PAGES} pages of at most {@see MAX_PAGE_BYTES} each; more than `$maxDomains`
 *   entries is `too_many`. No domain kept is `malformed` (a tenant always has its `*.onmicrosoft.com`).
 * - 403 is `forbidden` (logged as a warning; behind {@see CachedAcceptedDomainsProvider} that is once per backoff
 *   window); every other Graph failure is `graph_error`.
 *
 * Stateless (FrankenPHP worker mode); logs carry the profile and a reason code only.
 */
final class GraphAcceptedDomainsProvider implements AcceptedDomainsProviderInterface
{
    /** Path of the first page. */
    public const PATH = '/domains?$select=id,isVerified,supportedServices';

    /** Most pages read. */
    public const MAX_PAGES = 10;

    /** Largest page read. */
    public const MAX_PAGE_BYTES = 1_048_576;

    /**
     * @param int $ttlSeconds how long a list read now may be used
     * @param bool $requireEmailService keep only domains whose `supportedServices` contains `Email`
     * @param int $maxDomains most entries read (all pages together)
     */
    public function __construct(
        private readonly GraphApiClient $api,
        private readonly ClockInterface $clock,
        private readonly int $ttlSeconds = 3600,
        private readonly bool $requireEmailService = true,
        private readonly int $maxDomains = 1000,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function acceptedDomains(GraphMailbox $mailbox): AcceptedDomains
    {
        $domains = [];
        $entries = 0;
        $next    = null;
        for ($page = 0; $page < self::MAX_PAGES; ++$page) {
            $data  = $this->page($mailbox, $next);
            $value = $data['value'] ?? null;
            if (!is_array($value) || !array_is_list($value)) {
                throw new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::MALFORMED);
            }
            $entries += count($value);
            if ($entries > $this->maxDomains) {
                throw new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::TOO_MANY);
            }
            foreach ($value as $entry) {
                $domain = $this->domain($entry);
                if ($domain !== null) {
                    $domains[] = $domain;
                }
            }
            $next = $data['@odata.nextLink'] ?? null;
            if ($next === null) {
                if ($domains === []) {
                    throw new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::MALFORMED);
                }
                $now = $this->clock->now();

                return new AcceptedDomains($domains, $now, $now->modify('+' . $this->ttlSeconds . ' seconds'));
            }
            if (!is_string($next)) {
                throw new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::BAD_NEXT_LINK);
            }
        }

        throw new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::TOO_MANY);
    }

    /**
     * One page: the first one by path, the next ones by their Graph link.
     *
     * @return array<mixed>
     */
    private function page(GraphMailbox $mailbox, ?string $next): array
    {
        try {
            return $next === null
                ? $this->api->call($mailbox, 'GET', self::PATH, [], [200], 'list domains', self::MAX_PAGE_BYTES)
                : $this->api->callUrl($mailbox, 'GET', $next, [], [200], 'list domains', self::MAX_PAGE_BYTES);
        } catch (GraphException $exception) {
            $reason = match (true) {
                $exception->reason === GraphException::REASON_UNTRUSTED_URL => AcceptedDomainsUnavailable::BAD_NEXT_LINK,
                $exception->status === 403                                  => AcceptedDomainsUnavailable::FORBIDDEN,
                default                                                     => AcceptedDomainsUnavailable::GRAPH_ERROR,
            };
            if ($reason === AcceptedDomainsUnavailable::FORBIDDEN) {
                $this->logger?->warning('Microsoft Graph accepted domains refused: Domain.Read.All not granted; internal-sender verdicts fail closed.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile]);
            }

            throw new AcceptedDomainsUnavailable($reason);
        }
    }

    /**
     * The normalised id of a kept entry, or null.
     */
    private function domain(mixed $entry): ?string
    {
        if (!is_array($entry) || ($entry['isVerified'] ?? null) !== true || !is_string($entry['id'] ?? null)) {
            return null;
        }
        if ($this->requireEmailService) {
            $services = $entry['supportedServices'] ?? null;
            if (!is_array($services) || !in_array('Email', $services, true)) {
                return null;
            }
        }

        return AcceptedDomains::normalize($entry['id']);
    }
}
