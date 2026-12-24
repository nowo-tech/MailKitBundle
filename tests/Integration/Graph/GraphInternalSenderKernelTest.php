<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Graph;

use Nowo\MailKitBundle\Graph\Inbound\ConfiguredInboundProfiles;
use Nowo\MailKitBundle\Graph\Inbound\Domain\CachedAcceptedDomainsProvider;
use Nowo\MailKitBundle\Graph\Inbound\GraphInboundMessage;
use Nowo\MailKitBundle\Graph\Inbound\GraphInboundProcessor;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderEvaluator;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderReason;
use Nowo\MailKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\MailKitBundle\Tests\Integration\Kernel\MailKitTestKernel;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\GraphInboundFixtures;
use Nowo\MailKitBundle\Tests\Support\HostGraphMailboxProvider;
use Nowo\MailKitBundle\Tests\Support\MemoryAcceptedDomains;
use Nowo\MailKitBundle\Tests\Support\RecordingInboundHandler;
use Nowo\MailKitBundle\Tests\Support\RequestTenantSenderProvider;
use Nowo\MailKitBundle\Tests\Support\StaticDsnProvider;
use Nowo\MailKitBundle\Tests\Unit\Graph\Inbound\InternalSender\InternalSenderEvaluatorTest;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;

use function gc_collect_cycles;
use function memory_get_usage;
use function preg_replace;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * 2.15.0 spec 010: the internal-sender verdict in a booted kernel. Off by default (no service); on, the evaluator is a
 * private service injected only into the processor, the cache is public (invalidate()); one kept-alive kernel (worker
 * mode, no services resetter) processes messages for tenants A, B, A … in sequence: one /domains read per tenant,
 * verdicts never leak between tenants, memory stays flat, a domain removal is seen after invalidate().
 */
final class GraphInternalSenderKernelTest extends KernelTestCase
{
    public function testOffByDefault(): void
    {
        $kernel = $this->bootInbound([]);
        self::assertFalse($this->container($kernel)->has(InternalSenderEvaluator::class));
        self::assertFalse($this->container($kernel)->has(CachedAcceptedDomainsProvider::class));

        $mock        = $this->service($kernel, GraphApiMock::class);
        $mock->inbox = ['projects@example.com' => ['m1' => $this->internalMessage('m1', 'alice@example.com')]];
        $this->service($kernel, GraphInboundProcessor::class)->process('acme', 'm1');
        $host = $this->service($kernel, RecordingInboundHandler::class);
        self::assertSame(InternalSenderReason::Disabled, $host->messages[0]->internalSender->reason);
        self::assertCount(0, $mock->matching('/v1.0/domains'));
    }

    public function testWorkerModeAcrossTenants(): void
    {
        $kernel = $this->bootInbound(['enabled' => true, 'cache_pool' => 'cache.internal_domains']);
        self::assertFalse($kernel->getContainer()->has(InternalSenderEvaluator::class), 'private: hosts cannot fetch or alias it');
        self::assertTrue($kernel->getContainer()->has(CachedAcceptedDomainsProvider::class));

        $mock                = $this->service($kernel, GraphApiMock::class);
        $mock->tenantDomains = [
            GraphApiMock::TENANT_A => [['id' => 'example.com', 'isVerified' => true, 'supportedServices' => ['Email']]],
            GraphApiMock::TENANT_B => [['id' => 'example.org', 'isVerified' => true, 'supportedServices' => ['Email']]],
        ];
        $host      = $this->service($kernel, RecordingInboundHandler::class);
        $processor = $this->service($kernel, GraphInboundProcessor::class);
        $before    = 0;
        for ($i = 0; $i < 300; ++$i) {
            $tenantA = $i % 2 === 0;
            $mailbox = $tenantA ? 'projects@example.com' : 'support@example.org';
            // Each organization's own domain, then the other one's (never internal across tenants).
            $from           = ($i % 4 < 2) === $tenantA ? 'alice@example.com' : 'bob@example.org';
            $mock->inbox    = [$mailbox => ['m' . $i => $this->internalMessage('m' . $i, $from)]];
            $host->messages = [];
            $processor->process($tenantA ? 'acme' : 'globex', 'm' . $i);
            self::assertCount(1, $host->messages);
            $own = ($tenantA && $from === 'alice@example.com') || (!$tenantA && $from === 'bob@example.org');
            self::assertSame($own ? null : InternalSenderReason::FromDomainNotAccepted, $host->messages[0]->internalSender->reason, (string) $i);
            if ($i === 99) {
                gc_collect_cycles();
                $before = memory_get_usage();
            }
        }
        gc_collect_cycles();
        self::assertLessThan(2 * 1024 * 1024, memory_get_usage() - $before, 'Memory must stay flat.');
        self::assertCount(2, $mock->matching('/v1.0/domains'), 'one /domains read per tenant for the whole worker');

        // The tenant drops a domain: after invalidate() (or the next expiry) the worker sees it.
        $mock->tenantDomains[GraphApiMock::TENANT_A] = [['id' => 'acmecorp.onmicrosoft.com', 'isVerified' => true, 'supportedServices' => ['Email']]];
        $this->service($kernel, CachedAcceptedDomainsProvider::class)->invalidate(GraphApiMock::mailboxA());
        $mock->inbox    = ['projects@example.com' => ['last' => $this->internalMessage('last', 'alice@example.com')]];
        $host->messages = [];
        $processor->process('acme', 'last');
        self::assertSame(InternalSenderReason::FromDomainNotAccepted, self::first($host)->internalSender->reason);
        self::assertCount(3, $mock->matching('/v1.0/domains'));
    }

