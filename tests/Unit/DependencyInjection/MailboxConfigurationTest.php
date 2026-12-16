<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\DependencyInjection;

use LogicException;
use Nowo\MailKitBundle\DependencyInjection\Compiler\MailboxHttpRetryPass;
use Nowo\MailKitBundle\DependencyInjection\Compiler\MailboxSendTransactionPass;
use Nowo\MailKitBundle\DependencyInjection\Compiler\MailboxUrlGuardPass;
use Nowo\MailKitBundle\DependencyInjection\Configuration;
use Nowo\MailKitBundle\DependencyInjection\NowoMailKitExtension;
use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GuardedGraphRequestOptions;
use Nowo\MailKitBundle\Tests\Support\DeprecationRecorder;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function implode;

/**
 * 2.5.0 `mailboxes` configuration: off by default with the design's defaults, the build-time checks, and the
 * OutboundUrlGuard host pin (auto | required | off).
 */
final class MailboxConfigurationTest extends TestCase
{
    private const PORTS = ['token_provider' => 'app.tokens', 'directory' => 'app.directory', 'sink' => 'app.sink'];

    public function testDefaults(): void
    {
        $mailboxes = $this->process([]);
        self::assertFalse($mailboxes['enabled']);
        self::assertSame(['initial_window' => 'P7D', 'max_initial_window' => 'P90D', 'resync_window' => 'P7D', 'page_size' => 50, 'max_pages_per_run' => 20, 'lease_seconds' => 120], $mailboxes['sync']);
        self::assertSame(['max_message_bytes' => 26_214_400, 'max_html_bytes' => 1_048_576, 'max_attachment_bytes' => 26_214_400], $mailboxes['limits']);
        self::assertSame('blocked', $mailboxes['html']['remote_images']);
        self::assertSame(10, $mailboxes['max_folders']);
        self::assertFalse($mailboxes['graph']['enabled']);
        self::assertSame('P1D', $mailboxes['graph']['renew_before']);
        self::assertSame('auto', $mailboxes['graph']['outbound_url_guard']);
        self::assertSame('/hooks/mail-kit/v1/mailbox/graph', $mailboxes['graph']['webhook']['path']);
        self::assertNull($mailboxes['graph']['webhook']['notification_url']);
        self::assertSame(['limit' => 600, 'interval' => '1 minute'], $mailboxes['graph']['webhook']['rate_limit']);
        self::assertSame(['limit' => 60, 'interval' => '1 minute'], $mailboxes['graph']['webhook']['client_rate_limit']);
        self::assertNull($mailboxes['message_index']);
        self::assertSame(GraphApiClient::DEFAULT_UPLOAD_HOSTS, $mailboxes['graph']['upload_hosts']);
        self::assertSame([
            'stale_claim_seconds'         => 300,
            'retention'                   => 'P7D',
            'max_recipients'              => 100,
            'max_attachments'             => 50,
            'max_attachment_bytes'        => 36_700_160,
            'max_message_bytes'           => 36_700_160,
            'max_html_bytes'              => 1_048_576,
            'max_text_bytes'              => 1_048_576,
            'max_attempts'                => 5,
            'writer_retention'            => null,
            'on_behalf_header_on_replies' => false,
            'on_behalf_header'            => null,
            'sent_copy'                   => ['delay_ms' => 5000, 'attempts' => 3],
        ], $mailboxes['send']);
        self::assertNull($mailboxes['tracking_policy']);
        self::assertNull($mailboxes['signature_provider']);
        self::assertNull($mailboxes['writer_resolver']);
        self::assertSame(['enabled' => false, 'account_provider' => null, 'allowed_hosts' => [], 'allow_private' => false, 'connect_timeout' => 10, 'read_timeout' => 30, 'operation_timeout' => 120, 'max_uids_per_run' => 100_000, 'max_parse_bytes' => 10_485_760, 'parse_isolation' => true, 'parse_timeout' => 10, 'php_binary' => null, 'dns_timeout' => 2.0], $mailboxes['imap']);
        $imap = $this->process(['enabled' => true, 'imap' => ['enabled' => true, 'account_provider' => 'app.imap_accounts', 'allowed_hosts' => ['mail.corp.example']]] + self::PORTS)['imap'];
        self::assertTrue($imap['enabled']);
        self::assertSame(['mail.corp.example'], $imap['allowed_hosts']);
        self::assertSame('P365D', $this->process(['send' => ['writer_retention' => 'P365D']])['send']['writer_retention']);
        self::assertSame('X-Sent-On-Behalf-Of', $this->process(['send' => ['on_behalf_header' => 'X-Sent-On-Behalf-Of']])['send']['on_behalf_header']);

        $on = $this->process(['enabled' => true, 'graph' => ['enabled' => true, 'webhook' => ['notification_url' => 'https://app.example.com/hooks/mail-kit/v1/mailbox/graph', 'allowed_ips' => ['203.0.113.0/24']]], 'sync' => ['initial_window' => 'PT12H']] + self::PORTS);
        self::assertTrue($on['graph']['enabled']);
        self::assertSame('PT12H', $on['sync']['initial_window']);

        // Phase B2: Gmail is send-only and off by default.
        self::assertSame(['enabled' => false], $mailboxes['gmail']);
        self::assertTrue($this->process(['enabled' => true, 'gmail' => ['enabled' => true]] + self::PORTS)['gmail']['enabled']);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalid(): iterable
    {
        yield 'enabled without ports' => [['enabled' => true]];
        yield 'graph without mailboxes' => [['graph' => ['enabled' => true]]];
        yield 'gmail without mailboxes' => [['gmail' => ['enabled' => true]]];
        yield 'imap without mailboxes' => [['imap' => ['enabled' => true, 'account_provider' => 'app.imap_accounts']]];
        yield 'imap without account provider' => [['enabled' => true, 'imap' => ['enabled' => true]] + self::PORTS];
        yield 'imap read timeout' => [['imap' => ['read_timeout' => 0]]];
        yield 'imap parse timeout' => [['imap' => ['parse_timeout' => 0]]];
        yield 'imap max parse bytes' => [['imap' => ['max_parse_bytes' => 1024]]];
        yield 'imap max uids per run' => [['imap' => ['max_uids_per_run' => 10]]];
        yield 'imap operation timeout' => [['imap' => ['operation_timeout' => 5]]];
        yield 'imap connect timeout' => [['imap' => ['connect_timeout' => 61]]];
        yield 'gmail sync options' => [['gmail' => ['topic' => 'projects/x/topics/y']]];
        yield 'window in minutes' => [['sync' => ['initial_window' => 'PT30M']]];
        yield 'initial over max' => [['sync' => ['initial_window' => 'P100D']]];
        yield 'resync over max' => [['sync' => ['resync_window' => 'P30D', 'max_initial_window' => 'P14D', 'initial_window' => 'P7D']]];
        yield 'renew_before too long' => [['graph' => ['renew_before' => 'P6D']]];
        yield 'renew_before not a duration' => [['graph' => ['renew_before' => 'tomorrow']]];
        yield 'remote images' => [['html' => ['remote_images' => 'proxy']]];
        yield 'guard mode' => [['graph' => ['outbound_url_guard' => 'maybe']]];
        yield 'http notification url' => [['graph' => ['webhook' => ['notification_url' => 'http://app.example.com/x']]]];
        yield 'relative path' => [['graph' => ['webhook' => ['path' => 'hooks']]]];
        yield 'bad ip' => [['graph' => ['webhook' => ['allowed_ips' => ['not-an-ip']]]]];
        yield 'bad interval' => [['graph' => ['webhook' => ['rate_limit' => ['interval' => 'soon']]]]];
        yield 'too many folders' => [['max_folders' => 101]];
        yield 'send retention' => [['send' => ['retention' => 'P1W']]];
        yield 'send recipients' => [['send' => ['max_recipients' => 501]]];
        yield 'send stale claim' => [['send' => ['stale_claim_seconds' => 5]]];
        yield 'send stale claim within a call' => [['send' => ['stale_claim_seconds' => 240]]];
        yield 'upload host' => [['graph' => ['upload_hosts' => ['Outlook.Office.com']]]];
        yield 'no upload host' => [['graph' => ['upload_hosts' => []]]];
        yield 'on behalf header without X-' => [['send' => ['on_behalf_header' => 'Sender']]];
        yield 'on behalf header with a space' => [['send' => ['on_behalf_header' => 'X-On Behalf']]];
        yield 'on behalf header not a string' => [['send' => ['on_behalf_header' => ['X-A']]]];
        yield 'header on replies without a header' => [['send' => ['on_behalf_header_on_replies' => true]]];
        yield 'writer retention in weeks' => [['send' => ['writer_retention' => 'P1W']]];
        yield 'tracking policy without tracking' => [['enabled' => true, 'tracking_policy' => 'app.mailbox_tracking'] + self::PORTS];
    }

    /**
     * @param array<string, mixed> $mailboxes
     */
    #[DataProvider('invalid')]
    public function testInvalidConfigurationsFailTheBuild(array $mailboxes): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process($mailboxes);
    }

