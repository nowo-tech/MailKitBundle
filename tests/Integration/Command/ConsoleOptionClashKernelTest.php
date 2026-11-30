<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Command;

use FilesystemIterator;
use Nowo\MailKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\MailKitBundle\Tests\Integration\Kernel\MailKitTestKernel;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\HostGraphMailboxProvider;
use Nowo\MailKitBundle\Tests\Support\HostTrackingPolicy;
use Nowo\MailKitBundle\Tests\Support\MailboxGraphFake;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use Nowo\MailKitBundle\Tests\Support\MemoryTemplatePermission;
use Nowo\MailKitBundle\Tests\Support\RecordingInboundHandler;
use Nowo\MailKitBundle\Tests\Support\RequestTenantSenderProvider;
use Nowo\MailKitBundle\Tests\Support\StaticDsnProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;

use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function basename;
use function explode;
use function file_get_contents;
use function implode;
use function preg_match_all;
use function preg_replace;
use function sort;
use function str_ends_with;
use function str_starts_with;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * 2.10.2: every `nowo:mail-kit:*` console command in a real kernel under FrameworkBundle's console `Application`, which
 * adds global options of its own (`--profile`, `--env`/`-e`, `--no-debug`, ...). A command that declares an option or
 * shortcut with the same name (since 1.9.0 `graph:sweep` and `graph:subscriptions` declared `--profile`) fails as
 * soon as its definition is merged with the application's: `LogicException: An option named "profile" already exists`.
 */
final class ConsoleOptionClashKernelTest extends KernelTestCase
{
    /** Global options and shortcuts of the Symfony console (Application + FrameworkBundle), spelled out so the list cannot shrink silently. */
    private const GLOBAL_OPTIONS = ['help', 'silent', 'quiet', 'verbose', 'version', 'ansi', 'no-ansi', 'no-interaction', 'env', 'no-debug', 'profile'];