    public function testAHostProviderIsWrappedByTheCache(): void
    {
        $kernel  = $this->bootInbound(['enabled' => true, 'accepted_domains_provider' => MemoryAcceptedDomains::class, 'cache_ttl' => 900, 'failure_backoff' => 30, 'auth_mechanisms' => ['04']]);
        $domains = $this->service($kernel, MemoryAcceptedDomains::class);
        $mock    = $this->service($kernel, GraphApiMock::class);
        $host    = $this->service($kernel, RecordingInboundHandler::class);
        for ($i = 0; $i < 3; ++$i) {
            $mock->inbox = ['projects@example.com' => ['h' . $i => $this->internalMessage('h' . $i, 'alice@example.com')]];
            $this->service($kernel, GraphInboundProcessor::class)->process('acme', 'h' . $i);
        }
        self::assertSame([null, null, null], [$host->messages[0]->internalSender->reason, $host->messages[1]->internalSender->reason, $host->messages[2]->internalSender->reason]);
        self::assertCount(1, $domains->calls);
        self::assertCount(0, $mock->matching('/v1.0/domains'));
    }

    public function testLintContainer(): void
    {
        $kernel      = $this->bootInbound(['enabled' => true], true);
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'lint:container']);
        self::assertSame(0, $tester->getStatusCode(), (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    private static function first(RecordingInboundHandler $host): GraphInboundMessage
    {
        self::assertNotEmpty($host->messages);

        return $host->messages[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function internalMessage(string $id, string $from): array
    {
        return GraphInboundFixtures::message($id, [
            'internetMessageId'      => '<' . $id . '@example.com>',
            'from'                   => ['emailAddress' => ['address' => $from]],
            'sender'                 => null,
            'internetMessageHeaders' => InternalSenderEvaluatorTest::stamps(),
        ]);
    }

    /**
     * @param array<string, mixed> $internalSender
     */
    private function bootInbound(array $internalSender, bool $debug = false): MailKitTestKernel
    {
        return $this->bootKernel(
            [
                'mailer' => ['dsn_provider' => StaticDsnProvider::class, 'sender_provider' => RequestTenantSenderProvider::class],
                'log'    => ['enabled' => false],
                'graph'  => [
                    'enabled'          => true,
                    'mailbox_provider' => HostGraphMailboxProvider::class,
                    'http_client'      => 'test.graph_http_client',
                    'token_cache'      => 'cache.graph_tokens',
                    'inbound'          => [
                        'enabled'           => true,
                        'handler'           => RecordingInboundHandler::class,
                        'profiles_provider' => 'test.inbound_profiles',
                        'internal_sender'   => $internalSender,
                    ],
                ],
            ],
            without: ['instance_settings'],
            debug: $debug,
            extra: static function (ContainerConfigurator $container): void {
                $services = $container->services();
                $services->set(GraphApiMock::class)->public();
                $services->set('test.graph_http_client', MockHttpClient::class)->factory([service(GraphApiMock::class), 'client']);
                $services->set(StaticDsnProvider::class)->args(['memory://default']);
                $services->set(RequestTenantSenderProvider::class)->args([service('request_stack')]);
                $services->set(HostGraphMailboxProvider::class);
                $services->set(RecordingInboundHandler::class)->public();
                $services->set(MemoryAcceptedDomains::class)->args([[GraphApiMock::TENANT_A => ['example.com']]])->public();
                $services->set('test.inbound_profiles', ConfiguredInboundProfiles::class)->args([['acme', 'globex'], service(HostGraphMailboxProvider::class)]);
                $container->extension('framework', ['cache' => ['pools' => [
                    'cache.graph_tokens'     => ['adapter' => 'cache.adapter.array'],
                    'cache.internal_domains' => ['adapter' => 'cache.adapter.array'],
                ]]]);
            },
        );
    }
}
