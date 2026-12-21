<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Engine;

use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxNotActive;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Service\MailboxFolderReaderInterface;
use Nowo\MailKitBundle\Mailbox\Value\MailboxFolderTree;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;

/**
 * Default {@see MailboxFolderReaderInterface} (2.13.0): checks that the mailbox is active and that its provider lists
 * folders, takes a token for this call only, checks the account behind it (a token of another account never shows that
 * person's folder names) and reads the tree. A grant failure pauses the mailbox (one event) and is rethrown. Stateless.
 */
final readonly class MailboxFolderReader implements MailboxFolderReaderInterface
{
    /**
     * @param FolderTreeLimits $limits `mailboxes.folder_tree`
     */
    public function __construct(
        private MailboxSyncEngine $engine,
        private FolderTreeLimits $limits = new FolderTreeLimits(),
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function tree(MailboxId $mailbox): MailboxFolderTree
    {
        $context = $this->engine->active($mailbox);
        if ($context === null) {
            throw new MailboxNotActive($this->engine->status($mailbox)->status);
        }
        [$settings, $gateway, $session] = $context;
        if (!$gateway instanceof FolderListingMailboxGatewayInterface) {
            throw new MailboxProviderFailure('Folder listing is not supported by the mailbox provider "' . $settings->provider->value . '".', MailboxProviderFailure::NOT_SUPPORTED);
        }

        try {
            if (!$this->engine->checkAccount($settings, $gateway, $session)) {
                throw new MailboxNotActive($this->engine->status($mailbox)->status);
            }

            return $gateway->folders($session, $this->limits);
        } catch (MailboxGrantFailure $failure) {
            $this->engine->grantFailed($mailbox, $settings->provider, $failure->reason);

            throw $failure;
        }
    }
}
