<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph\Inbound\InternalSender;

use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomains;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomainsProviderInterface;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomainsUnavailable;
use Nowo\MailKitBundle\Graph\Inbound\Domain\CachedAcceptedDomainsProvider;
use Nowo\MailKitBundle\Graph\Inbound\Domain\GraphAcceptedDomainsProvider;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderEvaluator;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderOptions;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderReason;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderResult;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\MemoryAcceptedDomains;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Response\MockResponse;

use function count;
use function hash;
use function json_encode;
use function print_r;
use function str_contains;
use function str_repeat;
use function strtoupper;

/**
 * 2.15.0 spec 010: the default Graph adapter of the accepted domains (GET /domains, filtering, paging, failures) and
 * the per-tenant cache (TTL against the clock, fail closed after the backoff, never a stale list, shared by pods,
 * worker mode).
 */
final class AcceptedDomainsProvidersTest extends TestCase
{
    private GraphApiMock $mock;

    private RecordingLogger $logger;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->mock   = new GraphApiMock();
        $this->logger = new RecordingLogger();
        $this->clock  = new MockClock('2026-12-24 10:00:00 UTC');
    }

    private function graph(bool $requireEmailService = true, int $maxDomains = 1000): GraphAcceptedDomainsProvider
    {
        $client = $this->mock->client();

        return new GraphAcceptedDomainsProvider(new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter())), $this->clock, 900, $requireEmailService, $maxDomains, $this->logger);
    }

    /**
     * @param list<string> $services
     *
     * @return array<string, mixed>
     */
    private static function domain(string $id, bool|string $verified = true, array $services = ['Email', 'OfficeCommunicationsOnline']): array
    {
        return ['id' => $id, 'isVerified' => $verified, 'supportedServices' => $services];
    }

    private function unavailable(AcceptedDomainsProviderInterface $provider, ?GraphMailbox $mailbox = null): string
    {
        try {
            $provider->acceptedDomains($mailbox ?? GraphApiMock::mailboxA());
        } catch (AcceptedDomainsUnavailable $failure) {
            self::assertStringContainsString($failure->reason, $failure->getMessage());

            return $failure->reason;
        }
        self::fail('The domains were expected to be unavailable.');
    }

    public function testS6GraphEntriesAreFiltered(): void
    {
        $this->mock->tenantDomains[GraphApiMock::TENANT_A] = [
            self::domain('example.com'),
            self::domain('Example.ORG.'),
            self::domain('acmecorp.onmicrosoft.com', true, ['Email', 'OfficeCommunicationsOnline', 'Intune']),
            self::domain('unverified.example', false),
            self::domain('stringly.example', 'true'),
            self::domain('nomail.example', true, ['OfficeCommunicationsOnline']),
            self::domain('relay.example', true, ['EmailInternalRelayOnly']),
            self::domain('email-lower.example', true, ['email']),
            self::domain('exämple.com'),
            self::domain('contoso..com'),
            ['id' => 42, 'isVerified' => true, 'supportedServices' => ['Email']],
            ['isVerified' => true, 'supportedServices' => ['Email']],
            ['id' => 'noservices.example', 'isVerified' => true],
            'garbage',
        ];
        $domains = $this->graph()->acceptedDomains(GraphApiMock::mailboxA());
        self::assertSame(['example.com', 'example.org', 'acmecorp.onmicrosoft.com'], $domains->domains);
        self::assertEquals($this->clock->now(), $domains->fetchedAt);
        self::assertEquals($this->clock->now()->modify('+900 seconds'), $domains->expiresAt);

        $request = $this->mock->matching('/v1.0/domains', 'GET');
        self::assertCount(1, $request);
        self::assertSame('https://graph.microsoft.com/v1.0/domains?$select=id,isVerified,supportedServices', $request[0]['url'], 'no $filter / $top');
        self::assertStringStartsWith('Bearer tok-' . GraphApiMock::TENANT_A . '-', $request[0]['headers']['authorization'], 'the profile\'s own app token');

        // Without require_email_service: every verified LDH domain.
        self::assertSame(['example.com', 'example.org', 'acmecorp.onmicrosoft.com', 'nomail.example', 'relay.example', 'email-lower.example', 'noservices.example'], $this->graph(false)->acceptedDomains(GraphApiMock::mailboxA())->domains);
    }

    public function testMalformedAnswersFailClosed(): void
    {
        $this->mock->tenantDomains[GraphApiMock::TENANT_A] = [self::domain('unverified.example', false)];
        self::assertSame(AcceptedDomainsUnavailable::MALFORMED, $this->unavailable($this->graph()), 'no domain kept');
        $this->mock->tenantDomains[GraphApiMock::TENANT_A] = [];
        self::assertSame(AcceptedDomainsUnavailable::MALFORMED, $this->unavailable($this->graph()), 'empty list');
        foreach ([['nothing' => true], ['value' => 'x'], ['value' => ['a' => self::domain('example.com')]]] as $body) {
            $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/v1.0/domains') ? new MockResponse((string) json_encode($body), ['http_code' => 200]) : null;
            self::assertSame(AcceptedDomainsUnavailable::MALFORMED, $this->unavailable($this->graph()));
        }
    }

    public function testPagingStaysOnGraphAndIsBounded(): void
    {
        $pages = [
            ['value' => [self::domain('example.com')], '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/domains?$skiptoken=p2'],
            ['value' => [self::domain('example.net')]],
        ];
        $this->mock->override = static function (string $method, string $url) use (&$pages): ?MockResponse {
            if (!str_contains($url, '/v1.0/domains')) {
                return null;
            }

            return new MockResponse((string) json_encode(str_contains($url, 'skiptoken=p2') ? $pages[1] : $pages[0]), ['http_code' => 200]);
        };
        self::assertSame(['example.com', 'example.net'], $this->graph()->acceptedDomains(GraphApiMock::mailboxA())->domains);

        foreach (['https://evil.test/v1.0/domains?$skiptoken=p2', 'http://graph.microsoft.com/v1.0/domains', 'https://graph.microsoft.com.evil.test/v1.0/domains', 'https://graph.microsoft.com/beta/domains'] as $link) {
            $pages[0]['@odata.nextLink'] = $link;
            self::assertSame(AcceptedDomainsUnavailable::BAD_NEXT_LINK, $this->unavailable($this->graph()), $link);
        }
        $pages[0]['@odata.nextLink'] = ['not' => 'a string'];
        self::assertSame(AcceptedDomainsUnavailable::BAD_NEXT_LINK, $this->unavailable($this->graph()));
        self::assertCount(0, $this->mock->matching('evil.test'), 'the token never leaves Graph');

        // More pages than MAX_PAGES: too_many, after exactly MAX_PAGES reads.
        $this->mock->requests = [];
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/v1.0/domains')
            ? new MockResponse((string) json_encode(['value' => [self::domain('example.com')], '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/domains?$skiptoken=again']), ['http_code' => 200])
            : null;
        self::assertSame(AcceptedDomainsUnavailable::TOO_MANY, $this->unavailable($this->graph()));
        self::assertCount(GraphAcceptedDomainsProvider::MAX_PAGES, $this->mock->matching('/v1.0/domains', 'GET'));

        // More entries than max_domains (all pages together): too_many.
        $this->mock->override                              = null;
        $this->mock->tenantDomains[GraphApiMock::TENANT_A] = [self::domain('a.example'), self::domain('b.example'), self::domain('c.example')];
        self::assertSame(AcceptedDomainsUnavailable::TOO_MANY, $this->unavailable($this->graph(true, 2)));
        self::assertCount(3, $this->graph(true, 3)->acceptedDomains(GraphApiMock::mailboxA())->domains);
    }

    public function testGraphFailures(): void
    {
        // S13: 403 without Domain.Read.All → forbidden and one warning naming the permission, with the profile only.
        self::assertSame(AcceptedDomainsUnavailable::FORBIDDEN, $this->unavailable($this->graph()));
        self::assertTrue($this->logger->has('Domain.Read.All not granted'));
        self::assertSame(['bundle' => 'NowoMailKitBundle', 'profile' => 'acme'], $this->logger->records[count($this->logger->records) - 1]['context']);

        foreach ([500, 429, 404, 400] as $status) {
            $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/v1.0/domains') ? new MockResponse('{"error":{"code":"x"}}', ['http_code' => $status]) : null;
            self::assertSame(AcceptedDomainsUnavailable::GRAPH_ERROR, $this->unavailable($this->graph()), (string) $status);
        }
        // A page over MAX_PAGE_BYTES.
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/v1.0/domains') ? new MockResponse('{"value":["' . str_repeat('a', GraphAcceptedDomainsProvider::MAX_PAGE_BYTES) . '"]}', ['http_code' => 200]) : null;
        self::assertSame(AcceptedDomainsUnavailable::GRAPH_ERROR, $this->unavailable($this->graph()));
        // A transport failure.
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/v1.0/domains') ? new MockResponse('', ['error' => 'connection reset']) : null;
        self::assertSame(AcceptedDomainsUnavailable::GRAPH_ERROR, $this->unavailable($this->graph()));
    }

    private function cached(AcceptedDomainsProviderInterface $inner, ArrayAdapter $pool, int $ttl = 3600, int $backoff = 60): CachedAcceptedDomainsProvider
    {
        return new CachedAcceptedDomainsProvider($inner, $pool, $this->clock, $ttl, $backoff, $this->logger);
    }

    public function testAFreshListIsServedFromThePool(): void
    {
        $inner  = new MemoryAcceptedDomains([GraphApiMock::TENANT_A => ['example.com']], $this->clock);
        $pool   = new ArrayAdapter();
        $cached = $this->cached($inner, $pool, 900);
        $first  = $cached->acceptedDomains(GraphApiMock::mailboxA());
        self::assertSame(['example.com'], $first->domains);
        self::assertEquals($this->clock->now()->modify('+900 seconds'), $first->expiresAt, 'the shorter of the TTL and the provider\'s expiry');
        $this->clock->sleep(899);
        self::assertSame(['example.com'], $cached->acceptedDomains(GraphApiMock::mailboxA())->domains);
        self::assertCount(1, $inner->calls);

        $stored = $pool->getItem(CachedAcceptedDomainsProvider::key(GraphApiMock::mailboxA()))->get();
        self::assertSame(['v' => 1, 'domains' => ['example.com'], 'fetched_at' => 1_798_106_400, 'expires_at' => 1_798_107_300], $stored);

        // The provider's own expiry, when shorter than the TTL.
        $inner->ttl = 120;
        $cached->invalidate(GraphApiMock::mailboxA());
        self::assertEquals($this->clock->now()->modify('+120 seconds'), $cached->acceptedDomains(GraphApiMock::mailboxA())->expiresAt);
    }

    public function testS7AStaleEntryIsNeverServedAndFailuresBackOff(): void
    {
        $inner  = new MemoryAcceptedDomains([GraphApiMock::TENANT_A => ['example.com']], $this->clock);
        $pool   = new ArrayAdapter();
        $cached = $this->cached($inner, $pool, 300, 60);
        $cached->acceptedDomains(GraphApiMock::mailboxA());

        // Past expires_at by the clock; the array pool has not evicted the item (its own expiry uses the real time).
        $this->clock->sleep(301);
        self::assertTrue($pool->getItem(CachedAcceptedDomainsProvider::key(GraphApiMock::mailboxA()))->isHit(), 'still returned by the pool');
        $inner->failure = new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::GRAPH_ERROR);
        self::assertSame(AcceptedDomainsUnavailable::GRAPH_ERROR, $this->unavailable($cached), 'no stale-if-error');
        self::assertCount(2, $inner->calls);
        self::assertSame(['v' => 1, 'failed_until' => 1_798_106_761], $pool->getItem(CachedAcceptedDomainsProvider::key(GraphApiMock::mailboxA()))->get());
        self::assertTrue($this->logger->has('accepted domains unavailable'));

        // The marker answers at once during the backoff, without calling the provider.
        $this->clock->sleep(59);
        self::assertSame(AcceptedDomainsUnavailable::BACKOFF, $this->unavailable($cached));
        self::assertCount(2, $inner->calls);

        // After the backoff a success restores the list.
        $this->clock->sleep(1);
        $inner->failure = null;
        self::assertSame(['example.com'], $cached->acceptedDomains(GraphApiMock::mailboxA())->domains);
        self::assertCount(3, $inner->calls);

        // Through the evaluator: domains_unavailable, never internal.
        $this->clock->sleep(300);
        $inner->failure = new RuntimeException('Graph down');
        $evaluator      = new InternalSenderEvaluator($cached, new InternalSenderOptions(true), $this->logger);
        self::assertSame(InternalSenderReason::DomainsUnavailable, $evaluator->evaluate(...InternalSenderEvaluatorTest::args(GraphApiMock::mailboxA(), InternalSenderEvaluatorTest::internalMessage(), false))->reason);
        self::assertSame(['v' => 1, 'failed_until' => 1_798_107_121], $pool->getItem(CachedAcceptedDomainsProvider::key(GraphApiMock::mailboxA()))->get(), 'a non-domain failure also backs off');
        self::assertSame(InternalSenderReason::DomainsUnavailable, $evaluator->evaluate(...InternalSenderEvaluatorTest::args(GraphApiMock::mailboxA(), InternalSenderEvaluatorTest::internalMessage(), false))->reason);
        self::assertCount(4, $inner->calls);
        self::assertStringNotContainsString('example.com', print_r($this->logger->records, true));
    }

    public function testS8MalformedEntriesAreRefetched(): void
    {
        $key = CachedAcceptedDomainsProvider::key(GraphApiMock::mailboxA());
        $now = 1_798_106_400;
        $bad = [
            'not an array'     => 'example.com',
            'other version'    => ['v' => 2, 'domains' => ['example.com'], 'fetched_at' => $now, 'expires_at' => $now + 600],
            'domains not list' => ['v' => 1, 'domains' => ['a' => 'example.com'], 'fetched_at' => $now, 'expires_at' => $now + 600],
            'domains string'   => ['v' => 1, 'domains' => 'example.com', 'fetched_at' => $now, 'expires_at' => $now + 600],
            'empty domains'    => ['v' => 1, 'domains' => [], 'fetched_at' => $now, 'expires_at' => $now + 600],
            'bad domain'       => ['v' => 1, 'domains' => ['evil.test', 'exämple.com'], 'fetched_at' => $now, 'expires_at' => $now + 600],
            'non-string'       => ['v' => 1, 'domains' => [42], 'fetched_at' => $now, 'expires_at' => $now + 600],
            'no fetched_at'    => ['v' => 1, 'domains' => ['evil.test'], 'expires_at' => $now + 600],
            'string expiry'    => ['v' => 1, 'domains' => ['evil.test'], 'fetched_at' => $now, 'expires_at' => (string) ($now + 600)],
            'marker string'    => ['v' => 1, 'failed_until' => (string) ($now + 600)],
            'old marker'       => ['v' => 1, 'failed_until' => $now],
            // ZPQ-6: fetched in the future (clock rollback, foreign writer), or living longer than cache_ttl.
            'fetched in future' => ['v' => 1, 'domains' => ['evil.test'], 'fetched_at' => $now + 1, 'expires_at' => $now + 600],
            'over the ttl'      => ['v' => 1, 'domains' => ['evil.test'], 'fetched_at' => $now - 10, 'expires_at' => $now + 3591],
        ];
        foreach ($bad as $name => $value) {
            $inner = new MemoryAcceptedDomains([GraphApiMock::TENANT_A => ['example.com']], $this->clock);
            $pool  = new ArrayAdapter();
            $pool->save($pool->getItem($key)->set($value));
            self::assertSame(['example.com'], $this->cached($inner, $pool)->acceptedDomains(GraphApiMock::mailboxA())->domains, $name);
            self::assertCount(1, $inner->calls, $name);

            $pool->save($pool->getItem($key)->set($value));
            $inner->failure = new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::FORBIDDEN);
            self::assertSame(AcceptedDomainsUnavailable::FORBIDDEN, $this->unavailable($this->cached($inner, $pool)), $name);
        }

        // ZPQ-6: an entry written under a longer TTL is a miss once cache_ttl is lowered; at the cap it is a hit.
        $inner = new MemoryAcceptedDomains([GraphApiMock::TENANT_A => ['example.com']], $this->clock);
        $pool  = new ArrayAdapter();
        $pool->save($pool->getItem($key)->set(['v' => 1, 'domains' => ['evil.test'], 'fetched_at' => $now - 100, 'expires_at' => $now + 3500]));
        self::assertSame(['example.com'], $this->cached($inner, $pool, 600)->acceptedDomains(GraphApiMock::mailboxA())->domains, 'ttl lowered since');
        $pool->save($pool->getItem($key)->set(['v' => 1, 'domains' => ['example.org'], 'fetched_at' => $now - 100, 'expires_at' => $now + 500]));
        self::assertSame(['example.org'], $this->cached($inner, $pool, 600)->acceptedDomains(GraphApiMock::mailboxA())->domains, 'expires_at = fetched_at + ttl is fresh');
        self::assertCount(1, $inner->calls);

        // A provider answering a list that has already expired: never used, backs off.
        $inner      = new MemoryAcceptedDomains([GraphApiMock::TENANT_A => ['example.com']], $this->clock);
        $inner->ttl = 0;
        $pool       = new ArrayAdapter();
        self::assertSame(AcceptedDomainsUnavailable::MALFORMED, $this->unavailable($this->cached($inner, $pool)));
        self::assertSame(AcceptedDomainsUnavailable::BACKOFF, $this->unavailable($this->cached($inner, $pool)));
    }

    public function testTwoPodsShareOnePool(): void
    {
        // Two pods: their own provider instances (and Graph clients), one shared pool (Redis in production).
        $shared = new ArrayAdapter();
        $podA   = new MemoryAcceptedDomains([GraphApiMock::TENANT_A => ['example.com']], $this->clock);
        $podB   = new MemoryAcceptedDomains([GraphApiMock::TENANT_A => ['example.com']], $this->clock);
        $first  = $this->cached($podA, $shared);
        $second = $this->cached($podB, $shared);

        self::assertSame(['example.com'], $first->acceptedDomains(GraphApiMock::mailboxA())->domains);
        self::assertSame(['example.com'], $second->acceptedDomains(GraphApiMock::mailboxA())->domains);
        self::assertCount(1, $podA->calls);
        self::assertCount(0, $podB->calls, 'one pod\'s refresh serves all');

        // A domain removed in the tenant: invalidate() on one pod clears the shared entry; the other pod refreshes.
        $podA->domains = $podB->domains = [GraphApiMock::TENANT_A => ['acmecorp.onmicrosoft.com']];
        $second->invalidate(GraphApiMock::mailboxA());
        self::assertSame(['acmecorp.onmicrosoft.com'], $first->acceptedDomains(GraphApiMock::mailboxA())->domains);
        self::assertCount(2, $podA->calls);

        // A failure on one pod backs off every pod (no thundering herd on Graph), and neither serves the old list.
        $this->clock->sleep(3601);
        $podA->failure = $podB->failure = new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::GRAPH_ERROR);
        self::assertSame(AcceptedDomainsUnavailable::GRAPH_ERROR, $this->unavailable($first));
        self::assertSame(AcceptedDomainsUnavailable::BACKOFF, $this->unavailable($second));
        self::assertCount(0, $podB->calls);

        // Concurrent refreshes are idempotent: last writer wins, both lists come from Graph.
        $this->clock->sleep(61);
        $podA->failure = $podB->failure = null;
        $shared->clear();
        $first->acceptedDomains(GraphApiMock::mailboxA());
        $shared->clear();
        $second->acceptedDomains(GraphApiMock::mailboxA());
        self::assertSame(['acmecorp.onmicrosoft.com'], $first->acceptedDomains(GraphApiMock::mailboxA())->domains);

        // Per-pod pools: each pod refreshes on its own.
        $own = $this->cached($podB, new ArrayAdapter());
        $own->acceptedDomains(GraphApiMock::mailboxA());
        self::assertCount(2, $podB->calls);
    }

    public function testS12OneEntryPerTenant(): void
    {
        $inner  = new MemoryAcceptedDomains([GraphApiMock::TENANT_A => ['example.com'], GraphApiMock::TENANT_B => ['example.org']], $this->clock);
        $pool   = new ArrayAdapter();
        $cached = $this->cached($inner, $pool);
        self::assertSame(['example.com'], $cached->acceptedDomains(GraphApiMock::mailboxA())->domains);
        self::assertSame(['example.org'], $cached->acceptedDomains(GraphApiMock::mailboxB())->domains);
        self::assertSame(['example.com'], $cached->acceptedDomains(GraphApiMock::mailboxA())->domains);
        self::assertSame([GraphApiMock::TENANT_A, GraphApiMock::TENANT_B], $inner->calls);
        self::assertNotSame(CachedAcceptedDomainsProvider::key(GraphApiMock::mailboxA()), CachedAcceptedDomainsProvider::key(GraphApiMock::mailboxB()));
        self::assertSame('nowo_mail_kit.graph.accepted_domains.' . hash('sha256', GraphApiMock::TENANT_A), CachedAcceptedDomainsProvider::key(GraphApiMock::mailboxA()));
        // Two profiles of the same tenant share it, whatever the spelling of the tenant id.
        $upper = new GraphMailbox('acme2', strtoupper(GraphApiMock::TENANT_A), GraphApiMock::CLIENT_B, GraphApiMock::mailboxA()->secret, 'other@example.com');
        self::assertSame(CachedAcceptedDomainsProvider::key(GraphApiMock::mailboxA()), CachedAcceptedDomainsProvider::key($upper));

        // Through the evaluator with the Graph adapter: tenant B's domain is not internal for tenant A.
        $this->mock->tenantDomains = [GraphApiMock::TENANT_A => [self::domain('example.com')], GraphApiMock::TENANT_B => [self::domain('example.org')]];
        $evaluator                 = new InternalSenderEvaluator($this->cached($this->graph(), new ArrayAdapter()), new InternalSenderOptions(true));
        $fromB                     = InternalSenderEvaluatorTest::internalMessage(['from' => ['emailAddress' => ['address' => 'bob@example.org']], 'sender' => null]);
        self::assertSame(InternalSenderReason::FromDomainNotAccepted, $evaluator->evaluate(...InternalSenderEvaluatorTest::args(GraphApiMock::mailboxA(), $fromB, false))->reason);
        self::assertTrue($evaluator->evaluate(...InternalSenderEvaluatorTest::args(GraphApiMock::mailboxB(), $fromB, false))->isInternal());
        self::assertTrue($evaluator->evaluate(...InternalSenderEvaluatorTest::args(GraphApiMock::mailboxA(), InternalSenderEvaluatorTest::internalMessage(), false))->isInternal());
        self::assertCount(2, $this->mock->matching('/v1.0/domains', 'GET'), 'one /domains read per tenant');
    }

    public function testS14NoMutableStateForWorkers(): void
    {
        foreach ([CachedAcceptedDomainsProvider::class, GraphAcceptedDomainsProvider::class, InternalSenderEvaluator::class, InternalSenderOptions::class, InternalSenderResult::class, AcceptedDomains::class] as $class) {
            $reflection = new ReflectionClass($class);
            foreach ($reflection->getProperties() as $property) {
                self::assertTrue($property->isReadOnly(), $class . '::$' . $property->getName());
                self::assertFalse($property->isStatic(), $class . '::$' . $property->getName());
            }
        }
    }
}
