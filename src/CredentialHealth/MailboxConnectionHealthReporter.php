<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\CredentialHealth;

use Nowo\CredentialHealthContract\ConnectionHealthCounts;
use Nowo\CredentialHealthContract\ConnectionHealthReporterInterface;
use Nowo\CredentialHealthContract\CredentialStatus;
use Nowo\MailKitBundle\Mailbox\Event\MailboxGrantFailedEvent;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxStatus;

use function array_fill_keys;
use function array_map;

/**
 * 2.16.0 (nowo-tech/credential-health-contract, Q-CH-3): the delegated mailboxes as counts only, one
 * {@see ConnectionHealthCounts} per provider (kind `delegated_mailboxes`; provider `microsoft` for Graph, `google`
 * for Gmail, `imap` for IMAP), from one grouped query on the mailbox table. No mailbox, account or person appears.
 *
 * Mapping (design "Wave 2 — MailKit"): active → ok; paused by a grant failure with reason `revoked` → revoked; with
 * another reason (`consent_missing`, `scope_missing`, `account_mismatch`, `mailbox_not_found`) → failing; paused by the
 * host or unknown → unknown. `credentialKeys` is empty (the apps behind these grants are the host's, not MailKit's) and
 * `perTenant` is empty (the mailbox table stores no tenant). A person's grant never dispatches
 * `CredentialRevokedEvent`: {@see MailboxGrantFailedEvent} stays the signal of a single mailbox. Every enabled
 * provider is reported, with zeros when it has no mailbox. Stateless.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final readonly class MailboxConnectionHealthReporter implements ConnectionHealthReporterInterface
{
    /** Connection kind of every count. */
    public const KIND = 'delegated_mailboxes';

    /** Contract provider id per mailbox provider. */
    public const PROVIDERS = ['graph' => 'microsoft', 'gmail' => 'google', 'imap' => 'imap'];

    /**
     * @param list<string> $providers mailbox providers enabled in the configuration (`graph`, `gmail`, `imap`)
     */
    public function __construct(
        private MailboxStore $store,
        private array $providers = [],
    ) {
    }

    /**
     * One count per provider.
     *
     * @return iterable<ConnectionHealthCounts>
     */
    public function connectionCounts(): iterable
    {
        $zero    = array_fill_keys(array_map(static fn (CredentialStatus $s): string => $s->value, CredentialStatus::cases()), 0);
        $tallies = [];
        foreach ($this->providers as $provider) {
            if (isset(self::PROVIDERS[$provider])) {
                $tallies[$provider] = $zero;
            }
        }
        foreach ($this->store->statusCounts() as $row) {
            if (!isset(self::PROVIDERS[$row['provider']])) {
                continue;
            }
            $tallies[$row['provider']] ??= $zero;
            $tallies[$row['provider']][self::status($row['status'], $row['reason'])->value] += $row['count'];
        }
        foreach ($tallies as $provider => $tally) {
            yield new ConnectionHealthCounts(CredentialHealthKeys::KIT, self::KIND, self::PROVIDERS[$provider], [], $tally);
        }
    }

    /**
     * The contract status of a mailbox row.
     */
    public static function status(string $status, ?string $reason): CredentialStatus
    {
        return match ($status) {
            MailboxStatus::Active->value      => CredentialStatus::Ok,
            MailboxStatus::PausedGrant->value => $reason === GrantFailureReason::Revoked->value ? CredentialStatus::Revoked : CredentialStatus::Failing,
            default                           => CredentialStatus::Unknown,
        };
    }
}
