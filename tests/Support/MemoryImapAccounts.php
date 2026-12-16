<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support;

use Closure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Imap\ImapAccount;
use Nowo\MailKitBundle\Mailbox\Imap\ImapEncryption;
use Nowo\MailKitBundle\Mailbox\Port\MailboxImapAccountProviderInterface;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;

/**
 * In-memory IMAP account provider of the tests (the host's settings, password from its encrypted storage).
 */
final class MemoryImapAccounts implements MailboxImapAccountProviderInterface
{
    /** @var array<string, ImapAccount> */
    public array $accounts = [];

    /** @var (Closure(MailboxId): ImapAccount)|null */
    public ?Closure $override = null;

    /** Asked accounts. */
    public int $asked = 0;

    public static function account(string $host = 'imap.example.com', string $password = 'secret', string $processed = 'Processed', ?int $port = null): ImapAccount
    {
        return ImapAccount::withPassword($host, $port, ImapEncryption::Ssl, 'inbox@example.com', $password, 'INBOX', $processed);
    }

    public function add(string $mailbox, ImapAccount $account): self
    {
        $this->accounts[$mailbox] = $account;

        return $this;
    }

    public function imapAccount(MailboxId $mailbox): ImapAccount
    {
        ++$this->asked;
        if ($this->override instanceof Closure) {
            return ($this->override)($mailbox);
        }

        return $this->accounts[$mailbox->value] ?? throw new MailboxGrantFailure(GrantFailureReason::MailboxNotFound, 'No IMAP account.');
    }
}