    public function testTheGuardPassPinsTheGraphHost(): void
    {
        // Nothing to do without the delegated Graph client.
        $container = new ContainerBuilder();
        (new MailboxUrlGuardPass())->process($container);
        self::assertFalse($container->hasDefinition(GuardedGraphRequestOptions::class));

        foreach (['auto' => true, 'required' => true, 'off' => false] as $mode => $pinned) {
            $container = $this->container($mode, true);
            (new MailboxUrlGuardPass())->process($container);
            self::assertSame($pinned, $container->hasDefinition(GuardedGraphRequestOptions::class), $mode);
            $argument = $container->getDefinition(NowoMailKitExtension::MAILBOX_GRAPH_CLIENT_ID)->getArgument(5);
            self::assertSame($pinned, $argument instanceof Reference, $mode);
        }

        $container = $this->container('auto', false);
        (new MailboxUrlGuardPass())->process($container);
        self::assertStringContainsString('graph.microsoft.com is not pinned', implode("\n", $container->getCompiler()->getLog()));
        self::assertFalse($container->hasDefinition(GuardedGraphRequestOptions::class));

        $this->expectException(LogicException::class);
        (new MailboxUrlGuardPass())->process($this->container('required', false));
    }

    public function testTheTransactionPassWarnsAboutADoctrineTransactionBusOnTheDefaultConnection(): void
    {
        $container = new ContainerBuilder();
        (new MailboxSendTransactionPass())->process($container);
        self::assertSame([], $container->getCompiler()->getLog());

        $container->setParameter(NowoMailKitExtension::MAILBOX_CONNECTION_PARAMETER, null);
        $container->setParameter('kernel.debug', false);
        $container->setParameter('messenger.bus.plain.middleware', [['id' => 'add_bus_name_stamp_middleware'], 'odd']);
        (new MailboxSendTransactionPass())->process($container);
        self::assertSame([], $container->getCompiler()->getLog());

        $container->setParameter('messenger.bus.default.middleware', [['id' => 'doctrine_transaction']]);
        (new MailboxSendTransactionPass())->process($container);
        self::assertStringContainsString('"messenger.bus.default" runs the doctrine_transaction middleware', implode("\n", $container->getCompiler()->getLog()));

        $dedicated = new ContainerBuilder();
        $dedicated->setParameter(NowoMailKitExtension::MAILBOX_CONNECTION_PARAMETER, 'mail_kit');
        $dedicated->setParameter('messenger.bus.default.middleware', [['id' => 'doctrine_transaction']]);
        (new MailboxSendTransactionPass())->process($dedicated);
        self::assertSame([], $dedicated->getCompiler()->getLog());
    }

