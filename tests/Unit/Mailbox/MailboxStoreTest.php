<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxStatus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Throwable;

use function hash;
use function str_repeat;
use function strlen;
use function substr;

/**
 * 2.5.0 mailbox store on SQLite: conditional transitions (one winner), lease and rerun, cursor compare-and-set,
 * caught duplicate first rows, hashed client states, the GDPR delete, and savepoints inside a host transaction.
 */
final class MailboxStoreTest extends TestCase
{
    private Connection $connection;

    private MockClock $clock;

    private MailboxStore $store;

    private MailboxId $id;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $registry         = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnection')->willReturn($this->connection);
        $this->clock = new MockClock('2026-11-23 12:00:00 UTC');
        $this->store = new MailboxStore($registry, null, 'app_', $this->clock);
        self::assertNotSame([], $this->store->missingTablesSql());
        $this->store->execute($this->store->missingTablesSql());
        self::assertSame([], $this->store->missingTablesSql());
        $this->id = new MailboxId('mbx-1');
    }

    public function testTransitionsHaveOneWinner(): void
    {
        self::assertNull($this->store->mailbox($this->id));
        self::assertTrue($this->store->insertMailbox($this->id, MailboxProvider::Graph));
        self::assertFalse($this->store->insertMailbox($this->id, MailboxProvider::Graph));
        self::assertSame(MailboxStatus::Active, $this->store->mailbox($this->id)['status'] ?? null);

        self::assertTrue($this->store->pauseGrant($this->id, GrantFailureReason::Revoked));
        self::assertFalse($this->store->pauseGrant($this->id, GrantFailureReason::ConsentMissing));
        self::assertSame(GrantFailureReason::Revoked, $this->store->mailbox($this->id)['reason'] ?? null);
        self::assertFalse($this->store->pauseByHost($this->id));
        self::assertTrue($this->store->activate($this->id));
        self::assertFalse($this->store->activate($this->id));
        self::assertNull($this->store->mailbox($this->id)['reason'] ?? null);
        self::assertTrue($this->store->pauseByHost($this->id));
        self::assertTrue($this->store->activate($this->id));

        $this->connection->executeStatement("UPDATE app_mail_kit_mailbox SET status = 'bogus', reason = 'bogus' WHERE mailbox_id = 'mbx-1'");
        self::assertSame(MailboxStatus::Unknown, $this->store->mailbox($this->id)['status'] ?? null);
    }

    public function testTheAccountIsBoundOnce(): void
    {
        $this->store->insertMailbox($this->id, MailboxProvider::Graph);
        self::assertFalse($this->store->isAccount($this->id, 'acc-1'));
        self::assertTrue($this->store->bindAccount($this->id, 'acc-1'));
        self::assertTrue($this->store->bindAccount($this->id, 'acc-1'));
        self::assertFalse($this->store->bindAccount($this->id, 'acc-2'));
        self::assertTrue($this->store->isAccount($this->id, 'acc-1'));
        self::assertSame(hash('sha256', 'acc-1'), $this->store->mailbox($this->id)['account_hash'] ?? null);
        self::assertFalse($this->store->bindAccount(new MailboxId('none'), 'acc-1'));
    }

    public function testLeaseRerunAndCursorCompareAndSet(): void
    {
        $this->store->ensureCursor($this->id, 'inbox');
        $this->store->ensureCursor($this->id, 'inbox');
        self::assertSame(['cursor' => null, 'version' => 0], $this->store->cursor($this->id, 'inbox'));
        self::assertNull($this->store->cursor($this->id, 'archive'));

        self::assertTrue($this->store->acquireLease($this->id, 'inbox', 'owner-a', 120));
        self::assertFalse($this->store->acquireLease($this->id, 'inbox', 'owner-b', 120));
        $this->store->requestRerun($this->id, 'inbox');

        self::assertTrue($this->store->advanceCursor($this->id, 'inbox', 'owner-a', 0, 'link-1', 120, false));
        self::assertFalse($this->store->advanceCursor($this->id, 'inbox', 'owner-a', 0, 'link-x', 120, false), 'stale version');
        self::assertFalse($this->store->advanceCursor($this->id, 'inbox', 'owner-b', 1, 'link-x', 120, false), 'not the holder');
        self::assertTrue($this->store->advanceCursor($this->id, 'inbox', 'owner-a', 1, 'delta-1', 120, true));
        self::assertSame(['cursor' => 'delta-1', 'version' => 2], $this->store->cursor($this->id, 'inbox'));
        self::assertSame([['folder_key' => 'inbox', 'last_complete_at' => $this->clock->now()->getTimestamp(), 'sync_error' => null, 'sync_error_at' => null]], $this->store->cursors($this->id));

        // A folder error is recorded once per transition and cleared by the next good advance.
        self::assertTrue($this->store->markFolderError($this->id, 'inbox', 'refused'));
        self::assertFalse($this->store->markFolderError($this->id, 'inbox', 'too_large'));
        self::assertSame(['refused', $this->clock->now()->getTimestamp()], [$this->store->cursors($this->id)[0]['sync_error'], $this->store->cursors($this->id)[0]['sync_error_at']]);
        self::assertTrue($this->store->extendLease($this->id, 'inbox', 'owner-a', 120));
        self::assertFalse($this->store->extendLease($this->id, 'inbox', 'owner-b', 120));
        self::assertTrue($this->store->advanceCursor($this->id, 'inbox', 'owner-a', 2, 'delta-2', 120, false));
        self::assertNull($this->store->cursors($this->id)[0]['sync_error']);

        self::assertTrue($this->store->releaseLease($this->id, 'inbox', 'owner-a'), 'a rerun was requested');
        self::assertTrue($this->store->acquireLease($this->id, 'inbox', 'owner-b', 120));
        self::assertFalse($this->store->releaseLease($this->id, 'inbox', 'owner-b'));
        self::assertFalse($this->store->releaseLease($this->id, 'inbox', 'owner-b'), 'not the holder any more');

        // An expired lease is taken over.
        self::assertTrue($this->store->acquireLease($this->id, 'inbox', 'owner-c', 60));
        $this->clock->sleep(61);
        self::assertTrue($this->store->acquireLease($this->id, 'inbox', 'owner-d', 60));

        $this->store->deleteCursor($this->id, 'inbox');
        self::assertSame([], $this->store->cursors($this->id));
    }

    public function testSubscriptionsAreVerifiedByHashedClientState(): void
    {
        $this->store->insertMailbox($this->id, MailboxProvider::Graph);
        $now = $this->clock->now()->getTimestamp();
        $this->store->saveSubscription('sub-1', $this->id, 'inbox', 'state-REDACTED-1', $now + 3600);
        $this->store->saveSubscription('sub-2', $this->id, 'inbox', 'state-REDACTED-2', $now + 3600);
        self::assertSame([['id' => 'sub-2', 'folder_key' => 'inbox', 'expires_at' => $now + 3600]], $this->store->subscriptions($this->id));
        self::assertSame(hash('sha256', 'state-REDACTED-2'), $this->connection->fetchOne('SELECT client_state_hash FROM app_mail_kit_mailbox_subscription'));

        $target = $this->store->verifyNotification('sub-2', 'state-REDACTED-2');
        self::assertNotNull($target);
        self::assertSame(['mbx-1', 'inbox', true], [$target['mailbox']->value, $target['folder'], $target['active']]);
        self::assertNull($this->store->verifyNotification('sub-2', 'wrong'));
        self::assertNull($this->store->verifyNotification('sub-1', 'state-REDACTED-1'));
        self::assertNull($this->store->verifyNotification('unknown', 'state-REDACTED-2'));

        $this->store->pauseByHost($this->id);
        self::assertFalse($this->store->verifyNotification('sub-2', 'state-REDACTED-2')['active'] ?? true);

        $this->store->updateSubscriptionExpiry('sub-2', $now - 1);
        self::assertNull($this->store->verifyNotification('sub-2', 'state-REDACTED-2'), 'expired');
        $this->store->deleteSubscription('sub-2');
        self::assertSame([], $this->store->subscriptions($this->id));
    }

    public function testDeleteMailboxRemovesEveryRow(): void
    {
        $this->store->insertMailbox($this->id, MailboxProvider::Graph);
        $this->store->ensureCursor($this->id, 'inbox');
        $this->store->saveSubscription('sub-1', $this->id, 'inbox', 'state', 2_000_000_000);
        $other = new MailboxId('mbx-2');
        $this->store->insertMailbox($other, MailboxProvider::Graph);

        self::assertSame(3, $this->store->deleteMailbox($this->id));
        self::assertNull($this->store->mailbox($this->id));
        self::assertNotNull($this->store->mailbox($other));
    }

    public function testWritesInsideAHostTransactionUseSavepoints(): void
    {
        $this->connection->beginTransaction();
        self::assertTrue($this->store->insertMailbox($this->id, MailboxProvider::Graph));
        self::assertFalse($this->store->insertMailbox($this->id, MailboxProvider::Graph), 'the duplicate key is caught in a savepoint');
        self::assertTrue($this->store->pauseByHost($this->id));
        $this->connection->commit();
        self::assertSame(MailboxStatus::PausedByHost, $this->store->mailbox($this->id)['status'] ?? null);

        $this->connection->beginTransaction();
        $this->store->execute(['DROP TABLE app_mail_kit_mailbox_cursor']);
        $failed = false;

        try {
            $this->store->ensureCursor($this->id, 'inbox');
        } catch (Throwable) {
            $failed = true;
        }
        self::assertTrue($failed, 'A failed insert is rethrown after the savepoint rollback.');
        self::assertTrue($this->store->pauseGrant(new MailboxId('none'), GrantFailureReason::Revoked) === false);
        $this->connection->rollBack();
    }

    public function testALongFolderErrorIsCutOnATableCreatedBefore2101(): void
    {
        self::assertSame(128, $this->connection->createSchemaManager()->introspectTable('app_mail_kit_mailbox_cursor')->getColumn('sync_error')->getLength());
        $long = 'refused:' . str_repeat('A', 140);
        $this->store->ensureCursor($this->id, 'inbox');
        self::assertTrue($this->store->markFolderError($this->id, 'inbox', $long));
        self::assertSame(substr($long, 0, 128), $this->store->cursors($this->id)[0]['sync_error']);

        // A VARCHAR(32) column answers SQLSTATE 22001 to a longer value (MySQL strict mode, PostgreSQL).
        $written    = [];
        $connected  = true;
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->method('isConnected')->willReturnCallback(static function () use (&$connected): bool {
            return $connected;
        });
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql, array $params) use (&$written): int {
            if (strlen((string) $params[0]) > 32) {
                throw new DriverException(new class('Data too long for column sync_error', '22001') extends AbstractException {}, null);
            }
            $written[] = $params[0];

            return 1;
        });
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnection')->willReturn($connection);
        $legacy = new MailboxStore($registry, null, '', $this->clock);
        self::assertTrue($legacy->markFolderError($this->id, 'inbox', 'refused:ErrorInvalidUrlQueryFilter'));
        self::assertSame(['refused:ErrorInvalidUrlQueryFilt'], $written);

        // Another failure, a short value or a closed connection (lost savepoint) is rethrown.
        $connected = false;
        foreach (['refused:ErrorInvalidUrlQueryFilter'] as $error) {
            try {
                $legacy->markFolderError($this->id, 'inbox', $error);
                self::fail('Expected the failure.');
            } catch (DriverException $failure) {
                self::assertSame('22001', $failure->getSQLState());
            }
        }
        $other = $this->createMock(Connection::class);
        $other->method('isTransactionActive')->willReturn(false);
        $other->method('isConnected')->willReturn(true);
        $other->method('executeStatement')->willThrowException(new DriverException(new class('Deadlock', '40001') extends AbstractException {}, null));
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnection')->willReturn($other);
        $failing = new MailboxStore($registry, null, '', $this->clock);
        foreach (['refused:ErrorInvalidUrlQueryFilter', 'refused'] as $error) {
            try {
                $failing->markFolderError($this->id, 'inbox', $error);
                self::fail('Expected the failure.');
            } catch (DriverException $failure) {
                self::assertSame('40001', $failure->getSQLState());
            }
        }
    }

    public function testAMissingFolderIsAStateOfItsOwn(): void
    {
        $this->store->ensureCursor($this->id, 'inbox');
        $this->store->requestMissingFolderCheck($this->id, 'inbox');
        self::assertNull($this->store->missingFolder($this->id, 'inbox'), 'a folder without that error');
        self::assertTrue($this->store->acquireLease($this->id, 'inbox', 'w1', 60));
        self::assertFalse($this->store->releaseLease($this->id, 'inbox', 'w1'), 'nothing was asked for');

        // Only the lease holder may say so; from another error it is a transition, from itself it is not.
        self::assertTrue($this->store->markFolderError($this->id, 'inbox', 'not_found:x'));
        self::assertTrue($this->store->acquireLease($this->id, 'inbox', 'w2', 60));
        self::assertFalse($this->store->markFolderError($this->id, 'inbox', 'folder_missing:x', 'w1'));
        self::assertTrue($this->store->markFolderError($this->id, 'inbox', 'folder_missing:x', 'w2'));
        self::assertFalse($this->store->markFolderError($this->id, 'inbox', 'folder_missing', 'w2'));
        self::assertTrue($this->store->missingFolder($this->id, 'inbox'), 'a held lease counts as asked for: its answer is not known yet');
        self::assertFalse($this->store->releaseLease($this->id, 'inbox', 'w2'));
        self::assertFalse($this->store->missingFolder($this->id, 'inbox'));

        // A request made while a check runs is still there for the sweep its release enqueues.
        self::assertTrue($this->store->acquireLease($this->id, 'inbox', 'w2', 60));
        $this->store->requestMissingFolderCheck($this->id, 'inbox');
        self::assertTrue($this->store->releaseLease($this->id, 'inbox', 'w2'));
        self::assertTrue($this->store->missingFolder($this->id, 'inbox'));
        self::assertTrue($this->store->acquireLease($this->id, 'inbox', 'w2', 60));

        // A lost cursor keeps the state with its time; a good page clears it.
        $since = $this->store->cursors($this->id)[0]['sync_error_at'];
        self::assertTrue($this->store->advanceCursor($this->id, 'inbox', 'w2', 0, null, 60, false));
        self::assertSame(['folder_missing:x', $since], [$this->store->cursors($this->id)[0]['sync_error'], $this->store->cursors($this->id)[0]['sync_error_at']]);
        self::assertTrue($this->store->advanceCursor($this->id, 'inbox', 'w2', 1, 'c1', 60, false));
        self::assertNull($this->store->missingFolder($this->id, 'inbox'));
        self::assertNull($this->store->cursors($this->id)[0]['sync_error_at']);

        // Any other error is cleared by a lost cursor, as before; and it replaces the missing state.
        self::assertTrue($this->store->markFolderError($this->id, 'inbox', 'folder_missing'));
        self::assertTrue($this->store->markFolderError($this->id, 'inbox', 'refused'));
        self::assertTrue($this->store->advanceCursor($this->id, 'inbox', 'w2', 2, null, 60, false));
        self::assertNull($this->store->cursors($this->id)[0]['sync_error']);
    }

    public function testDefineSchemaSkipsExistingTables(): void
    {
        $schema = new Schema();
        $this->store->defineSchema($schema);
        $this->store->defineSchema($schema);
        self::assertTrue($schema->hasTable('app_mail_kit_mailbox_cursor'));
        self::assertSame('app_mail_kit_mailbox', $this->store->mailboxTable());
        self::assertSame($this->connection, $this->store->connection());
    }
}
