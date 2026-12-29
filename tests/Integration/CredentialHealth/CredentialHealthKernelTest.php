<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\CredentialHealth;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\CredentialHealthContract\CredentialHealthReport;
use Nowo\CredentialHealthContract\CredentialSource;
use Nowo\CredentialHealthContract\CredentialStatus;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthSchemaCommand;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthStore;
use Nowo\MailKitBundle\CredentialHealth\GraphCredentialHealthRecorder;
use Nowo\MailKitBundle\CredentialHealth\MailboxConnectionHealthReporter;
use Nowo\MailKitBundle\CredentialHealth\MailKitCredentialHealthReporter;
use Nowo\MailKitBundle\Graph\GraphMailboxProviderInterface;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\MailKitBundle\Tests\Integration\Kernel\MailKitTestKernel;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\Health\HealthCollector;
use Nowo\MailKitBundle\Tests\Support\Health\HealthFixtureBundle;
use Nowo\MailKitBundle\Tests\Support\HostGraphMailboxProvider;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use Nowo\MailKitBundle\Tests\Support\RequestTenantSenderProvider;
use Nowo\MailKitBundle\Tests\Support\StaticDsnProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;

use function array_map;
use function file_exists;
use function gc_collect_cycles;
use function memory_get_usage;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;
use function sys_get_temp_dir;
use function unlink;

/**
 * 2.16.0 credential health in a booted kernel: on by default with Graph (reporter tagged by autoconfiguration, the
 * token provider recording, the schema listener and command); a kept-alive kernel (FrankenPHP worker mode, kernel
 * reset false) serving many token requests and reports; off with health.enabled false; a DDD host without Doctrine;
 * the delegated mailbox counts; lint:container.
 */
final class CredentialHealthKernelTest extends KernelTestCase
{
    private const DATABASE = '/mail-kit-health-kernel.sqlite';

    public function testStandardHostRecordsAndReportsInAKeptAliveKernel(): void
    {
        $file = sys_get_temp_dir() . self::DATABASE;
        if (file_exists($file)) {
            unlink($file);
        }
        $kernel = $this->bootKernel(['graph' => ['enabled' => true, 'default_profile' => 'acme', 'profiles' => self::profiles(), 'http_client' => 'test.graph_http_client'], 'health' => ['manage_route' => 'tenant_admin', 'manage_route_parameter' => 'profile']], extra: static function (ContainerConfigurator $container) use ($file): void {
            self::services($container);
            $container->extension('doctrine', ['dbal' => ['url' => 'sqlite:///' . $file]]);
        });
        $container = $this->container($kernel);
        self::assertTrue($container->has(GraphCredentialHealthRecorder::class));

        // The ORM schema listener adds the table to doctrine:migrations:diff / doctrine:schema:update.
        $manager = $this->service($kernel, EntityManagerInterface::class);
        self::assertTrue((new SchemaTool($manager))->getSchemaFromMetadata($manager->getMetadataFactory()->getAllMetadata())->hasTable('mail_kit_credential_health'));

        $this->connection($kernel)->executeStatement('DROP TABLE IF EXISTS mail_kit_credential_health');
        $console = new ApplicationTester($this->application($kernel));
        self::assertSame(0, $console->run(['command' => CredentialHealthSchemaCommand::NAME]));
        self::assertStringContainsString('CREATE TABLE mail_kit_credential_health', $console->getDisplay());
        self::assertSame(0, $console->run(['command' => CredentialHealthSchemaCommand::NAME, '--force' => true]));
        self::assertStringContainsString('Created or updated the credential health table.', $console->getDisplay());
        self::assertSame(0, $console->run(['command' => CredentialHealthSchemaCommand::NAME]));
        self::assertStringContainsString('The credential health table is up to date.', $console->getDisplay());

        // 2.17.0: a 2.16.0 table gains the event columns.
        $this->connection($kernel)->executeStatement('ALTER TABLE mail_kit_credential_health DROP COLUMN event_at');
        self::assertSame(0, $console->run(['command' => CredentialHealthSchemaCommand::NAME]));
        self::assertStringContainsString('ALTER TABLE mail_kit_credential_health ADD COLUMN event_at BIGINT DEFAULT NULL', $console->getDisplay());
        self::assertSame(0, $console->run(['command' => CredentialHealthSchemaCommand::NAME, '--force' => true]));
        self::assertSame(0, $console->run(['command' => CredentialHealthSchemaCommand::NAME]));
        self::assertStringContainsString('The credential health table is up to date.', $console->getDisplay());

        $tokens    = $this->service($kernel, GraphTokenProvider::class);
        $mailboxes = $this->service($kernel, GraphMailboxProviderInterface::class);
        $collector = $this->service($kernel, HealthCollector::class);
        $before    = 0;
        // FrankenPHP worker mode: the same services serve every call; no state between them.
        for ($i = 0; $i < 200; ++$i) {
            $tokens->refresh($mailboxes->mailbox($i % 2 === 0 ? 'acme' : 'globex'));
            $reports = $collector->reports();
            self::assertCount(2, $reports);
            if ($i === 49) {
                gc_collect_cycles();
                $before = memory_get_usage();
            }
        }
        gc_collect_cycles();
        self::assertLessThan(2 * 1024 * 1024, memory_get_usage() - $before, 'Memory must stay flat.');

        [$acme, $globex] = $collector->reports();
        self::assertSame('graph.app.client_secret.acme', $acme->key);
        self::assertSame(CredentialSource::Env, $acme->source);
        self::assertSame(CredentialStatus::Warning, $acme->status);
        self::assertNotNull($acme->lastSuccessAt);
        self::assertSame('tenant_admin', $acme->manageRoute);
        self::assertSame(['profile' => 'acme'], $acme->manageRouteParameters);
        self::assertSame('graph.app.client_secret.globex', $globex->key);
        self::assertNotNull($globex->lastSuccessAt);
        self::assertCount(2, $this->service($kernel, CredentialHealthStore::class)->rows());
        self::assertSame([], $collector->counts(), 'no delegated mailboxes configured');
    }

