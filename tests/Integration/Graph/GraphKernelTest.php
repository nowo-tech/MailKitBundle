<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Graph;

use Nowo\MailKitBundle\Graph\Check\GraphMailboxCheck;
use Nowo\MailKitBundle\Graph\Check\GraphMailboxChecker;
use Nowo\MailKitBundle\Graph\Check\GraphMailboxCheckerInterface;
use Nowo\MailKitBundle\Graph\ConfiguredGraphMailboxProvider;
use Nowo\MailKitBundle\Graph\Event\GraphDraftFoundSentEvent;
use Nowo\MailKitBundle\Graph\Event\GraphUnsentDraftDeletedEvent;
use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\GraphMailboxProviderInterface;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Nowo\MailKitBundle\Graph\Send\GraphMailSender;
use Nowo\MailKitBundle\Graph\Send\GraphOutgoingMail;
use Nowo\MailKitBundle\Graph\Send\GraphRecipient;
use Nowo\MailKitBundle\Graph\Transport\GraphTransport;
use Nowo\MailKitBundle\Graph\Transport\GraphTransportFactory;
use Nowo\MailKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\GraphSendController;
use Nowo\MailKitBundle\Tests\Support\HostGraphMailboxProvider;
use Nowo\MailKitBundle\Tests\Support\RequestTenantSenderProvider;
use Nowo\MailKitBundle\Tests\Support\StaticDsnProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function explode;
use function gc_collect_cycles;
use function memory_get_usage;
use function preg_replace;
use function str_ends_with;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * 1.8 Microsoft Graph sending in a booted kernel: off by default; standard host (profiles in the bundle config, the
 * microsoft+graph mailer transport); strict DDD host (no Instance Settings, no ORM, host mailbox port); FrankenPHP
 * worker mode (one kept-alive kernel, no services resetter, two organizations alternating); lint:container.
 */
final class GraphKernelTest extends KernelTestCase
{
    /**
     * Fixture profile; the secret marker is built at runtime (never a literal credential in the repository).
     *
     * @return array<string, array<string, string>>
     */
    private function profiles(): array
    {
        return ['acme' => [
            'tenant_id'     => GraphApiMock::TENANT_A,
            'client_id'     => GraphApiMock::CLIENT_A,
            'client_secret' => GraphApiMock::secret(),
            'mailbox'       => 'projects@example.com',
        ]];
    }

    public function testOffByDefault(): void
    {
        $container = $this->container($this->bootKernel());
        foreach ([GraphMailSender::class, GraphMailboxCheckerInterface::class, GraphMailboxProviderInterface::class, GraphApiClient::class, GraphTokenProvider::class, GraphTransportFactory::class] as $id) {
            self::assertFalse($container->has($id), $id);
        }
    }

    public function testStandardHostSendsThroughTheMailerTransport(): void
    {
        $kernel    = $this->bootKernel(['graph' => ['enabled' => true, 'default_profile' => 'acme', 'profiles' => $this->profiles(), 'http_client' => 'test.graph_http_client']], extra: self::mockClient(...));
        $container = $this->container($kernel);
        self::assertInstanceOf(ConfiguredGraphMailboxProvider::class, $container->get(GraphMailboxProviderInterface::class));

        $factory = $container->get('mailer.transport_factory');
        self::assertInstanceOf(Transport::class, $factory);
        $transport = $factory->fromString('microsoft+graph://default');
        self::assertInstanceOf(GraphTransport::class, $transport);
        $sent = $transport->send((new Email())->from('app@example.com')->to('client@example.net')->subject('Hi')->text('Hi'));
        self::assertNotNull($sent);

        $mock = $this->service($kernel, GraphApiMock::class);
        self::assertCount(1, $mock->matching('/users/projects%40example.com/messages/', 'POST'));
        self::assertSame(1, $mock->tokensIssued);

        // The VO API of the same kernel.
        $result = $this->service($kernel, GraphMailSender::class)->send(new GraphOutgoingMail([new GraphRecipient('client@example.net')], 'Hi', 'Hi'));
        self::assertSame('acme', $result->profile);
        self::assertSame(1, $mock->tokensIssued, 'The token is cached in cache.app.');
    }

