<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\DependencyInjection\Compiler;

use Nowo\MailKitBundle\DependencyInjection\NowoMailKitExtension;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Logs a container-build warning (2.11.0, audit ZFX-V-M2, not a failure) when `mailboxes.send.writer_retention` is null
 * while Gmail mailboxes are enabled: a Gmail send is never seen again by a sweep (send-only), so its writer is kept until
 * an erasure or a disconnect. Outlook mailboxes that do not follow Sent Items (or whose sent messages are only moved to
 * Deleted Items) keep writers the same way, which is only known at run time: see CONFIGURATION.
 *
 * @internal
 */
final class MailboxWriterRetentionPass implements CompilerPassInterface
{
    /**
     * Logs the warning.
     */
    public function process(ContainerBuilder $container): void
    {
        if ($container->hasParameter(NowoMailKitExtension::MAILBOX_WRITER_RETENTION_WARNING_PARAMETER) && $container->getParameter(NowoMailKitExtension::MAILBOX_WRITER_RETENTION_WARNING_PARAMETER) === true) {
            $container->log($this, 'nowo_mail_kit.mailboxes.send.writer_retention is null while Gmail mailboxes are enabled: writers of Gmail sends made on behalf are kept until an erasure or a disconnect. Set a fixed retention such as "P365D".');
        }
    }
}
