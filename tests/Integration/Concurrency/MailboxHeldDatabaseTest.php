<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Concurrency;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\SchemaConfig;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\MailKitBundle\Mailbox\Engine\SendState;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxStatus;
use Nowo\MailKitBundle\Mailbox\Value\MessageOrigin;
use Nowo\MailKitBundle\Mailbox\Value\PausedMailbox;
use Nowo\MailKitBundle\Tests\Support\HeldTableDocumentation;
use Nowo\TransactionContract\TransientStorageFailure;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Throwable;

use function array_intersect_key;
use function array_key_last;
use function array_map;
use function getenv;
use function is_string;
use function str_repeat;
use function str_starts_with;
use function time;

/**
 * 2.20.0: the work held during a pause on MySQL, MariaDB and PostgreSQL (MAIL_KIT_TEST_DATABASE_URL; skipped on SQLite),
 * with two connections: the documented definition, a hold against a disconnect and against a release, the purge and the
 * list of paused mailboxes. Lock waits are capped at one second.
 */
#[Group('database')]
final class MailboxHeldDatabaseTest extends TestCase
{
    private const PREFIX = 'held_db_';

    private const TABLES = ['mail_kit_mailbox_held', 'mail_kit_mailbox_send_link', 'mail_kit_mailbox_send_writer', 'mail_kit_mailbox_send', 'mail_kit_mailbox_subscription', 'mail_kit_mailbox_cursor', 'mail_kit_mailbox'];

    private Connection $a;

    private Connection $b;

    private MailboxStore $storeA;

    private MailboxStore $storeB;

    private MailboxId $id;