    public function testAHostListenerReceivesTheOutcomeOfEveryUnclearSendInOneWorker(): void
    {
        // 2.19.0. No routing here, so the clean-up runs at once; the same services serve every send.
        $kernel = $this->bootKernel(['graph' => [
            'enabled'         => true,
            'default_profile' => 'acme',
            'profiles'        => $this->profiles(),
            'http_client'     => 'test.graph_http_client',
            'draft_cleanup'   => ['bus' => 'messenger.default_bus'],
        ]], extra: self::mockClient(...));
        $mock           = $this->service($kernel, GraphApiMock::class);
        $mock->override = static fn (string $method, string $url): ?MockResponse => str_ends_with($url, '/send') ? new MockResponse('', ['http_code' => 503]) : null;
        $events         = [];
        $dispatcher     = $this->container($kernel)->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        foreach ([GraphUnsentDraftDeletedEvent::class, GraphDraftFoundSentEvent::class] as $class) {
            $dispatcher->addListener($class, static function (object $event) use (&$events): void {
                $events[] = $event;
            });
        }

        $sender   = $this->service($kernel, GraphMailSender::class);
        $failures = [];
        foreach ([[true, true], [true, false]] as $states) {
            $mock->draftStates = $states;
            try {
                $sender->send(new GraphOutgoingMail([new GraphRecipient('client@example.net')], 'Hi', 'Hi', messageId: 'same@example.com'));
                self::fail('Expected an ambiguous failure.');
            } catch (GraphException $e) {
                self::assertSame(GraphException::REASON_AMBIGUOUS, $e->reason);
                $failures[] = $e->graphId;
            }
        }

        [$deleted, $sent] = $events;
        self::assertInstanceOf(GraphUnsentDraftDeletedEvent::class, $deleted);
        self::assertInstanceOf(GraphDraftFoundSentEvent::class, $sent);
        self::assertSame($failures, [$deleted->graphId, $sent->graphId]);
        self::assertNotSame($deleted->graphId, $sent->graphId, 'same Message-ID, another attempt');
        self::assertSame(['same@example.com', 'same@example.com'], [$deleted->messageId, $sent->messageId]);
    }

