<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\DependencyInjection;

use Nowo\MailKitBundle\DependencyInjection\Configuration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

/**
 * 2.16.0: nowo_mail_kit.health (credential health reporters).
 */
final class HealthConfigurationTest extends TestCase
{
    public function testDefaults(): void
    {
        self::assertSame([
            'enabled'                 => true,
            'connection'              => null,
            'graph_profiles'          => null,
            'graph_source'            => null,
            'manage_route'            => null,
            'manage_route_parameters' => [],
            'manage_route_parameter'  => null,
        ], $this->process([]));
    }

    public function testAcceptedValues(): void
    {
        $health = $this->process([
            'enabled'                 => false,
            'connection'              => 'health',
            'graph_profiles'          => ['acme', 'globex.eu'],
            'graph_source'            => 'db',
            'manage_route'            => 'admin_settings',
            'manage_route_parameters' => ['section' => 'mail', 'page' => 2],
            'manage_route_parameter'  => 'profile',
        ]);
        self::assertFalse($health['enabled']);
        self::assertSame('health', $health['connection']);
        self::assertSame(['acme', 'globex.eu'], $health['graph_profiles']);
        self::assertSame('db', $health['graph_source']);
        self::assertSame('admin_settings', $health['manage_route']);
        self::assertSame(['section' => 'mail', 'page' => 2], $health['manage_route_parameters']);
        self::assertSame('profile', $health['manage_route_parameter']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalid(): iterable
    {
        yield 'blank connection' => [['connection' => ' '], 'health.connection must be null or a DBAL connection name'];
        yield 'connection not a string' => [['connection' => 5], 'health.connection must be null or a DBAL connection name'];
        yield 'profiles not a list' => [['graph_profiles' => ['a' => 'acme']], 'health.graph_profiles must be null or a list'];
        yield 'profiles a string' => [['graph_profiles' => 'acme'], 'health.graph_profiles must be null or a list'];
        yield 'bad profile name' => [['graph_profiles' => ['acme', 'no spaces']], 'health.graph_profiles must be null or a list'];
        yield 'profile not a string' => [['graph_profiles' => [5]], 'health.graph_profiles must be null or a list'];
        yield 'source' => [['graph_source' => 'vault'], 'graph_source'];
        yield 'route a path' => [['manage_route' => '/admin/mail'], 'health.manage_route must be a route name'];
        yield 'route not a string' => [['manage_route' => 5], 'health.manage_route must be a route name'];
        yield 'parameter value' => [['manage_route_parameters' => ['section' => true]], 'values must be strings or integers'];
        yield 'parameter name' => [['manage_route_parameters' => ['Section' => 'mail']], 'names must match'];
        yield 'integer parameter name' => [['manage_route_parameters' => ['5' => 'mail']], 'names must match'];
        yield 'dynamic parameter' => [['manage_route_parameter' => 'tenant'], 'manage_route_parameter'];
    }

    /**
     * @param array<string, mixed> $health
     */
    #[DataProvider('invalid')]
    public function testInvalid(array $health, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);
        $this->process($health);
    }

    /**
     * @param array<string, mixed> $health
     *
     * @return array<string, mixed>
     */
    private function process(array $health): array
    {
        /** @var array{health: array<string, mixed>} $config */
        $config = (new Processor())->processConfiguration(new Configuration(), [['health' => $health]]);

        return $config['health'];
    }
}