    public function testOffWithHealthDisabled(): void
    {
        $kernel    = $this->bootKernel(['graph' => ['enabled' => true, 'default_profile' => 'acme', 'profiles' => self::profiles(), 'http_client' => 'test.graph_http_client'], 'health' => ['enabled' => false]], extra: self::services(...));
        $container = $this->container($kernel);
        foreach ([MailKitCredentialHealthReporter::class, GraphCredentialHealthRecorder::class, CredentialHealthStore::class, MailboxConnectionHealthReporter::class] as $id) {
            self::assertFalse($container->has($id), $id);
        }
        self::assertSame([], $this->service($kernel, HealthCollector::class)->reports());
        self::assertTrue($container->has(GraphTokenProvider::class));
    }

    public function testDddHostWithoutDoctrineReportsTheConfigurationState(): void
    {
        $kernel = $this->bootKernel(
            [
                'mailer' => ['dsn_provider' => StaticDsnProvider::class, 'sender_provider' => RequestTenantSenderProvider::class],
                'log'    => ['enabled' => false],
                'graph'  => ['enabled' => true, 'mailbox_provider' => HostGraphMailboxProvider::class, 'http_client' => 'test.graph_http_client'],
            ],
            without: ['instance_settings', 'doctrine'],
            extra: static function (ContainerConfigurator $container): void {
                self::services($container);
                $services = $container->services();
                $services->set(StaticDsnProvider::class)->args(['memory://default']);
                $services->set(RequestTenantSenderProvider::class)->args([service('request_stack')]);
                $services->set(HostGraphMailboxProvider::class);
            },
        );
        self::assertFalse($this->container($kernel)->has(CredentialHealthStore::class));
        $reports = $this->service($kernel, HealthCollector::class)->reports();

        self::assertCount(1, $reports, 'the default profile of a host mailbox provider');
        self::assertSame('graph.app.client_secret.acme', $reports[0]->key);
        self::assertSame(CredentialSource::Db, $reports[0]->source);
        self::assertSame(CredentialStatus::Unknown, $reports[0]->status);
        // A token request still works without the recorder.
        self::assertStringStartsWith('tok-', $this->service($kernel, GraphTokenProvider::class)->token(GraphApiMock::mailboxA()));
    }