    public function testDddHostWithItsOwnMailboxPortAndManyRequestsInOneWorker(): void
    {
        $kernel = $this->bootKernel(
            [
                'mailer' => ['dsn_provider' => StaticDsnProvider::class, 'sender_provider' => RequestTenantSenderProvider::class],
                'log'    => ['enabled' => false],
                'graph'  => ['enabled' => true, 'mailbox_provider' => HostGraphMailboxProvider::class, 'http_client' => 'test.graph_http_client', 'token_cache' => 'cache.graph_tokens'],
            ],
            without: ['instance_settings', 'doctrine'],
            routes: static function (RoutingConfigurator $routes): void {
                $routes->add('graph_send', '/graph/{tenant}/{task}')->controller(GraphSendController::class);
            },
            extra: static function (ContainerConfigurator $container): void {
                self::mockClient($container);
                $services = $container->services();
                $services->set(StaticDsnProvider::class)->args(['memory://default']);
                $services->set(RequestTenantSenderProvider::class)->args([service('request_stack')]);
                $services->set(HostGraphMailboxProvider::class);
                $services->set(GraphSendController::class)->args([service(GraphMailSender::class)])->public()->tag('controller.service_arguments');
                $container->extension('framework', ['cache' => ['pools' => ['cache.graph_tokens' => ['adapter' => 'cache.adapter.array']]]]);
            },
        );
        $container = $this->container($kernel);
        self::assertFalse($container->has('doctrine'));
        self::assertInstanceOf(HostGraphMailboxProvider::class, $container->get(GraphMailboxProviderInterface::class));

        $http = $kernel->getContainer()->get('http_kernel');
        self::assertInstanceOf(HttpKernel::class, $http);
        $mock   = $this->service($kernel, GraphApiMock::class);
        $before = 0;

        // FrankenPHP worker mode, kernel reset false: the same services serve every request, no services resetter.
        for ($i = 0; $i < 600; ++$i) {
            $tenant         = $i % 2 === 0 ? 'acme' : 'globex';
            $mock->requests = [];
            $request        = Request::create('/graph/' . $tenant . '/' . $i);
            $response       = $http->handle($request);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            $http->terminate($request, $response);

            [$profile, $graphId] = explode('|', (string) $response->getContent());
            self::assertSame($tenant, $profile);
            self::assertStringStartsWith('draft-' . ($tenant === 'acme' ? 'projects@example.com' : 'support@example.org'), $graphId);

            // The draft went to this organization's mailbox with this organization's token and Reply-To.
            $drafts = $mock->matching($tenant === 'acme' ? '/users/projects%40example.com/messages' : '/users/support%40example.org/messages', 'POST');
            self::assertCount(2, $drafts);
            $draft = $drafts[0];
            self::assertStringStartsWith('Bearer tok-' . ($tenant === 'acme' ? GraphApiMock::TENANT_A : GraphApiMock::TENANT_B) . '-', $draft['headers']['authorization']);
            self::assertStringContainsString('Reply-To: ' . ($tenant === 'acme' ? 'projects' : 'support') . '+t-' . $i . '@', $mock->draftMime());

            if ($i === 99) {
                gc_collect_cycles();
                $before = memory_get_usage();
            }
        }
        gc_collect_cycles();
        self::assertLessThan(2 * 1024 * 1024, memory_get_usage() - $before, 'Memory must stay flat over 500 requests.');
        self::assertSame(2, $mock->tokensIssued, 'One cached token per tenant, never shared.');

        $unknown = $http->handle(Request::create('/graph/initech/1'));
        self::assertSame(500, $unknown->getStatusCode());
        self::assertStringNotContainsString('REDACTED-TEST', (string) $unknown->getContent());
    }

    public function testMailboxCheckerIsPublicAndRateLimitedInAWorker(): void
    {
        $kernel = $this->bootKernel(['graph' => [
            'enabled'         => true,
            'default_profile' => 'acme',
            'profiles'        => $this->profiles(),
            'http_client'     => 'test.graph_http_client',
            'mailbox_check'   => ['rate_limit' => 3, 'rate_interval' => '5 minutes', 'token_rate_limit' => 50, 'token_rate_interval' => '5 minutes'],
        ]], extra: static function (ContainerConfigurator $container): void {
            self::mockClient($container);
            $container->extension('framework', ['cache' => ['app' => 'cache.adapter.array']]);
        });
        $checker = $kernel->getContainer()->get(GraphMailboxCheckerInterface::class);
        self::assertInstanceOf(GraphMailboxChecker::class, $checker);
        $mailbox = $this->service($kernel, GraphMailboxProviderInterface::class)->mailbox('acme');
        $mock    = $this->service($kernel, GraphApiMock::class);

        // The same service answers every call (kernel reset false); nothing is sent.
        for ($i = 0; $i < 3; ++$i) {
            $check = $checker->check($mailbox);
            self::assertTrue($check->isOk(), $check->outcome);
        }
        self::assertSame(GraphMailboxCheck::OUTCOME_RATE_LIMITED, $checker->check($mailbox)->outcome);
        self::assertSame(3, $mock->tokensIssued);
        self::assertCount(3, $mock->matching('/mailFolders/inbox?$select=id', 'GET'));
        self::assertSame([], $mock->matching('/messages'));
    }

    public function testLintContainer(): void
    {
        $kernel      = $this->bootKernel(['graph' => ['enabled' => true, 'default_profile' => 'acme', 'profiles' => $this->profiles()]], debug: true, extra: self::mockClient(...));
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'lint:container']);
        self::assertSame(0, $tester->getStatusCode(), (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    private static function mockClient(ContainerConfigurator $container): void
    {
        $services = $container->services();
        $services->set(GraphApiMock::class)->public();
        $services->set('test.graph_http_client', MockHttpClient::class)->factory([service(GraphApiMock::class), 'client']);
    }
}
