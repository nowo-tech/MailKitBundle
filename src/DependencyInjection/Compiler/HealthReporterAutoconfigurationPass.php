<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\DependencyInjection\Compiler;

use Nowo\CredentialHealthContract\ConnectionHealthReporterInterface;
use Nowo\CredentialHealthContract\CredentialHealthReporterInterface;
use Nowo\MailKitBundle\CredentialHealth\MailboxConnectionHealthReporter;
use Nowo\MailKitBundle\CredentialHealth\MailKitCredentialHealthReporter;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tags the implementations of the credential-health contract's reporter interfaces (2.17.0; it was done by the extension
 * in 2.16.0), while the bundle reports health itself. The interfaces belong to the contract, not to this bundle, and
 * ContainerBuilder::merge() refuses an interface registered by two extensions, so it is done here: after the extensions
 * are merged and before ResolveInstanceofConditionalsPass (priority 100). A tag another bundle already added is not
 * added twice.
 *
 * @internal
 */
final class HealthReporterAutoconfigurationPass implements CompilerPassInterface
{
    /** After MergeExtensionConfigurationPass, before ResolveInstanceofConditionalsPass (100). */
    public const PRIORITY = 200;

    /**
     * Registers both interfaces for autoconfiguration when one of the bundle's reporters is there.
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(MailKitCredentialHealthReporter::class) && !$container->hasDefinition(MailboxConnectionHealthReporter::class)) {
            return;
        }
        foreach ([
            CredentialHealthReporterInterface::class => CredentialHealthReporterInterface::TAG,
            ConnectionHealthReporterInterface::class => ConnectionHealthReporterInterface::CONNECTION_TAG,
        ] as $interface => $tag) {
            $definition = $container->registerForAutoconfiguration($interface);
            if (!$definition->hasTag($tag)) {
                $definition->addTag($tag);
            }
        }
    }
}
