<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Engine;

use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\ProviderMessageId;

/**
 * A provider that is told when the host has kept a message (2.12.0: IMAP marks it `\Seen` and moves it to the processed
 * folder). The engine calls {@see acknowledge()} only after the host's sink answered for the message (stored or
 * duplicate), never for an excluded message. It must be idempotent: a Messenger retry or a second worker may
 * acknowledge the same message again, which must change nothing.
 *
 * @internal
 */
interface AcknowledgingMailboxGatewayInterface
{
    /**
     * The host kept the message.
     *
     * @throws MailboxGrantFailure
     * @throws MailboxProviderFailure transient failures are retried (the redelivery is a duplicate for the sink)
     */
    public function acknowledge(MailboxSession $session, FolderRef $folder, ProviderMessageId $message): void;
}
