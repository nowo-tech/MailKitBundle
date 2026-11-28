<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Kernel;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Throwable;

/**
 * REQ-SF-006: unsafe or incomplete setups refuse to compile with a message naming the fix.
 */
final class InvalidConfigurationTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: list<string>, 2: bool, 3: class-string<Throwable>, 4: string}>
     */
    public static function invalidSetups(): iterable
    {
        yield 'empty roles' => [['security' => ['access_roles' => []]], [], false, InvalidConfigurationException::class, 'access_roles must contain at least one'];
        yield 'sendmail allowed' => [['dsn' => ['allowed_schemes' => ['smtp', 'sendmail']]], [], false, InvalidConfigurationException::class, 'must not contain "sendmail"'];
        yield 'bad prefix' => [['doctrine' => ['table_prefix' => 'app-']], [], false, InvalidConfigurationException::class, 'table_prefix must contain only'];
        yield 'bad path prefix' => [['web_ui' => ['path_prefix' => 'admin']], [], false, InvalidConfigurationException::class, 'must be an absolute path'];
        yield 'bad template page' => [['web_ui' => ['templates' => ['nope' => 'x.html.twig']]], [], false, InvalidConfigurationException::class, 'Unknown nowo_mail_kit.web_ui.templates page(s) "nope"'];
        yield 'bad default from' => [['sender' => ['default_from' => 'not-an-address']], [], false, InvalidConfigurationException::class, 'default_from must be an e-mail address'];
        yield 'bad graph token check interval' => [['graph' => ['mailbox_check' => ['token_rate_interval' => 'whenever']]], [], false, InvalidConfigurationException::class, 'mailbox_check.token_rate_interval must be a relative time'];
        yield 'bad graph check interval' => [['graph' => ['mailbox_check' => ['rate_interval' => 'whenever']]], [], false, InvalidConfigurationException::class, 'mailbox_check.rate_interval must be a relative time'];
        yield 'bad interval' => [['test_email' => ['rate_interval' => 'whenever']], [], false, InvalidConfigurationException::class, 'rate_interval must be a relative time'];
        yield 'export bodies without stored bodies' => [['web_ui' => ['export' => ['include_bodies' => true]]], [], false, InvalidConfigurationException::class, 'include_bodies needs nowo_mail_kit.log.store_bodies'];
        yield 'export row cap' => [['web_ui' => ['export' => ['max_rows' => 0]]], [], false, InvalidConfigurationException::class, 'max_rows'];
        yield 'export row cap above the limit' => [['web_ui' => ['export' => ['max_rows' => 100_001]]], [], false, InvalidConfigurationException::class, 'max_rows'];
        yield 'export body batch too small' => [['web_ui' => ['export' => ['body_batch_bytes' => 1_048_575]]], [], false, InvalidConfigurationException::class, 'body_batch_bytes'];
        yield 'export body batch too large' => [['web_ui' => ['export' => ['body_batch_bytes' => 67_108_865]]], [], false, InvalidConfigurationException::class, 'body_batch_bytes'];
        yield 'env placeholder export switch' => [['web_ui' => ['export' => ['enabled' => '%env(bool:MAIL_KIT_EXPORT)%']]], [], false, InvalidConfigurationException::class, 'web_ui.export.enabled must be a literal boolean'];
        yield 'env placeholder switch' => [['log' => ['store_bodies' => '%env(bool:MAIL_KIT_BODIES)%']], [], false, InvalidConfigurationException::class, 'must be a literal boolean'];
        yield 'unauthenticated outside debug' => [['security' => ['allow_unauthenticated' => true]], [], false, InvalidConfigurationException::class, 'only allowed when kernel.debug is true'];
        yield 'map_entities off with the log on' => [['log' => ['map_entities' => false]], [], false, InvalidConfigurationException::class, 'map_entities: false needs nowo_mail_kit.log.enabled: false'];
        yield 'env placeholder map_entities' => [['log' => ['enabled' => false, 'map_entities' => '%env(bool:MAIL_KIT_MAP)%']], [], false, InvalidConfigurationException::class, 'log.map_entities must be a literal boolean'];
        yield 'env placeholder personal_data' => [['personal_data' => ['enabled' => '%env(bool:MAIL_KIT_GDPR)%']], [], false, InvalidConfigurationException::class, 'personal_data.enabled must be a literal boolean'];
        yield 'env placeholder graph' => [['graph' => ['enabled' => '%env(bool:MAIL_KIT_GRAPH)%', 'mailbox_provider' => 'host.mailboxes']], [], false, InvalidConfigurationException::class, 'graph.enabled must be a literal boolean'];
        yield 'env placeholder tracking' => [['tracking' => ['enabled' => '%env(bool:MAIL_KIT_TRACKING)%', 'policy' => 'host.policy', 'public_base_url' => 'https://app.example.com']], [], false, InvalidConfigurationException::class, 'tracking.enabled must be a literal boolean'];
        yield 'env placeholder tracking skip_redacted' => [['tracking' => ['skip_redacted' => '%env(bool:MAIL_KIT_SKIP)%']], [], false, InvalidConfigurationException::class, 'tracking.skip_redacted must be a literal boolean'];
        yield 'graph without mailbox' => [['graph' => ['enabled' => true]], [], false, InvalidConfigurationException::class, 'graph.enabled needs a mailbox_provider service or a profile'];
        yield 'inbound without graph' => [['graph' => ['inbound' => ['enabled' => true, 'handler' => 'host.handler']]], [], false, InvalidConfigurationException::class, 'graph.inbound.enabled needs nowo_mail_kit.graph.enabled: true'];
        yield 'inbound without handler' => [['graph' => ['enabled' => true, 'mailbox_provider' => 'host.mailboxes', 'inbound' => ['enabled' => true]]], [], false, InvalidConfigurationException::class, 'needs graph.inbound.handler'];
        yield 'env placeholder inbound' => [['graph' => ['enabled' => true, 'mailbox_provider' => 'host.mailboxes', 'inbound' => ['enabled' => '%env(bool:MAIL_KIT_INBOUND)%', 'handler' => 'host.handler']]], [], false, InvalidConfigurationException::class, 'graph.inbound.enabled must be a literal boolean'];
        yield 'inbound without doctrine' => [['mailer' => ['dsn_provider' => 'host.dsn', 'sender_provider' => 'host.sender'], 'log' => ['enabled' => false], 'graph' => ['enabled' => true, 'mailbox_provider' => 'host.mailboxes', 'inbound' => ['enabled' => true, 'handler' => 'host.handler']]], ['instance_settings', 'doctrine'], false, LogicException::class, 'graph.inbound requires doctrine/doctrine-bundle'];
        yield 'no instance settings' => [[], ['instance_settings'], false, LogicException::class, 'register Nowo\\InstanceSettingsBundle\\NowoInstanceSettingsBundle in config/bundles.php, or set nowo_mail_kit.mailer.dsn_provider and nowo_mail_kit.mailer.sender_provider'];
        yield 'no instance settings, sender from settings' => [['mailer' => ['dsn_provider' => 'host.dsn']], ['instance_settings'], false, LogicException::class, 'or set nowo_mail_kit.mailer.sender_provider to your own'];
        yield 'no instance settings, resend on' => [['mailer' => ['dsn_provider' => 'host.dsn', 'sender_provider' => 'host.sender'], 'resend' => ['enabled' => true]], ['instance_settings'], false, LogicException::class, 'resend.enabled requires nowo-tech/instance-settings-bundle'];
        yield 'log without doctrine' => [['mailer' => ['dsn_provider' => 'host.dsn', 'sender_provider' => 'host.sender']], ['instance_settings', 'doctrine'], false, LogicException::class, 'the sent-mail log (nowo_mail_kit.log.enabled, default true) requires doctrine/doctrine-bundle'];
        yield 'no mailer' => [[], ['mailer'], false, LogicException::class, 'requires the framework mailer'];
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $without
     * @param class-string<Throwable> $exception
     */
    #[DataProvider('invalidSetups')]
    public function testTheContainerRefusesToCompile(array $config, array $without, bool $debug, string $exception, string $message): void
    {
        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        $this->bootKernel($config, without: $without, debug: $debug);
    }

    public function testTheAdminUiNeedsTheSecurityBundle(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('NowoMailKitBundle: the admin UI requires symfony/security-bundle');

        $this->bootKernel(settingsConfig: ['web_ui' => ['enabled' => false]], without: ['security']);
    }

    public function testFormCsrfIsRequiredForTheAdminUi(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires CSRF protection');

        $this->bootKernel(extra: static function (ContainerConfigurator $container): void {
            $container->extension('framework', ['form' => ['csrf_protection' => false]]);
        });
    }

    public function testUnauthenticatedAccessIsAcceptedInDebug(): void
    {
        $kernel = $this->bootKernel(['security' => ['allow_unauthenticated' => true]], ['security' => ['allow_unauthenticated' => true]], debug: true);
        $client = $this->client($kernel, null);
        $client->request('GET', '/admin/mail/log');

        self::assertSame(200, $client->getResponse()->getStatusCode());
    }
}
