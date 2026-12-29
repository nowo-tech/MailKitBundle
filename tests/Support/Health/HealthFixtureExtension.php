<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support\Health;

use Nowo\CredentialHealthContract\ConnectionHealthReporterInterface;
use Nowo\CredentialHealthContract\CredentialHealthReporterInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

/**
 * The extension of another bundle that registers the credential-health interfaces for autoconfiguration while it loads
 * (when asked to): ContainerBuilder::merge() refuses a second extension that does the same.
 */
final class HealthFixtureExtension extends Extension
{
    public function __construct(private readonly bool $registers)
    {
    }

    public function getAlias(): string
    {
        return 'health_fixture';
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        if ($this->registers) {
            $container->registerForAutoconfiguration(CredentialHealthReporterInterface::class)->addTag(CredentialHealthReporterInterface::TAG);
            $container->registerForAutoconfiguration(ConnectionHealthReporterInterface::class)->addTag(ConnectionHealthReporterInterface::CONNECTION_TAG);
        }
    }
}