    protected function setUp(): void
    {
        $url = getenv('MAIL_KIT_TEST_DATABASE_URL');
        if (!is_string($url) || $url === '' || str_starts_with($url, 'sqlite')) {
            self::markTestSkipped('Needs MAIL_KIT_TEST_DATABASE_URL on MySQL, MariaDB or PostgreSQL.');
        }
        $params  = (new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql']))->parse($url);
        $this->a = DriverManager::getConnection($params);
        $this->b = DriverManager::getConnection($params);
        foreach ([$this->a, $this->b] as $connection) {
            $connection->executeStatement($connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');
        }
        foreach (self::TABLES as $table) {
            $this->a->executeStatement('DROP TABLE IF EXISTS ' . self::PREFIX . $table);
        }
        $this->storeA = $this->store($this->a);
        $this->storeB = $this->store($this->b);
        $this->storeA->execute($this->storeA->missingTablesSql());
        $this->id = new MailboxId('mbx-held');
        $this->storeA->insertMailbox($this->id, MailboxProvider::Graph);
        $this->storeA->pauseByHost($this->id);
    }

    protected function tearDown(): void
    {
        if (isset($this->a)) {
            $this->a->close();
            $this->b->close();
        }
    }

    public function testTheDocumentedDefinitionIsTheTableOfTheSchemaCommand(): void
    {
        $this->a->executeStatement('DROP TABLE ' . $this->storeA->heldTable());
        foreach (HeldTableDocumentation::statements($this->a->getDatabasePlatform(), self::PREFIX) as $statement) {
            $this->a->executeStatement($statement);
        }
        self::assertSame([], $this->storeA->missingTablesSql());

        $manager = $this->a->createSchemaManager();
        $actual  = $manager->introspectTable($this->storeA->heldTable());
        // doctrine/dbal 3 on MySQL / MariaDB: its comparator drops a column charset equal to the charset of the column's
        // own table, and a Schema without default table options gives the table none, so `CHARACTER SET utf8mb4` of the
        // binary columns counted as a change that is none (the ALTER repeats the same charset and collation). The
        // database's charset and collation as default table options, as a host's schema has them, remove that artefact;
        // doctrine/dbal 4 compares with them already. PostgreSQL has no such option.
        $config = new SchemaConfig();
        $config->setDefaultTableOptions(array_intersect_key($actual->getOptions(), ['charset' => true, 'collation' => true]));
        $schema = new Schema([], [], $config);
        $this->storeA->defineSchema($schema, $this->a);
        $diff = $manager->createComparator()->compareTables($actual, $schema->getTable($this->storeA->heldTable()));
        self::assertTrue($diff->isEmpty(), 'the documented table needs no change');
        self::assertTrue($this->storeA->hold($this->id, 'inbox', 'm1', MessageOrigin::Sync));
    }

    public function testNoIdOutlivesItsMailbox(): void
    {
        // The hold comes first: the disconnect waits for it, then deletes its row too.
        $this->a->beginTransaction();
        self::assertTrue($this->storeA->hold($this->id, 'inbox', 'm1', MessageOrigin::Sync));
        $this->conflict(fn (): int => $this->storeB->deleteMailbox($this->id));
        $this->a->commit();
        self::assertSame(2, $this->storeB->deleteMailbox($this->id));
        self::assertSame(0, $this->rows());

        // The disconnect comes first: the hold waits for it and finds no mailbox.
        $this->storeA->insertMailbox($this->id, MailboxProvider::Graph);
        $this->b->beginTransaction();
        self::assertSame(1, $this->storeB->deleteMailbox($this->id));
        $this->conflict(fn (): ?bool => $this->storeA->hold($this->id, 'inbox', 'm1', MessageOrigin::Sync));
        $this->b->commit();
        self::assertFalse($this->storeA->hold($this->id, 'inbox', 'm1', MessageOrigin::Sync));
        self::assertSame(0, $this->rows());
    }

    public function testADisconnectWaitsForTheSweepAndItsFailureIsTransient(): void
    {
        self::assertTrue($this->storeA->hold($this->id, 'inbox', 'm1', MessageOrigin::Sync));
        $this->storeA->ensureCursor($this->id, 'inbox');
        $this->a->beginTransaction();
        self::assertTrue($this->storeA->acquireLease($this->id, 'inbox', 'sweeper', 120));
        foreach ([false, true] as $inTransaction) {
            if ($inTransaction) {
                $this->b->beginTransaction();
            }

            try {
                $this->storeB->deleteMailbox($this->id);
                self::fail('The sweep holds the cursor.');
            } catch (TransientStorageFailure $failure) {
                self::assertInstanceOf(DriverException::class, $failure->getPrevious());
            }
            if ($inTransaction) {
                $this->b->rollBack();
            }
        }
        $this->a->commit();
        self::assertSame(1, $this->rows());
        self::assertSame(3, $this->storeB->deleteMailbox($this->id), 'cursor, mailbox and held message');
    }

    public function testAMessageHeldAgainDuringItsReleaseIsKept(): void
    {
        self::assertTrue($this->storeA->hold($this->id, 'inbox', 'm1', MessageOrigin::Resync));
        $read = $this->storeA->held($this->id, 'inbox', ['inbox'], 10);
        self::assertSame(['inbox', 'm1', MessageOrigin::Resync], [$read[0]['folder'], $read[0]['message'], $read[0]['origin']]);
        self::assertTrue($this->storeB->hold($this->id, 'inbox', 'm1', MessageOrigin::Resync));
        self::assertFalse($this->storeA->forgetHeld($this->id, $read[0]['hash'], $read[0]['token']), 'another token');
        self::assertSame(1, $this->rows());

        // The release deletes the row in an open transaction (doctrine_transaction): the hold waits, then writes it anew.
        $read = $this->storeA->held($this->id, 'inbox', ['inbox'], 10);
        $this->a->beginTransaction();
        self::assertTrue($this->storeA->forgetHeld($this->id, $read[0]['hash'], $read[0]['token']));
        $this->conflict(fn (): ?bool => $this->storeB->hold($this->id, 'inbox', 'm1', MessageOrigin::Resync));
        $this->a->commit();
        self::assertTrue($this->storeB->hold($this->id, 'inbox', 'm1', MessageOrigin::Resync));
        self::assertSame(1, $this->rows());
    }

    public function testIdsAreComparedExactlyAndUpToTheirFullLength(): void
    {
        $long = str_repeat('A', 511);
        foreach ([$long . 'a', $long . 'b', 'AbC=', 'aBc='] as $message) {
            self::assertTrue($this->storeA->hold($this->id, 'Folder', $message, MessageOrigin::Sync));
        }
        self::assertTrue($this->storeA->hold($this->id, 'folder', 'AbC=', MessageOrigin::Sync));
        self::assertSame(5, $this->rows());
        self::assertCount(4, $this->storeA->held($this->id, 'Folder', ['Folder', 'folder'], 10));
        self::assertCount(5, $this->storeA->held($this->id, 'inbox', ['inbox'], 10), 'folders that are not followed');
    }

    public function testThePurgeKeepsTheSendOfAHeldCopy(): void
    {
        foreach (['key-0000000000001' => 'MSG-1', 'key-0000000000002' => 'MSG-2', 'key-0000000000003' => null] as $key => $message) {
            self::assertTrue($this->storeA->claimSend($this->id, $key, str_repeat('0', 64), 'token'));
            self::assertTrue($this->storeA->updateSend($this->id, $key, 'token', SendState::Drafting, SendState::Sent, ['provider_message_id' => $message]));
        }
        self::assertTrue($this->storeA->hold($this->id, 'sentitems', 'MSG-1', MessageOrigin::SentCopy));
        self::assertTrue($this->storeA->hold($this->id, 'inbox', 'MSG-2', MessageOrigin::Sync), 'a fetch keeps no send');
        self::assertSame(2, $this->storeA->purgeSends(time() + 60));
        self::assertTrue($this->storeA->isSentMessage($this->id, 'MSG-1'));

        // The release renews the send before it forgets the held copy: a purge right after it keeps the row.
        $this->a->executeStatement('UPDATE ' . $this->storeA->sendTable() . ' SET updated_at = 1');
        $this->storeA->renewSentMessage($this->id, 'MSG-1');
        foreach ($this->storeA->held($this->id, 'sentitems', ['inbox', 'sentitems'], 10) as $copy) {
            self::assertTrue($this->storeA->forgetHeld($this->id, $copy['hash'], $copy['token']));
        }
        self::assertSame(0, $this->storeA->purgeSends(time() - 3600));
        self::assertTrue($this->storeA->isSentMessage($this->id, 'MSG-1'));
    }

    public function testThePagesOfThePausedMailboxesFollowTheOrderOfTheDatabase(): void
    {
        $ids = ['mbx-B', 'mbx-a', 'mbx-b', 'mbx-10', 'mbx-9'];
        foreach ($ids as $id) {
            $this->storeA->insertMailbox(new MailboxId($id), MailboxProvider::Graph);
            $this->storeA->pauseByHost(new MailboxId($id));
        }
        $seen  = [];
        $after = null;
        do {
            $page  = $this->storeA->paused(MailboxStatus::PausedByHost, $after, 2);
            $seen  = [...$seen, ...array_map(static fn (PausedMailbox $paused): string => $paused->mailbox->value, $page)];
            $after = $page !== [] ? $page[array_key_last($page)]->mailbox : null;
        } while ($after instanceof MailboxId);
        self::assertEqualsCanonicalizing([...$ids, 'mbx-held'], $seen, 'each one once');
    }

    private function store(Connection $connection): MailboxStore
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnection')->willReturn($connection);

        return new MailboxStore($registry, null, self::PREFIX);
    }

    /**
     * @param Closure(): mixed $write
     */
    private function conflict(Closure $write): void
    {
        try {
            $write();
        } catch (Throwable $failure) {
            self::assertNotSame('', $failure->getMessage());

            return;
        }
        self::fail('The write was expected to wait for the other connection.');
    }

    private function rows(): int
    {
        return (int) $this->a->fetchOne('SELECT COUNT(*) FROM ' . $this->storeA->heldTable());
    }
}