    private const GLOBAL_SHORTCUTS = ['h', 'q', 'v', 'V', 'n', 'e'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function scenarios(): iterable
    {
        yield 'standard host' => ['standard'];
        yield 'graph inbound' => ['graph'];
        yield 'delegated mailboxes' => ['mailboxes'];
    }

    #[DataProvider('scenarios')]
    public function testEveryCommandMergesWithTheFrameworkApplicationDefinition(string $scenario): void
    {
        $application = $this->application($scenario);
        $names       = $this->commandNames($application);
        self::assertNotSame([], $names);

        $global = array_keys($application->getDefinition()->getOptions());
        foreach (self::GLOBAL_OPTIONS as $option) {
            if ($option === 'no-ansi') {
                continue; // the negatable half of --ansi, not an option of its own in the definition
            }
            self::assertContains($option, $global, 'FrameworkBundle console global option --' . $option);
        }
        $shortcuts = [];
        foreach ($application->getDefinition()->getOptions() as $option) {
            $shortcuts = [...$shortcuts, ...explode('|', (string) $option->getShortcut())];
        }
        foreach (self::GLOBAL_SHORTCUTS as $shortcut) {
            self::assertContains($shortcut, $shortcuts, 'global shortcut -' . $shortcut);
        }

        $tester = new ApplicationTester($application);
        foreach ($names as $name) {
            $command = $application->find($name);
            $own     = $command->getDefinition();
            foreach (self::GLOBAL_OPTIONS as $option) {
                self::assertFalse($own->hasOption($option), $name . ' declares the global option --' . $option);
            }
            foreach (self::GLOBAL_SHORTCUTS as $shortcut) {
                self::assertFalse($own->hasShortcut($shortcut), $name . ' declares the global shortcut -' . $shortcut);
            }
            $command->mergeApplicationDefinition();

            $tester->run(['command' => $name, '--help' => true]);
            self::assertSame(0, $tester->getStatusCode(), $name . ': ' . preg_replace('/\s+/', ' ', $tester->getDisplay()));
            self::assertStringContainsString($name, $tester->getDisplay());
        }
    }

    /**
     * 2.10.3 (ZFB-L1 / ZFB-L2) through the real application: an empty `--mailbox-profile=` is invalid input (exit 2), a
     * profile outside the inbound list is refused (exit 1) and is never swept or subscribed.
     */
    public function testTheProfileOptionIsValidatedThroughTheApplication(): void
    {
        $tester = new ApplicationTester($this->application('graph'));

        foreach (['nowo:mail-kit:graph:sweep', 'nowo:mail-kit:graph:subscriptions'] as $name) {
            $tester->run(['command' => $name, '--mailbox-profile' => '']);
            self::assertSame(2, $tester->getStatusCode(), $name);
            self::assertStringContainsString('--mailbox-profile needs a profile name.', $tester->getDisplay());

            $tester->run(['command' => $name, '--mailbox-profile' => 'outbound-only']);
            self::assertSame(1, $tester->getStatusCode(), $name);
            self::assertStringContainsString('not an inbound profile', $tester->getDisplay());
        }

        $tester->run(['command' => 'nowo:mail-kit:graph:subscriptions', '--mailbox-profile' => '', '--delete' => true]);
        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('--mailbox-profile needs a profile name.', $tester->getDisplay());
    }

    public function testTheScenariosCoverEveryCommandOfTheBundle(): void
    {
        $registered = [];
        foreach (['standard', 'graph', 'mailboxes'] as $scenario) {
            $registered = [...$registered, ...$this->commandNames($this->application($scenario))];
        }
        $registered = array_values(array_unique($registered));
        sort($registered);

        $declared = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../../src', FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo || !str_ends_with($file->getFilename(), 'Command.php')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match_all("/public const NAME = '(nowo:mail-kit:[^']+)'/", $source, $matches) > 0) {
                $declared = [...$declared, ...$matches[1]];
            }
        }
        sort($declared);

        self::assertNotSame([], $declared);
        self::assertSame($declared, $registered, 'every command class under src/ is registered by one scenario: ' . implode(', ', array_map(basename(...), $declared)));
    }

    /**
     * @return list<string>
     */
    private function commandNames(Application $application): array
    {
        $names = [];
        foreach ($application->all() as $name => $command) {
            if (str_starts_with($name, 'nowo:mail-kit:') && $command->getName() === $name) {
                $names[] = $name;
            }
        }
        sort($names);

        return $names;
    }

    private function application(string $scenario): Application
    {
        $application = new Application($this->kernelFor($scenario));
        $application->setAutoExit(false);

        return $application;
    }

    private function kernelFor(string $scenario): MailKitTestKernel
    {
        $mailer = ['dsn_provider' => StaticDsnProvider::class, 'sender_provider' => RequestTenantSenderProvider::class];
        $extra  = static function (ContainerConfigurator $container): void {
            $services = $container->services();
            $services->set(GraphApiMock::class)->public();
            $services->set(MailboxGraphFake::class)->public();
            $services->set(MemoryMailboxPorts::class)->public();
            $services->set('test.graph_http_client', MockHttpClient::class)->factory([service(GraphApiMock::class), 'client']);
            $services->set('test.mailbox_http_client', MockHttpClient::class)->factory([service(MailboxGraphFake::class), 'client']);
            $services->set(StaticDsnProvider::class)->args(['memory://default']);
            $services->set(RequestTenantSenderProvider::class)->args([service('request_stack')]);
            $services->set(RecordingInboundHandler::class)->public();
            $services->set(HostGraphMailboxProvider::class)->public();
            $services->set(MemoryTemplatePermission::class)->public();
            $services->set(HostTrackingPolicy::class)->public();
            $container->extension('framework', ['cache' => ['pools' => ['cache.graph_tokens' => ['adapter' => 'cache.adapter.array']]]]);
        };

        return match ($scenario) {
            'graph' => $this->bootKernel([
                'mailer' => $mailer,
                'log'    => ['enabled' => false],
                'graph'  => [
                    'enabled'          => true,
                    'mailbox_provider' => HostGraphMailboxProvider::class,
                    'http_client'      => 'test.graph_http_client',
                    'token_cache'      => 'cache.graph_tokens',
                    'inbound'          => [
                        'enabled'  => true,
                        'handler'  => RecordingInboundHandler::class,
                        'profiles' => ['acme'],
                        'webhook'  => ['notification_url' => 'https://app.example.com/hooks/mail-kit/v1/graph'],
                    ],
                ],
            ], without: ['instance_settings'], extra: $extra),
            'mailboxes' => $this->bootKernel([
                'mailer'    => $mailer,
                'log'       => ['enabled' => false],
                'mailboxes' => [
                    'enabled'        => true,
                    'token_provider' => MemoryMailboxPorts::class,
                    'directory'      => MemoryMailboxPorts::class,
                    'sink'           => MemoryMailboxPorts::class,
                    'http_client'    => 'test.mailbox_http_client',
                    'graph'          => ['enabled' => true, 'webhook' => ['notification_url' => 'https://app.example.com/hooks/mail-kit/v1/mailbox/graph']],
                ],
            ], without: ['instance_settings'], extra: $extra),
            default => $this->bootKernel([
                'log'       => ['enabled' => true],
                'resend'    => ['enabled' => true],
                'templates' => ['enabled' => true, 'permission' => MemoryTemplatePermission::class],
                'tracking'  => ['enabled' => true, 'policy' => HostTrackingPolicy::class, 'public_base_url' => 'https://app.example.com/', 'secret' => 'test-tracking-secret-REDACTED-0000000000'],
            ], extra: $extra),
        };
    }
}