    public function testTheRetryPassRefusesARetryingMailboxClient(): void
    {
        // Nothing configured: nothing checked.
        $container = new ContainerBuilder();
        (new MailboxHttpRetryPass())->process($container);
        self::assertSame([], $container->getCompiler()->getLog());

        // A plain client (behind an alias) passes; a decorator that is not a retrying client is ignored.
        $container = new ContainerBuilder();
        $container->setParameter(NowoMailKitExtension::MAILBOX_HTTP_CLIENT_PARAMETER, 'app.mail_client');
        $container->setAlias('app.mail_client', 'app.plain_client');
        $container->setDefinition('app.plain_client', new Definition(MockHttpClient::class));
        $container->setDefinition('app.plain_client.logged', (new Definition(TraceableHttpClient::class, [new Reference('.inner')]))->setDecoratedService('app.plain_client'));
        (new MailboxHttpRetryPass())->process($container);
        self::assertSame([], $container->getCompiler()->getLog());

        // FrameworkBundle's retry_failed decorator (class given as a parameter) on the mailbox client fails the build.
        $container->setParameter('app.retry_class', RetryableHttpClient::class);
        $container->setDefinition('app.plain_client.retryable', (new Definition('%app.retry_class%'))->setDecoratedService('app.plain_client'));
        $this->expectRefusal($container, 'app.mail_client');
    }

