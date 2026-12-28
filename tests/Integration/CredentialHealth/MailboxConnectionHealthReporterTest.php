<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\CredentialHealth;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Nowo\CredentialHealthContract\CredentialStatus;
use Nowo\MailKitBundle\CredentialHealth\MailboxConnectionHealthReporter;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Tests\Support\Health\SingleConnectionRegistry;
use PHPUnit\Framework\TestCase;
use Throwable;

use function iterator_to_array;

/**
 * 2.16.0: the delegated mailboxes as counts (one grouped query, the design's mapping, every enabled provider).
 */
final class MailboxConnectionHealthReporterTest extends TestCase
{
    private Connection $connection;

    private MailboxStore $store;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->store      = new MailboxStore(new SingleConnectionRegistry($this->connection));
        $this->store->execute($this->store->missingTablesSql());
    }

    public function testCountsPerProviderWithTheDesignMapping(): void
    {
        $graph = [
            'active-1' => null, 'active-2' => null, 'revoked' => GrantFailureReason::Revoked, 'consent' => GrantFailureReason::ConsentMissing,
            'scope'    => GrantFailureReason::ScopeMissing, 'mismatch' => GrantFailureReason::AccountMismatch, 'missing' => GrantFailureReason::MailboxNotFound,
        ];
        foreach ($graph as $id => $reason) {
            $mailbox = new MailboxId('g-' . $id);
            $this->store->insertMailbox($mailbox, MailboxProvider::Graph);
            if ($reason instanceof GrantFailureReason) {
                $this->store->pauseGrant($mailbox, $reason);
            } else {
                $this->store->activate($mailbox);
            }
        }
        $host = new MailboxId('g-host');
        $this->store->insertMailbox($host, MailboxProvider::Graph);
        $this->store->pauseByHost($host);
        $this->store->insertMailbox(new MailboxId('i-1'), MailboxProvider::Imap);
        $this->connection->executeStatement("INSERT INTO mail_kit_mailbox (mailbox_id, provider, status, updated_at) VALUES ('x-1', 'fax', 'active', 0)");

        $counts = iterator_to_array((new MailboxConnectionHealthReporter($this->store, ['graph', 'gmail', 'unknown']))->connectionCounts(), false);

        self::assertCount(3, $counts);
        [$microsoft, $google, $imap] = $counts;
        self::assertSame('mail-kit', $microsoft->kit);
        self::assertSame('delegated_mailboxes', $microsoft->kind);
        self::assertSame('microsoft', $microsoft->provider);
        self::assertSame([], $microsoft->credentialKeys);
        self::assertSame([], $microsoft->perTenant);
        self::assertSame(['ok' => 2, 'warning' => 0, 'expired' => 0, 'failing' => 4, 'revoked' => 1, 'unknown' => 1], $microsoft->totals);
        self::assertSame('google', $google->provider);
        self::assertSame(0, $google->count(CredentialStatus::Ok) + $google->count(CredentialStatus::Unknown), 'an enabled provider without mailboxes: zeros');
        self::assertSame('imap', $imap->provider, 'rows of a provider not enabled any more are still counted');
        self::assertSame(1, $imap->count(CredentialStatus::Ok));
    }

    public function testStatusMapping(): void
    {
        self::assertSame(CredentialStatus::Ok, MailboxConnectionHealthReporter::status('active', null));
        self::assertSame(CredentialStatus::Revoked, MailboxConnectionHealthReporter::status('paused_grant', 'revoked'));
        self::assertSame(CredentialStatus::Failing, MailboxConnectionHealthReporter::status('paused_grant', null));
        self::assertSame(CredentialStatus::Unknown, MailboxConnectionHealthReporter::status('paused_host', null));
        self::assertSame(CredentialStatus::Unknown, MailboxConnectionHealthReporter::status('unknown', null));
    }

    public function testTheCountReadInsideAHostTransactionUsesASavepoint(): void
    {
        $this->store->insertMailbox(new MailboxId('g-1'), MailboxProvider::Graph);
        $this->connection->beginTransaction();
        self::assertSame([['provider' => 'graph', 'status' => 'active', 'reason' => null, 'count' => 1]], $this->store->statusCounts());
        self::assertTrue($this->connection->isTransactionActive());

        $this->connection->executeStatement('DROP TABLE mail_kit_mailbox');
        try {
            $this->store->statusCounts();
            self::fail('A missing table must throw.');
        } catch (Throwable) {
        }
        self::assertTrue($this->connection->isTransactionActive());
        $this->connection->rollBack();
    }
}
