<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Kernel;

use Closure;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\DoctrineEncryptBundle\NowoDoctrineEncryptBundle;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\MailKitBundle\NowoMailKitBundle;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

use function dirname;
use function getenv;
use function in_array;
use function is_string;
use function md5;
use function sys_get_temp_dir;

/**
 * Kernel of the integration tests: Framework (mailer on the `memory` test transport, optional Messenger), Security
 * (http_basic, in-memory users), Twig + Twig Extra, Doctrine on in-memory SQLite, DoctrineEncrypt (Halite key in the
 * cache dir), FormKit, UiKit, Instance Settings and the bundle. Configuration and routes are injected per test.
 */
final class MailKitTestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param Closure(ContainerConfigurator): void $services extension configs and services
     * @param Closure(RoutingConfigurator): void $routes routes
     * @param list<string> $without bundles / features to leave out (security, instance_settings, mailer, messenger,
     *                              doctrine: DoctrineBundle and DoctrineEncrypt; orm: DoctrineBundle with the DBAL only,
     *                              no DoctrineEncrypt — the 2.0 host without the suggested packages)
     * @param list<BundleInterface> $before bundles registered before the bundle
     * @param list<BundleInterface> $after bundles registered after the bundle
     */
    public function __construct(
        private readonly string $id,
        private readonly Closure $services,
        private readonly Closure $routes,
        private readonly array $without = [],
        bool $debug = false,
        private readonly array $before = [],
        private readonly array $after = [],
    ) {
        parent::__construct('test', $debug);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        if (!in_array('security', $this->without, true)) {
            yield new SecurityBundle();
        }
        yield new TwigBundle();
        yield new TwigExtraBundle();
        if (!in_array('doctrine', $this->without, true)) {
            yield new DoctrineBundle();
        }
        if (!in_array('doctrine', $this->without, true) && !in_array('orm', $this->without, true)) {
            yield new NowoDoctrineEncryptBundle();
        }
        yield new NowoFormKitBundle();
        yield new NowoUiKitBundle();
        if (!in_array('instance_settings', $this->without, true)) {
            yield new NowoInstanceSettingsBundle();
        }
        yield from $this->before;
        yield new NowoMailKitBundle();
        yield from $this->after;
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * One container class per test kernel. Kernels with the same configuration would otherwise share the class (and
     * its lazy-ghost namespace) while each one has its own cache directory, removed after every test: a later kernel
     * then required a ghost proxy (`UriSignerGhost…`) from a directory that no longer exists, depending on test order.
     */
    protected function getContainerClass(): string
    {
        return parent::getContainerClass() . '_' . md5($this->id);
    }

    public function getCacheDir(): string
    {
        return self::baseDir() . '/' . $this->id . '/cache';
    }

    public function getLogDir(): string
    {
        return self::baseDir() . '/' . $this->id . '/log';
    }

    public static function databaseUrl(): string
    {
        $url = getenv('MAIL_KIT_TEST_DATABASE_URL');

        return is_string($url) && $url !== '' ? $url : 'sqlite:///:memory:';
    }

    public static function baseDir(): string
    {
        return sys_get_temp_dir() . '/nowo-mail-kit-tests';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $framework = [
            'test'                  => true,
            'secret'                => 'test-secret',
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'php_errors'            => ['log' => true],
            'csrf_protection'       => true,
            'form'                  => ['csrf_protection' => true],
            'validation'            => true,
            'session'               => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'translator'            => ['default_path' => '%kernel.project_dir%/tests/Fixtures/translations', 'fallbacks' => ['en']],
            'router'                => ['utf8' => true],
            'http_client'           => true,
        ];
        if (!in_array('mailer', $this->without, true)) {
            $framework['mailer'] = ['dsn' => 'memory://fallback'];
        } else {
            $framework['mailer'] = ['enabled' => false];
        }
        if (in_array('messenger', $this->without, true)) {
            $framework['messenger'] = ['enabled' => false];
        } else {
            $framework['messenger'] = [
                'transports' => ['sync' => 'sync://'],
                'routing'    => ['Symfony\Component\Mailer\Messenger\SendEmailMessage' => 'sync'],
            ];
        }
        $container->extension('framework', $framework);
        $container->extension('twig', ['strict_variables' => true]);
        if (in_array('orm', $this->without, true) && !in_array('doctrine', $this->without, true)) {
            $container->extension('doctrine', ['dbal' => ['url' => self::databaseUrl()]]);
        }
        if (!in_array('doctrine', $this->without, true) && !in_array('orm', $this->without, true)) {
            $container->extension('doctrine', [
                // CI runs the log tests on MySQL, MariaDB and PostgreSQL too (CA L2): MAIL_KIT_TEST_DATABASE_URL.
                'dbal' => ['url' => self::databaseUrl()],
                'orm'  => [],
            ]);
            $container->extension('nowo_doctrine_encrypt', [
                'default_profile'      => 'default',
                'secret_permissions'   => ['enabled' => false],
                'generate_missing_key' => true,
                'on_decrypt_failure'   => 'null',
                'profiles'             => ['default' => ['encryptor_class' => 'Halite', 'secret_directory_path' => self::baseDir() . '/' . $this->id . '/keys']],
            ]);
        }
        if (!in_array('security', $this->without, true)) {
            $container->extension('security', [
                'password_hashers' => ['Symfony\Component\Security\Core\User\InMemoryUser' => 'plaintext'],
                'providers'        => ['memory' => ['memory' => ['users' => [
                    'admin'           => ['password' => 'admin', 'roles' => ['ROLE_ADMIN']],
                    'ops@example.com' => ['password' => 'ops@example.com', 'roles' => ['ROLE_ADMIN']],
                    'viewer'          => ['password' => 'viewer', 'roles' => ['ROLE_USER']],
                    'logreader'       => ['password' => 'logreader', 'roles' => ['ROLE_MAIL_LOG']],
                ]]]],
                'firewalls' => ['main' => ['lazy' => true, 'http_basic' => true]],
            ]);
        }
        $container->services()->set('logger', NullLogger::class);
        ($this->services)($container);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        ($this->routes)($routes);
    }
}