    public function testDelegatedMailboxCounts(): void
    {
        $kernel = $this->bootKernel(
            [
                'mailer'    => ['dsn_provider' => StaticDsnProvider::class, 'sender_provider' => RequestTenantSenderProvider::class],
                'log'       => ['enabled' => false],
                'mailboxes' => ['enabled' => true, 'token_provider' => MemoryMailboxPorts::class, 'directory' => MemoryMailboxPorts::class, 'sink' => MemoryMailboxPorts::class, 'gmail' => ['enabled' => true]],
                'health'    => ['graph_profiles' => ['unused']],
            ],
            without: ['orm', 'instance_settings'],
            extra: static function (ContainerConfigurator $container): void {
                self::services($container);
                $services = $container->services();
                $services->set(MemoryMailboxPorts::class)->public();
                $services->set(StaticDsnProvider::class)->args(['memory://default']);
                $services->set(RequestTenantSenderProvider::class)->args([service('request_stack')]);
            },
        );
        $store = $this->service($kernel, MailboxStore::class);
        $store->execute($store->missingTablesSql());
        $store->insertMailbox(new MailboxId('m-1'), MailboxProvider::Gmail);

        $collector = $this->service($kernel, HealthCollector::class);
        self::assertSame([], $collector->reports(), 'Graph sending is off: no client secret to report');
        $counts = $collector->counts();
        self::assertCount(1, $counts);
        self::assertSame('google', $counts[0]->provider);
        self::assertSame(1, $counts[0]->count(CredentialStatus::Ok));
        self::assertFalse($this->container($kernel)->has(CredentialHealthSchemaCommand::class));
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function otherBundles(): iterable
    {
        yield 'registers in its extension, before MailKit' => [false, true];
        yield 'registers in its extension, after MailKit' => [false, false];
        yield 'registers in a compiler pass, before MailKit' => [true, true];
        yield 'registers in a compiler pass, after MailKit' => [true, false];
    }

    #[DataProvider('otherBundles')]
    public function testHealthCanBeOnInSeveralBundles(bool $inPass, bool $first): void
    {
        // Two extensions that register one interface for autoconfiguration do not compile (ContainerBuilder::merge()).
        $other  = [new HealthFixtureBundle($inPass)];
        $kernel = $this->bootKernel(
            [
                'mailer'    => ['dsn_provider' => StaticDsnProvider::class, 'sender_provider' => RequestTenantSenderProvider::class],
                'log'       => ['enabled' => false],
                'graph'     => ['enabled' => true, 'default_profile' => 'acme', 'profiles' => self::profiles(), 'http_client' => 'test.graph_http_client'],
                'mailboxes' => ['enabled' => true, 'token_provider' => MemoryMailboxPorts::class, 'directory' => MemoryMailboxPorts::class, 'sink' => MemoryMailboxPorts::class, 'gmail' => ['enabled' => true]],
            ],
            without: ['orm', 'instance_settings'],
            extra: static function (ContainerConfigurator $container): void {
                self::services($container);
                $services = $container->services();
                $services->set(MemoryMailboxPorts::class)->public();
                $services->set(StaticDsnProvider::class)->args(['memory://default']);
                $services->set(RequestTenantSenderProvider::class)->args([service('request_stack')]);
            },
            before: $first ? $other : [],
            after: $first ? [] : $other,
        );
        $store = $this->service($kernel, MailboxStore::class);
        $store->execute($store->missingTablesSql());
        $store->insertMailbox(new MailboxId('m-1'), MailboxProvider::Gmail);
        $health = $this->service($kernel, CredentialHealthStore::class);
        $this->connection($kernel)->executeStatement('DROP TABLE IF EXISTS ' . $health->table());

        $collector = $this->service($kernel, HealthCollector::class);
        self::assertSame(['graph.app.client_secret.acme', 'graph.app.client_secret.globex'], array_map(static fn (CredentialHealthReport $report): string => $report->key, $collector->reports()), 'the reporter is collected once');
        self::assertCount(1, $collector->counts(), 'the reporter is collected once');
    }

    public function testLintContainer(): void
    {
        $kernel  = $this->bootKernel(['graph' => ['enabled' => true, 'default_profile' => 'acme', 'profiles' => self::profiles()]], debug: true, extra: self::services(...));
        $console = new ApplicationTester($this->application($kernel));
        self::assertSame(0, $console->run(['command' => 'lint:container']), $console->getDisplay());
    }

    private function application(MailKitTestKernel $kernel): Application
    {
        $application = new Application($kernel);
        $application->setAutoExit(false);

        return $application;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private static function profiles(): array
    {
        return [
            'acme'   => ['tenant_id' => GraphApiMock::TENANT_A, 'client_id' => GraphApiMock::CLIENT_A, 'client_secret' => GraphApiMock::secret(), 'mailbox' => 'projects@example.com'],
            'globex' => ['tenant_id' => GraphApiMock::TENANT_B, 'client_id' => GraphApiMock::CLIENT_B, 'client_secret' => GraphApiMock::secret('b'), 'mailbox' => 'support@example.org'],
        ];
    }

    private static function services(ContainerConfigurator $container): void
    {
        $services = $container->services();
        $services->set(GraphApiMock::class)->public();
        $services->set('test.graph_http_client', MockHttpClient::class)->factory([service(GraphApiMock::class), 'client']);
        $services->set(HealthCollector::class)->args([tagged_iterator('nowo.credential_health_reporter'), tagged_iterator('nowo.connection_health_reporter')])->public();
    }
}
