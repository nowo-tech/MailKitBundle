<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Port;

use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\OnBehalfOf;

/**
 * Optional host port (2.11.0, `nowo_mail_kit.mailboxes.signature_provider`): the signature line of a message written on
 * the owner's behalf (`OutgoingMailboxMail::$onBehalfOf`), e.g. "Ana Ruiz, Support team". MailKit appends it after the
 * host's text (a blank line, then the signature) and, escaped, in a `<p>` at the end of the HTML (before `</body>`),
 * so hosts do not each re-implement it. Never asked for a message without a writer.
 *
 * Return null for no signature. The text is plain: UTF-8, at most {@see self::MAX_LENGTH} characters, line breaks
 * allowed, no other control character; anything else fails the send before anything is claimed. Called once per
 * send() call; keep no per-writer state (FrankenPHP worker mode).
 */
interface MailboxSignatureProviderInterface
{
    /** Longest signature, in characters. */
    public const MAX_LENGTH = 1000;

    /**
     * The signature of `$writer` for messages of `$mailbox`, or null.
     */
    public function signatureFor(MailboxId $mailbox, OnBehalfOf $writer): ?string;
}