    public function testTheRetryPassFollowsWrappersFactoriesAndAliases(): void
    {
        // Audit ZBUv-L1: the poc4 cases.
        $base = static function (): ContainerBuilder {
            $container = new ContainerBuilder();
            $container->register('http_client', HttpClientInterface::class)->setFactory([HttpClient::class, 'create']);
            $container->register('http_client.retryable', RetryableHttpClient::class)->setDecoratedService('http_client', null, 25)->setArguments([new Reference('.inner')]);

            return $container;
        };

        // A host wrapper that takes the retrying client as an argument (inline definitions and arrays followed too).
        $container = $base();
        $container->register('app.guarded', NoPrivateNetworkHttpClient::class)->setArguments([['client' => new Definition(TraceableHttpClient::class, [new Reference('http_client')])]]);
        $this->expectRefusal($container, 'app.guarded');

        // A factory service that builds the client from the retrying one.
        $container = $base();
        $container->register('app.client_factory', HttpClientInterface::class)->setArguments([new Reference('http_client')]);
        $container->register('app.factory', HttpClientInterface::class)->setFactory([new Reference('app.client_factory'), 'create']);
        $this->expectRefusal($container, 'app.factory');

        // A retry decorator on the alias id rather than on its target.
        $container = $base();
        $container->register('app.mail', HttpClientInterface::class)->setFactory([HttpClient::class, 'create']);
        $container->setAlias('app.mail_alias', 'app.mail');
        $container->register('app.mail.retry', RetryableHttpClient::class)->setDecoratedService('app.mail_alias');
        $this->expectRefusal($container, 'app.mail_alias');

        // Not followed: references to services that are not HTTP clients, missing ids, cycles, and beyond the depth limit.
        $container = new ContainerBuilder();
        $container->register('app.logger', stdClass::class);
        $container->register('app.loop_a', TraceableHttpClient::class)->setArguments([new Reference('app.loop_b'), new Reference('app.logger'), new Reference('app.missing')]);
        $container->register('app.loop_b', TraceableHttpClient::class)->setArguments([new Reference('app.loop_alias')]);
        $container->setAlias('app.loop_alias', 'app.loop_a');
        $container->register('app.tagged', stdClass::class)->addTag('http_client.client')->setArguments([new Reference('app.loop_a')]);
        $previous = 'app.deep_retry';
        $container->register($previous, RetryableHttpClient::class);
        for ($i = 0; $i <= MailboxHttpRetryPass::MAX_DEPTH; ++$i) {
            $container->register('app.deep_' . $i, TraceableHttpClient::class)->setArguments([new Reference($previous)]);
            $previous = 'app.deep_' . $i;
        }
        foreach (['app.tagged', $previous] as $id) {
            $container->setParameter(NowoMailKitExtension::MAILBOX_HTTP_CLIENT_PARAMETER, $id);
            (new MailboxHttpRetryPass())->process($container);
        }
        self::assertSame([], $container->getCompiler()->getLog());
    }

    public function testARetryingSharedMailboxGraphClientIsDeprecatedNotRefused(): void
    {
        // The released 1.8 graph.http_client: a visible deprecation in 2.x (3.0 fails the build).
        $container = new ContainerBuilder();
        $container->setParameter(NowoMailKitExtension::GRAPH_HTTP_CLIENT_PARAMETER, 'app.retrying');
        $container->setDefinition('app.retrying', new Definition(RetryableHttpClient::class));
        $notices = DeprecationRecorder::record(static fn () => (new MailboxHttpRetryPass())->process($container));
        self::assertCount(1, $notices);
        self::assertStringStartsWith('Since nowo-tech/mail-kit-bundle 2.5: nowo_mail_kit.graph.http_client "app.retrying" retries failed requests', $notices[0]);
        self::assertStringContainsString('MailKit 3.0 fails the build', $notices[0]);
        self::assertStringContainsString('graph.http_client "app.retrying" retries failed requests', implode("\n", $container->getCompiler()->getLog()));

        $container->setParameter(NowoMailKitExtension::MAILBOX_HTTP_CLIENT_PARAMETER, 'app.retrying');
        $this->expectException(LogicException::class);
        (new MailboxHttpRetryPass())->process($container);
    }

    private function expectRefusal(ContainerBuilder $container, string $id): void
    {
        $container->setParameter(NowoMailKitExtension::MAILBOX_HTTP_CLIENT_PARAMETER, $id);

        try {
            (new MailboxHttpRetryPass())->process($container);
            self::fail('A retrying client must be refused: ' . $id);
        } catch (LogicException $refused) {
            self::assertStringContainsString('mailboxes.http_client "' . $id . '" retries failed requests', $refused->getMessage());
        }
    }

    private function container(string $mode, bool $guard): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter(NowoMailKitExtension::MAILBOX_URL_GUARD_PARAMETER, $mode);
        $container->setDefinition(NowoMailKitExtension::MAILBOX_GRAPH_CLIENT_ID, new Definition(GraphApiClient::class, [null, null, [], 30.0, null, null]));
        if ($guard) {
            $container->setDefinition(OutboundUrlGuard::class, new Definition(OutboundUrlGuard::class));
        }

        return $container;
    }

    /**
     * @param array<string, mixed> $mailboxes
     *
     * @return array<string, mixed>
     */
    private function process(array $mailboxes): array
    {
        /** @var array{mailboxes: array<string, mixed>} $config */
        $config = (new Processor())->processConfiguration(new Configuration(), [['mailboxes' => $mailboxes]]);

        return $config['mailboxes'];
    }
}
