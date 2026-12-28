<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\CredentialHealth;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthRow;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthSchemaListener;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthStore;
use Nowo\MailKitBundle\CredentialHealth\TokenEndpointOutcomes;
use Nowo\MailKitBundle\CredentialHealth\TokenOutcome;
use Nowo\MailKitBundle\Tests\Support\Health\HealthDatabase;
use Nowo\MailKitBundle\Tests\Support\Health\SingleConnectionRegistry;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use Nowo\MailKitBundle\Tests\Support\StatementHookMiddleware;
use PHPUnit\Framework\TestCase;
use Throwable;

use function str_starts_with;

/**
 * 2.16.0: the credential health store on a real database (SQLite file; MySQL / MariaDB / PostgreSQL with
 * MAIL_KIT_TEST_DATABASE_URL): throttle, outcome changes, transitions once, sticky terminal states, revocation kept
 * for a success already in flight, reset on a new secret, concurrent first writes and resets interleaved through a
 * statement hook, reads inside a host transaction.
 */
final class CredentialHealthStoreTest extends TestCase
{
    private const KEY = 'graph.app.client_secret.default';

    private const A = 'aaaaaaaaaaaaaaaa';

    private const B = 'bbbbbbbbbbbbbbbb';

    private Connection $connection;

    private CredentialHealthStore $store;

