<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support\Health;

use Nowo\CredentialHealthContract\ConnectionHealthReporterInterface;
use Nowo\CredentialHealthContract\CredentialHealthReporterInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * Another bundle with credential health on: it registers the contract interfaces for autoconfiguration in its extension
 * or in a compiler pass.
 */
final class HealthFixtureBundle extends Bundle implements CompilerPassInterface
{
    public function __construct(private readonly bool $inPass)
    {
    }

    public function build(ContainerBuilder $container): void
    {
        if ($this->inPass) {
            $container->addCompilerPass($this, PassConfig::TYPE_BEFORE_OPTIMIZATION, 200);
        }
    }

    public function getContainerExtension(): ExtensionInterface
    {
        return new HealthFixtureExtension(!$this->inPass);
    }

    public function process(ContainerBuilder $container): void
    {
        foreach ([CredentialHealthReporterInterface::class => CredentialHealthReporterInterface::TAG, ConnectionHealthReporterInterface::class => ConnectionHealthReporterInterface::CONNECTION_TAG] as $interface => $tag) {
            $definition = $container->registerForAutoconfiguration($interface);
            if (!$definition->hasTag($tag)) {
                $definition->addTag($tag);
            }
        }
    }
}