    protected function setUp(): void
    {
        $this->connection = HealthDatabase::connect();
        $this->store      = HealthDatabase::store($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testSameOutcomeIsThrottledAndAChangeIsWrittenAtOnce(): void
    {
        $this->store->recordSuccess(self::KEY, self::A, 1000, 1000);
        $this->store->recordSuccess(self::KEY, self::A, 1030, 1030);
        self::assertSame(1000, $this->row()->lastSuccessAt, 'same outcome within a minute: not written');
        $this->store->recordSuccess(self::KEY, self::A, 1060, 1060);
        self::assertSame(1060, $this->row()->lastSuccessAt);

        self::assertFalse($this->store->recordFailure(self::KEY, self::A, self::invalidClient(), 1061));
        self::assertSame(1061, $this->row()->lastFailureAt, 'a failure after a success: at once');
        $this->store->recordFailure(self::KEY, self::A, self::invalidClient(), 1070);
        self::assertSame(1061, $this->row()->lastFailureAt);
        $this->store->recordFailure(self::KEY, self::A, TokenOutcome::failure(FailureCategory::Auth, '4xx', 'AADSTS7000215'), 1071);
        $row = $this->row();
        self::assertSame(1071, $row->lastFailureAt, 'another code: at once');
        self::assertSame('AADSTS7000215', $row->failureCode);
        self::assertSame('4xx', $row->failureStatusClass);
        self::assertSame('auth', $row->failureCategory);
        self::assertSame(self::A, $row->marker);

        $this->store->recordSuccess(self::KEY, self::A, 1072, 1072);
        self::assertSame(1072, $this->row()->lastSuccessAt, 'a success after a failure: at once');
        self::assertFalse($this->row()->failedLast());
        $this->store->recordFailure(self::KEY, self::A, TokenOutcome::failure(FailureCategory::Auth, '4xx', 'AADSTS7000215'), 1073);
        self::assertTrue($this->row()->failedLast(), 'the same failure again after a success: at once');
    }

    public function testConsecutiveTransportFailuresAreCountedAndResetByAnotherOutcome(): void
    {
        foreach ([1000, 1061, 1122] as $at) {
            $this->store->recordFailure(self::KEY, self::A, TokenEndpointOutcomes::transport(), $at);
        }
        self::assertSame(3, $this->row()->transportFailures);
        self::assertSame('none', $this->row()->failureStatusClass);
        $this->store->recordFailure(self::KEY, self::A, TokenOutcome::failure(FailureCategory::Quota, '4xx'), 1123);
        self::assertSame(0, $this->row()->transportFailures);
        $this->store->recordFailure(self::KEY, self::A, TokenEndpointOutcomes::transport(), 1124);
        $this->store->recordSuccess(self::KEY, self::A, 1125, 1125);
        self::assertSame(0, $this->row()->transportFailures);
    }

    public function testAnExpiredSecretMovesOnceAndStaysUntilASuccess(): void
    {
        $expired = TokenOutcome::failure(FailureCategory::Expired, '4xx', TokenOutcome::ENTRA_SECRET_EXPIRED);
        self::assertTrue($this->store->recordFailure(self::KEY, self::A, $expired, 1000), 'first write: a transition');
        self::assertFalse($this->store->recordFailure(self::KEY, self::A, $expired, 1001));
        self::assertFalse($this->store->recordFailure(self::KEY, self::A, $expired, 1100), 'already expired: no second transition');
        self::assertSame(1100, $this->row()->lastFailureAt, 'the same terminal outcome is still refreshed after a minute');

        $this->store->recordFailure(self::KEY, self::A, TokenEndpointOutcomes::transport(), 1200);
        $this->store->recordFailure(self::KEY, self::A, self::invalidClient(), 1201);
        self::assertSame('expired', $this->row()->failureCategory, 'a later failure of another kind never hides it');
        self::assertSame(1100, $this->row()->lastFailureAt);

        $this->store->recordSuccess(self::KEY, self::A, 1300, 1300);
        self::assertTrue($this->store->recordFailure(self::KEY, self::A, $expired, 1301), 're-armed by the success');

        $disabled = TokenOutcome::failure(FailureCategory::Revoked, '4xx', TokenOutcome::ENTRA_APP_DISABLED);
        self::assertTrue($this->store->recordFailure(self::KEY, self::A, $disabled, 1302), 'expired then revoked: another transition');
        self::assertSame(1302, $this->row()->revokedAt);
        self::assertFalse($this->store->recordFailure(self::KEY, self::A, $expired, 1400), 'revoked stays revoked: no expiry transition');
        self::assertSame('revoked', $this->row()->failureCategory);
    }

    public function testARevocationIsClearedOnlyByASuccessThatStartedAfterIt(): void
    {
        $disabled = TokenOutcome::failure(FailureCategory::Revoked, '4xx', TokenOutcome::ENTRA_APP_DISABLED);
        $this->store->recordSuccess(self::KEY, self::A, 1000, 1000);
        self::assertTrue($this->store->recordFailure(self::KEY, self::A, $disabled, 1100));
        self::assertSame(1100, $this->row()->revokedAt);

        $this->store->recordSuccess(self::KEY, self::A, 1110, 1090);
        self::assertSame(1100, $this->row()->revokedAt, 'a success in flight when the revocation was recorded keeps it');
        self::assertSame(1110, $this->row()->lastSuccessAt);
        $this->store->recordSuccess(self::KEY, self::A, 1111, 1100);
        self::assertSame(1100, $this->row()->revokedAt, 'started in the same second: kept');

        self::assertFalse($this->store->recordFailure(self::KEY, self::A, $disabled, 1120), 'still revoked: no second event');
        self::assertFalse($this->store->recordFailure(self::KEY, self::A, self::invalidClient(), 1121));

        $this->store->recordSuccess(self::KEY, self::A, 1200, 1150);
        self::assertNull($this->row()->revokedAt);
        self::assertTrue($this->store->recordFailure(self::KEY, self::A, $disabled, 1201), 're-armed');
    }

    public function testANewSecretClearsTheRecordedOutcome(): void
    {
        $disabled = TokenOutcome::failure(FailureCategory::Revoked, '4xx', TokenOutcome::ENTRA_APP_DISABLED);
        self::assertTrue($this->store->recordFailure(self::KEY, self::A, $disabled, 1000));

        $this->store->recordSuccess(self::KEY, self::B, 1001, 1001);
        $row = $this->row();
        self::assertSame(self::B, $row->marker);
        self::assertNull($row->revokedAt);
        self::assertNull($row->lastFailureAt);
        self::assertNull($row->failureCategory);
        self::assertSame(1001, $row->lastSuccessAt);

        $expired = TokenOutcome::failure(FailureCategory::Expired, '4xx', TokenOutcome::ENTRA_SECRET_EXPIRED);
        self::assertTrue($this->store->recordFailure(self::KEY, self::A, $expired, 1002), 'the reset itself is the transition');
        $row = $this->row();
        self::assertSame(self::A, $row->marker);
        self::assertNull($row->lastSuccessAt);
        self::assertSame('expired', $row->failureCategory);

        self::assertFalse($this->store->recordFailure(self::KEY, self::B, self::invalidClient(), 1003));
        self::assertSame(self::B, $this->row()->marker);
        self::assertSame('auth', $this->row()->failureCategory);

        // A row written before markers existed (or by hand) is reset too.
        $this->connection->executeStatement('UPDATE ' . $this->store->table() . ' SET secret_marker = NULL');
        $this->store->recordSuccess(self::KEY, self::A, 1004, 1004);
        self::assertSame(self::A, $this->row()->marker);
        self::assertNull($this->row()->lastFailureAt);
    }

    public function testConcurrentFirstWritesReadTheRowAgain(): void
    {
        $other = HealthDatabase::store($this->connection, false);
        $store = $this->hooked(static function (string $sql) use ($other): void {
            if (str_starts_with($sql, 'INSERT INTO')) {
                $other->recordSuccess(self::KEY, self::A, 999, 999);
            }
        });
        $store->recordSuccess(self::KEY, self::A, 1000, 1000);
        self::assertSame(999, $this->row()->lastSuccessAt, 'the other worker inserted first; ours is within the throttle');

        $this->connection->executeStatement('DELETE FROM ' . $this->store->table());
        $store = $this->hooked(static function (string $sql) use ($other): void {
            if (str_starts_with($sql, 'INSERT INTO')) {
                $other->recordSuccess(self::KEY, self::A, 999, 999);
            }
        });
        self::assertFalse($store->recordFailure(self::KEY, self::A, self::invalidClient(), 1000));
        self::assertSame(1000, $this->row()->lastFailureAt, 'the failure is written over the concurrent first success');

        $this->connection->executeStatement('DELETE FROM ' . $this->store->table());
        $store = $this->hooked(static function (string $sql) use ($other): void {
            if (str_starts_with($sql, 'INSERT INTO')) {
                $other->recordFailure(self::KEY, self::A, TokenOutcome::failure(FailureCategory::Expired, '4xx', TokenOutcome::ENTRA_SECRET_EXPIRED), 999);
            }
        });
        self::assertFalse($store->recordFailure(self::KEY, self::A, TokenOutcome::failure(FailureCategory::Expired, '4xx', TokenOutcome::ENTRA_SECRET_EXPIRED), 1000), 'the other worker made the transition');
    }

    public function testConcurrentResetsAndTransitionsHaveOneWinner(): void
    {
        $other = HealthDatabase::store($this->connection, false);
        $this->store->recordSuccess(self::KEY, self::A, 1000, 1000);

        // Both workers see the old marker; the other one resets first (to the same new secret).
        $store = $this->hooked(static function (string $sql) use ($other): void {
            if (str_starts_with($sql, 'UPDATE') && str_contains($sql, 'secret_marker = ?,')) {
                $other->recordSuccess(self::KEY, self::B, 1001, 1001);
            }
        });
        self::assertFalse($store->recordFailure(self::KEY, self::B, self::invalidClient(), 1002));
        self::assertSame(1002, $this->row()->lastFailureAt, 'after the lost reset, the row of the new secret is updated');

        // The other one resets to yet another secret: ours no longer matches and writes nothing.
        $store = $this->hooked(static function (string $sql) use ($other): void {
            if (str_starts_with($sql, 'UPDATE') && str_contains($sql, 'secret_marker = ?,')) {
                $other->recordSuccess(self::KEY, 'cccccccccccccccc', 1003, 1003);
            }
        });
        $store->recordSuccess(self::KEY, self::A, 1004, 1004);
        self::assertSame('cccccccccccccccc', $this->row()->marker);
        self::assertSame(1003, $this->row()->lastSuccessAt);
        $store = $this->hooked(static function (string $sql) use ($other): void {
            if (str_starts_with($sql, 'UPDATE') && str_contains($sql, 'secret_marker = ?,')) {
                $other->recordSuccess(self::KEY, 'eeeeeeeeeeeeeeee', 1005, 1005);
            }
        });
        self::assertFalse($store->recordFailure(self::KEY, 'dddddddddddddddd', TokenOutcome::failure(FailureCategory::Revoked), 1006));
        self::assertSame('eeeeeeeeeeeeeeee', $this->row()->marker, 'a failure for a secret already replaced writes nothing');
        self::assertNull($this->row()->revokedAt);

        // Both read a healthy row; the other one records the expiry first: ours does not move the row again.
        $this->store->recordSuccess(self::KEY, self::A, 1010, 1010);
        $store = $this->hooked(static function (string $sql) use ($other): void {
            if (str_starts_with($sql, 'UPDATE') && str_contains($sql, "NOT (COALESCE(failure_category, '') = 'expired'")) {
                $other->recordFailure(self::KEY, self::A, TokenOutcome::failure(FailureCategory::Expired, '4xx', TokenOutcome::ENTRA_SECRET_EXPIRED), 1011);
            }
        });
        self::assertFalse($store->recordFailure(self::KEY, self::A, TokenOutcome::failure(FailureCategory::Expired, '4xx', TokenOutcome::ENTRA_SECRET_EXPIRED), 1012));
        self::assertSame(1011, $this->row()->lastFailureAt);
    }

    public function testReadsInsideAHostTransactionUseASavepoint(): void
    {
        $this->store->recordSuccess(self::KEY, self::A, 1000, 1000);
        $this->store->recordSuccess('graph.app.client_secret.other', self::A, 1000, 1000);

        $this->connection->beginTransaction();
        $rows = $this->store->rows();
        self::assertSame(['graph.app.client_secret.default', 'graph.app.client_secret.other'], [$rows[0]->key, $rows[1]->key]);
        self::assertTrue($this->connection->isTransactionActive());
        $this->connection->rollBack();

        $this->connection->executeStatement('DROP TABLE ' . $this->store->table());
        $this->connection->beginTransaction();
        try {
            $this->store->rows();
            self::fail('A missing table must throw.');
        } catch (Throwable) {
        }
        self::assertTrue($this->connection->isTransactionActive(), 'the host transaction is still usable');
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT 1'));
        $this->connection->rollBack();
    }

    public function testTheSchemaListenerAddsTheTableForItsConnectionOnly(): void
    {
        $listener = new CredentialHealthSchemaListener($this->store);
        $manager  = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($this->connection);
        $schema = new Schema();
        $listener->postGenerateSchema(new GenerateSchemaEventArgs($manager, $schema));
        self::assertTrue($schema->hasTable($this->store->table()));

        $other = $this->createStub(EntityManagerInterface::class);
        $other->method('getConnection')->willReturn(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $schema = new Schema();
        $listener->postGenerateSchema(new GenerateSchemaEventArgs($other, $schema));
        self::assertFalse($schema->hasTable($this->store->table()));
    }

    public function testSchemaHelpers(): void
    {
        self::assertSame([], $this->store->missingTableSql());
        $schema = new Schema();
        $this->store->defineSchema($schema);
        $this->store->defineSchema($schema);
        self::assertTrue($schema->hasTable(HealthDatabase::PREFIX . 'mail_kit_credential_health'));

        $this->connection->executeStatement('DROP TABLE ' . $this->store->table());
        $sql = $this->store->missingTableSql();
        self::assertNotSame([], $sql);
        $this->store->execute($sql);
        self::assertSame([], $this->store->missingTableSql());
    }

    public function testNothingIsWrittenWithoutASeparateSession(): void
    {
        $logger = new RecordingLogger();
        $memory = new CredentialHealthStore(new SingleConnectionRegistry(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])), null, '', $logger);
        $memory->recordSuccess(self::KEY, self::A, 1000, 1000);
        self::assertFalse($memory->recordFailure(self::KEY, self::A, self::invalidClient(), 1000));
        self::assertTrue($logger->has('allows no separate database session'));

        $logger = new RecordingLogger();
        $same   = HealthDatabase::store($this->connection, false, $logger, static fn (Connection $shared): ?Connection => null);
        self::assertFalse($same->recordFailure(self::KEY, self::A, TokenOutcome::failure(FailureCategory::Revoked), 1000));
        self::assertTrue($logger->has('reported the same database session'));
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame([], $this->store->rows());
    }

    public function testDueRules(): void
    {
        $row = new CredentialHealthRow(self::KEY, self::A, 1000, null);
        self::assertFalse(CredentialHealthStore::successDue($row, 1059, 1059));
        self::assertTrue(CredentialHealthStore::successDue($row, 1060, 1060));
        self::assertTrue(CredentialHealthStore::successDue(new CredentialHealthRow(self::KEY, self::A, 1000, 1000), 1001, 1001), 'failure at the same second wins');
        self::assertTrue(CredentialHealthStore::successDue(new CredentialHealthRow(self::KEY, self::A, 1000, null, null, null, null, 0, 1000), 1001, 1001));
        self::assertFalse(CredentialHealthStore::successDue(new CredentialHealthRow(self::KEY, self::A, 1000, null, null, null, null, 0, 1001), 1002, 1001));

        $failed = new CredentialHealthRow(self::KEY, self::A, null, 1000, 'auth', '4xx', 'invalid_client');
        self::assertFalse(CredentialHealthStore::failureDue($failed, self::invalidClient(), 1059));
        self::assertTrue(CredentialHealthStore::failureDue($failed, self::invalidClient(), 1060));
        self::assertTrue(CredentialHealthStore::failureDue($failed, TokenOutcome::failure(FailureCategory::Auth, '5xx', 'invalid_client'), 1001));
        self::assertTrue(CredentialHealthStore::failureDue($failed, TokenOutcome::failure(FailureCategory::Quota, '4xx', 'invalid_client'), 1001));
        self::assertTrue(CredentialHealthStore::failureDue($failed, TokenOutcome::failure(FailureCategory::Auth, '4xx'), 1001));
    }

    private function row(): CredentialHealthRow
    {
        $rows = $this->store->rows();
        self::assertCount(1, $rows);

        return $rows[0];
    }

    /**
     * A store whose recorded requests run on a connection with a statement hook (one interleaving per test step).
     *
     * @param Closure(string): void $hook called once, before the first matching statement
     */
    private function hooked(Closure $hook): CredentialHealthStore
    {
        $fired         = false;
        $configuration = new Configuration();
        $configuration->setMiddlewares([new StatementHookMiddleware(static function (string $sql) use ($hook, &$fired): void {
            if ($fired) {
                return;
            }
            $hook($sql);
            // One interleaving: the hook is done after the first write statement (it ignores the others).
            $fired = str_starts_with($sql, 'INSERT') || str_starts_with($sql, 'UPDATE');
        })]);

        return HealthDatabase::store($this->connection, false, null, static fn (Connection $shared): Connection => DriverManager::getConnection(HealthDatabase::params(), $configuration)); // @phpstan-ignore argument.type
    }

    private static function invalidClient(): TokenOutcome
    {
        return TokenOutcome::failure(FailureCategory::Auth, '4xx', 'invalid_client');
    }
}
