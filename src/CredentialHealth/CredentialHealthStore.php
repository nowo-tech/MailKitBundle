<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\CredentialHealth;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\CredentialHealthContract\CredentialRevokedEvent;
use Nowo\CredentialHealthContract\FailureCategory;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

use function array_diff;
use function array_fill;
use function array_keys;
use function array_map;
use function array_values;
use function assert;
use function count;
use function implode;
use function in_array;
use function is_numeric;
use function is_string;
use function strtolower;

/**
 * 2.16.0 (credential health): the last token-request outcome of each app client secret MailKit holds, one row per
 * credential in `<prefix>mail_kit_credential_health` (Q-CH-9: the kit's own small table).
 *
 * Writes (REQ-RUNTIME-003; rules of the SlackKit / AuthKit audits ZRB, ZRC, ZRD, ZRF):
 * - **Never in the host's transaction or session**: every recorded token request opens its own connection
 *   ({@see IsolatedConnection}: non-persistent, the primary of a primary / replica connection, auto-commit on, on
 *   MySQL / MariaDB also the server session's `autocommit`, another server session than the host's) and closes it
 *   afterwards. When there can be none (an in-memory SQLite database, a wrapped PDO) or it turns out to be the host's
 *   session (2.17.1: or cannot be told from it while a transaction is open there), nothing is written (logged).
 * - **Read, decide in PHP, conditional write**: one plain (non-locking) `SELECT` of the row; PHP decides whether a write
 *   is due; the write is a conditional `UPDATE` carrying the same conditions (so concurrent writers stay correct), or
 *   for a first outcome an `INSERT` whose duplicate-key failure (a concurrent first write) reads the row again. No
 *   locking read before an insert.
 * - **Throttle**: an outcome change (success after a failure, failure after a success, another category, status class
 *   or code) is written at once; the same outcome again at most once a minute ({@see self::THROTTLE_SECONDS}).
 * - **Transitions**: an expired secret (`AADSTS7000222`) or a withdrawn application (`AADSTS7000112`) is a conditional
 *   `UPDATE` that matches only a row not yet in that state: {@see self::recordFailure()} returns true for the one caller
 *   whose statement moved the row. An expired / revoked state stays until a success or a new secret: a later failure of
 *   another kind is not written over it. A success clears `revoked_at` only when its request started after it, and
 *   clears an expired state only when its request started after the last recorded expiry (2.17.0, audit ZRI-L1: a
 *   success already in flight is not written over it, so it neither hides the expiry nor re-arms the event).
 * - **One event per secret and state** (2.17.0, audit ZRI-L2): the last dispatched {@see CredentialRevokedEvent} is
 *   kept in `event_marker` / `event_category` / `event_at` (never cleared by a new secret). A terminal failure claims
 *   the event with one conditional `UPDATE` of those columns; it wins only when the same secret had no event for that
 *   state since it last worked (expired: a success after the event; revoked: a revocation after the event), or when
 *   the last event was for another marker at least {@see self::EVENT_INTERVAL_SECONDS} ago. Two markers alternating
 *   (a rolling rotation of an expired secret, two `kernel.secret` values, a checker under the live profile) dispatch
 *   at most one event per interval instead of one per alternation. Without the columns (table not yet updated) the
 *   claim fails and the 2.16.0 rule applies (the transition's writer dispatches).
 * - **A new secret clears the row**: the outcome is stored with the credential's marker
 *   ({@see CredentialHealthKeys::marker()}); a write with another marker resets every health column first (conditional
 *   on the old marker), and {@see MailKitCredentialHealthReporter} ignores a row whose marker is not the current one.
 * - **Bounded lock waits**: PostgreSQL runs each statement in a short transaction with `SET LOCAL lock_timeout`
 *   ({@see self::LOCK_TIMEOUT}); MySQL / MariaDB save the session's `innodb_lock_wait_timeout`, set
 *   {@see self::MYSQL_LOCK_WAIT_TIMEOUT} s for the recorded request and restore the saved value.
 *
 * Reads ({@see self::rows()}) run on a connection of their own too (2.17.1), so a failed read never changes the host's
 * connection; on the configured one only when there can be no other session, in a savepoint inside a host transaction. Failures are thrown to the recorder, which logs them. Dates are Unix seconds (BIGINT) on every
 * platform. Stateless: the connection is resolved per call.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final readonly class CredentialHealthStore
{
    /** Unprefixed table name. */
    public const TABLE = 'mail_kit_credential_health';

    /** Seconds during which the same outcome of one credential is not written again. */
    public const THROTTLE_SECONDS = 60;

    /** PostgreSQL `lock_timeout` of a health write. */
    public const LOCK_TIMEOUT = '2s';

    /** MySQL / MariaDB `innodb_lock_wait_timeout` (seconds) of a recorded request. */
    public const MYSQL_LOCK_WAIT_TIMEOUT = 2;

    /** Seconds after an event for one marker before a terminal state of another marker of the same credential dispatches again. */
    public const EVENT_INTERVAL_SECONDS = 86_400;

    /** Columns of the last dispatched event (2.17.0). */
    public const EVENT_COLUMNS = ['event_marker', 'event_category', 'event_at'];

    /** Savepoint of the read inside a host transaction. */
    public const SAVEPOINT = 'nowo_mail_kit_health';

    private const COLUMNS = 'credential_key, secret_marker, last_success_at, last_failure_at, failure_category, failure_status_class, failure_code, transport_failures, revoked_at';

    /** SQL: the row is in an expired state recorded at or after a given request start (a success in flight keeps it). */
    private const EXPIRED_SINCE = "COALESCE(failure_category, '') = 'expired' AND last_failure_at IS NOT NULL AND (last_success_at IS NULL OR last_failure_at >= last_success_at) AND last_failure_at >= ?";

    /** SQL: the row is in a failed state whose category is expired or revoked (sticky until a success or a new secret). */
    private const TERMINAL_STATE = "COALESCE(failure_category, '') IN ('expired', 'revoked') AND last_failure_at IS NOT NULL AND (last_success_at IS NULL OR last_failure_at >= last_success_at)";

    /**
     * @param string|null $connectionName DBAL connection of the table (`health.connection`, null = default)
     * @param string $tablePrefix `doctrine.table_prefix`
     * @param (Closure(Connection): ?Connection)|null $open opens the connection of one recorded request from the
     *                                                      configured one (tests; default {@see IsolatedConnection::open()})
     */
    public function __construct(
        private ManagerRegistry $doctrine,
        private ?string $connectionName = null,
        private string $tablePrefix = '',
        private ?LoggerInterface $logger = null,
        private ?Closure $open = null,
        private RefusalLevel $refusal = new RefusalLevel(),
    ) {
    }

    /**
     * Prefixed table name.
     */
    public function table(): string
    {
        return $this->tablePrefix . self::TABLE;
    }

    /**
     * The configured DBAL connection (resolved per call).
     */
    public function connection(): Connection
    {
        $connection = $this->doctrine->getConnection($this->connectionName);
        assert($connection instanceof Connection);

        return $connection;
    }

    /**
     * Adds the table to a schema (ORM `postGenerateSchema`, the schema command, tests).
     */
    public function defineSchema(Schema $schema): void
    {
        if ($schema->hasTable($this->table())) {
            return;
        }
        $table = $schema->createTable($this->table());
        $table->addColumn('credential_key', 'string', ['length' => 64]);
        $table->addColumn('secret_marker', 'string', ['length' => CredentialHealthKeys::MARKER_LENGTH, 'notnull' => false]);
        $table->addColumn('last_success_at', 'bigint', ['notnull' => false]);
        $table->addColumn('last_failure_at', 'bigint', ['notnull' => false]);
        $table->addColumn('failure_category', 'string', ['length' => 16, 'notnull' => false]);
        $table->addColumn('failure_status_class', 'string', ['length' => 4, 'notnull' => false]);
        $table->addColumn('failure_code', 'string', ['length' => 64, 'notnull' => false]);
        $table->addColumn('transport_failures', 'integer', ['default' => 0]);
        $table->addColumn('revoked_at', 'bigint', ['notnull' => false]);
        $table->addColumn('updated_at', 'bigint');
        $table->addColumn('event_marker', 'string', ['length' => CredentialHealthKeys::MARKER_LENGTH, 'notnull' => false]);
        $table->addColumn('event_category', 'string', ['length' => 16, 'notnull' => false]);
        $table->addColumn('event_at', 'bigint', ['notnull' => false]);
        $table->setPrimaryKey(['credential_key']);
    }

    /**
     * `CREATE TABLE` statements when the table is missing, `ALTER TABLE ... ADD` statements for the columns a later
     * release added (2.17.0: the event columns), else none (the schema command).
     *
     * @return list<string>
     */
    public function missingTableSql(): array
    {
        $connection = $this->connection();
        $schema     = new Schema();
        $this->defineSchema($schema);
        $table    = $schema->getTable($this->table());
        $platform = $connection->getDatabasePlatform();
        $manager  = $connection->createSchemaManager();
        if (!$manager->tablesExist([$this->table()])) {
            return array_values($platform->getCreateTableSQL($table));
        }
        $existing = [];
        foreach ($manager->listTableColumns($this->table()) as $column) {
            $existing[] = strtolower($column->getName());
        }
        $sql = [];
        foreach (array_diff(self::EVENT_COLUMNS, $existing) as $name) {
            $sql[] = 'ALTER TABLE ' . $this->table() . ' ADD ' . ($platform instanceof SQLitePlatform ? 'COLUMN ' : '')
                . $platform->getColumnDeclarationSQL($name, $table->getColumn($name)->toArray());
        }

        return $sql;
    }

    /**
     * Runs SQL statements on the configured connection (the schema command).
     *
     * @param list<string> $statements
     */
    public function execute(array $statements): void
    {
        $connection = $this->connection();
        foreach ($statements as $statement) {
            $connection->executeStatement($statement);
        }
    }

    /**
     * Records a token request that proved the credential works.
     *
     * @param int $now when the request ended (Unix seconds)
     * @param int $startedAt when it started: a revocation recorded at or after it is kept
     */
    public function recordSuccess(string $key, #[SensitiveParameter] string $marker, int $now, int $startedAt): void
    {
        $this->isolated(fn (Connection $connection): bool => $this->writeSuccess($connection, $key, $marker, $now, $startedAt));
    }

    /**
     * Records a token request that failed because of the credential (or transport); true only for the caller that
     * claimed the event of an expired / revoked state (dispatch {@see CredentialRevokedEvent}): at most once per secret
     * and state, and for alternating markers at most once per {@see self::EVENT_INTERVAL_SECONDS}.
     */
    public function recordFailure(string $key, #[SensitiveParameter] string $marker, TokenOutcome $outcome, int $now): bool
    {
        return $this->isolated(fn (Connection $connection): bool => $this->writeFailure($connection, $key, $marker, $outcome, $now)) === true;
    }

    /**
     * Every row, in one `SELECT` on a connection of its own (2.17.1). When there can be none (in-memory SQLite, a wrapped
     * PDO, a driver that shares one session), on the configured one, in a savepoint inside a host transaction, so a
     * failure never aborts it.
     *
     * @return list<CredentialHealthRow>
     */
    public function rows(): array
    {
        $sql        = 'SELECT ' . self::COLUMNS . ' FROM ' . $this->table() . ' ORDER BY credential_key';
        $connection = $this->connection();
        $own        = $this->open($connection);
        if ($own instanceof Connection) {
            try {
                return array_map(self::row(...), $own->fetchAllAssociative($sql));
            } finally {
                $own->close();
            }
        }
        if (!$connection->isTransactionActive()) {
            $rows = $connection->fetchAllAssociative($sql);
        } else {
            $connection->createSavepoint(self::SAVEPOINT);
            try {
                $rows = $connection->fetchAllAssociative($sql);
            } catch (Throwable $failure) {
                $connection->rollbackSavepoint(self::SAVEPOINT);

                throw $failure;
            }
            $connection->releaseSavepoint(self::SAVEPOINT);
        }

        return array_map(self::row(...), $rows);
    }

    /**
     * Whether a success must be written over the stored row (same credential).
     */
    public static function successDue(CredentialHealthRow $row, int $now, int $startedAt): bool
    {
        if ($row->failedLast() && $row->failureCategory === FailureCategory::Expired->value && $row->lastFailureAt >= $startedAt) {
            // Audit ZRI-L1: a success already in flight when the expiry was recorded keeps it.
            return false;
        }

        return $row->lastSuccessAt === null
            || $row->lastSuccessAt <= $now - self::THROTTLE_SECONDS
            || ($row->lastFailureAt !== null && $row->lastFailureAt >= $row->lastSuccessAt)
            || ($row->revokedAt !== null && $row->revokedAt < $startedAt);
    }

    /**
     * Whether a non-transition failure must be written over the stored row (same credential).
     */
    public static function failureDue(CredentialHealthRow $row, TokenOutcome $outcome, int $now): bool
    {
        return !$row->failedLast()
            || $row->lastFailureAt <= $now - self::THROTTLE_SECONDS
            || ($row->failureCategory ?? '') !== ($outcome->category ?? FailureCategory::Other)->value
            || ($row->failureStatusClass ?? '') !== ($outcome->statusClass ?? '')
            || ($row->failureCode ?? '') !== ($outcome->code ?? '');
    }

    /**
     * Runs the writes of one recorded request on a connection of its own, closed afterwards; null (logged) when there
     * can be none.
     *
     * @param Closure(Connection): bool $work
     */
    private function isolated(Closure $work): ?bool
    {
        $shared = $this->connection();
        if (IsolatedConnection::params($shared->getParams()) === null) {
            $this->logger?->debug('Mail Kit credential health outcome not written: the health connection allows no separate database session (in-memory SQLite or a wrapped PDO).');

            return null;
        }
        $connection = $this->open($shared);
        if (!$connection instanceof Connection) {
            $this->refuse();

            return null;
        }
        try {
            if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                return $work($connection);
            }
            // Audit ZRI-L3: the server session commits each statement, also when an init command (PDO
            // MYSQL_ATTR_INIT_COMMAND, mysqli init) turned autocommit off, which DBAL's auto-commit mode cannot see.
            // 2.17.1: never in a session that could be the host's with a transaction open (turning it on commits it).
            $autocommit = $connection->fetchOne('SELECT @@SESSION.autocommit');
            $off        = is_numeric($autocommit) && (int) $autocommit === 0;
            if ($off) {
                if (ServerSession::transactionOpen($connection) !== false && IsolatedConnection::separate($shared, $connection) !== true) {
                    $this->refuse();

                    return null;
                }
                $connection->executeStatement('SET SESSION autocommit = 1');
            }
            // A scoped change of the lock wait: saved, bounded for this request's writes, restored.
            $saved = $connection->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
            $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . self::MYSQL_LOCK_WAIT_TIMEOUT);
            try {
                return $work($connection);
            } finally {
                // Unless the connection was lost: its session is gone, never reconnect for it.
                if ($connection->isConnected()) {
                    $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . (is_numeric($saved) ? (string) (int) $saved : 'DEFAULT'));
                    if ($off) {
                        $connection->executeStatement('SET SESSION autocommit = 0');
                    }
                }
            }
        } finally {
            $connection->close();
        }
    }

    /**
     * A connection of its own from the configured one's parameters; null when there can be none.
     */
    private function open(Connection $shared): ?Connection
    {
        return $this->open instanceof Closure ? ($this->open)($shared) : IsolatedConnection::open($shared);
    }

    private function refuse(): void
    {
        $this->logger?->log($this->refusal->next(), 'Mail Kit credential health outcome not written: the health session is, or could be, the database session of the configured connection.');
    }

    private function writeSuccess(Connection $connection, string $key, #[SensitiveParameter] string $marker, int $now, int $startedAt): bool
    {
        $row = $this->find($connection, $key);
        if (!$row instanceof CredentialHealthRow) {
            if ($this->insert($connection, ['credential_key' => $key, 'secret_marker' => $marker, 'last_success_at' => $now, 'transport_failures' => 0, 'updated_at' => $now])) {
                return false;
            }
            $row = $this->find($connection, $key);
        }
        if ($row instanceof CredentialHealthRow && $row->marker !== $marker) {
            if ($this->reset($connection, $row, $marker, ['last_success_at' => $now], $now)) {
                return false;
            }
            $row = $this->find($connection, $key);
        }
        if (!$row instanceof CredentialHealthRow || $row->marker !== $marker || !self::successDue($row, $now, $startedAt)) {
            return false;
        }
        $this->statement(
            $connection,
            'UPDATE ' . $this->table() . ' SET last_success_at = ?, transport_failures = 0,'
            . ' revoked_at = CASE WHEN revoked_at < ? THEN NULL ELSE revoked_at END, updated_at = ?'
            . ' WHERE credential_key = ? AND secret_marker = ? AND (last_success_at IS NULL OR last_success_at <= ?'
            . ' OR (last_failure_at IS NOT NULL AND last_failure_at >= last_success_at) OR revoked_at < ?)'
            // The same guard in the statement: an expiry a concurrent worker wrote after our request started is kept.
            . ' AND NOT (' . self::EXPIRED_SINCE . ')',
            [$now, $startedAt, $now, $key, $marker, $now - self::THROTTLE_SECONDS, $startedAt, $startedAt],
            [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER],
        );

        return false;
    }

    private function writeFailure(Connection $connection, string $key, #[SensitiveParameter] string $marker, TokenOutcome $outcome, int $now): bool
    {
        $moved    = $this->writeFailureMoved($connection, $key, $marker, $outcome, $now);
        $category = $outcome->category ?? FailureCategory::Other;

        return $outcome->isTerminal() && $this->claimEvent($connection, $key, $marker, $category === FailureCategory::Revoked, $moved, $now);
    }

    /**
     * Audit ZRI-L2: one conditional `UPDATE` of the event columns; true for the one caller whose statement claimed the
     * event. Same secret: once per state until it works again (expired: a success after the event; revoked: a newer
     * revocation). Another secret's marker: once the last event is {@see self::EVENT_INTERVAL_SECONDS} old. No event
     * recorded yet: only the writer that moved the row (no second event for a state reached before 2.17.0). When the
     * statement fails (the event columns are not there yet), the 2.16.0 rule: the writer that moved the row.
     */
    private function claimEvent(Connection $connection, string $key, #[SensitiveParameter] string $marker, bool $revoked, bool $moved, int $now): bool
    {
        $category = $revoked ? FailureCategory::Revoked->value : FailureCategory::Expired->value;
        $state    = $revoked
            ? 'revoked_at IS NOT NULL'
            : "COALESCE(failure_category, '') = 'expired' AND revoked_at IS NULL AND last_failure_at IS NOT NULL AND (last_success_at IS NULL OR last_failure_at >= last_success_at)";
        $rearmed = $revoked ? 'revoked_at > event_at' : '(last_success_at IS NOT NULL AND last_success_at > event_at)';
        try {
            return $this->statement(
                $connection,
                'UPDATE ' . $this->table() . ' SET event_marker = ?, event_category = ?, event_at = ?'
                . ' WHERE credential_key = ? AND secret_marker = ? AND ' . $state
                . ' AND ((event_marker IS NULL AND 1 = ?)'
                . " OR (event_marker = ? AND (COALESCE(event_category, '') <> ? OR " . $rearmed . '))'
                . ' OR (event_marker <> ? AND event_at <= ?))',
                [$marker, $category, $now, $key, $marker, $moved ? 1 : 0, $marker, $category, $marker, $now - self::EVENT_INTERVAL_SECONDS],
                [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER],
            ) === 1;
        } catch (Throwable $e) {
            $this->logger?->debug('Mail Kit credential health event not claimed ({exception_class}); run nowo:mail-kit:health:schema or a migration to add the event columns.', ['bundle' => 'NowoMailKitBundle', 'exception_class' => $e::class]);

            return $moved;
        }
    }

    private function writeFailureMoved(Connection $connection, string $key, #[SensitiveParameter] string $marker, TokenOutcome $outcome, int $now): bool
    {
        $category = $outcome->category ?? FailureCategory::Other;
        $terminal = $outcome->isTerminal();
        $values   = [
            'last_failure_at'      => $now,
            'failure_category'     => $category->value,
            'failure_status_class' => $outcome->statusClass,
            'failure_code'         => $outcome->code,
            'transport_failures'   => $category === FailureCategory::Transport ? 1 : 0,
            'revoked_at'           => $category === FailureCategory::Revoked ? $now : null,
        ];
        $row = $this->find($connection, $key);
        if (!$row instanceof CredentialHealthRow) {
            if ($this->insert($connection, ['credential_key' => $key, 'secret_marker' => $marker] + $values + ['updated_at' => $now])) {
                return $terminal;
            }
            $row = $this->find($connection, $key);
        }
        if ($row instanceof CredentialHealthRow && $row->marker !== $marker) {
            if ($this->reset($connection, $row, $marker, $values, $now)) {
                return $terminal;
            }
            $row = $this->find($connection, $key);
        }
        if (!$row instanceof CredentialHealthRow || $row->marker !== $marker) {
            return false;
        }

        $set    = 'last_failure_at = ?, failure_category = ?, failure_status_class = ?, failure_code = ?';
        $params = [$now, $category->value, $outcome->statusClass, $outcome->code];
        $types  = [ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING];
        $failed = $row->failedLast();
        if ($category === FailureCategory::Expired && $row->revokedAt !== null) {
            // A revoked credential stays revoked (the stronger state) until a success or a new secret.
            return false;
        }
        if ($terminal) {
            $inState = $category === FailureCategory::Revoked ? $row->revokedAt !== null : $failed && $row->failureCategory === FailureCategory::Expired->value;
            if (!$inState) {
                // The transition: the same condition again in the UPDATE, so of two workers that both read the row
                // before either wrote, only one moves it (and dispatches).
                $revoked = $category === FailureCategory::Revoked;
                $moved   = $this->statement(
                    $connection,
                    'UPDATE ' . $this->table() . ' SET ' . $set . ', transport_failures = 0' . ($revoked ? ', revoked_at = ?' : '') . ', updated_at = ?'
                    . ' WHERE credential_key = ? AND secret_marker = ? AND '
                    . ($revoked ? 'revoked_at IS NULL' : "revoked_at IS NULL AND NOT (COALESCE(failure_category, '') = 'expired' AND last_failure_at IS NOT NULL AND (last_success_at IS NULL OR last_failure_at >= last_success_at))"),
                    [...$params, ...($revoked ? [$now] : []), $now, $key, $marker],
                    [...$types, ...($revoked ? [ParameterType::INTEGER] : []), ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING],
                );

                return $moved === 1;
            }
        }
        if (!$terminal && $failed && in_array($row->failureCategory, [FailureCategory::Expired->value, FailureCategory::Revoked->value], true)) {
            // An expired / revoked credential stays so until a success or a new secret.
            return false;
        }
        if (!self::failureDue($row, $outcome, $now)) {
            return false;
        }
        $transport = $values['transport_failures'];
        $this->statement(
            $connection,
            'UPDATE ' . $this->table() . ' SET ' . $set . ', transport_failures = transport_failures * ? + ?, updated_at = ?'
            . ' WHERE credential_key = ? AND secret_marker = ? AND (last_failure_at IS NULL OR last_failure_at <= ?'
            . ' OR (last_success_at IS NOT NULL AND last_success_at > last_failure_at)'
            . " OR COALESCE(failure_category, '') <> ? OR COALESCE(failure_status_class, '') <> ? OR COALESCE(failure_code, '') <> ?)"
            // The same guard in the statement: an expired / revoked state a concurrent worker wrote after our read is kept.
            . ($terminal ? '' : ' AND NOT (' . self::TERMINAL_STATE . ')'),
            [...$params, $transport, $transport, $now, $key, $marker, $now - self::THROTTLE_SECONDS, $category->value, $outcome->statusClass ?? '', $outcome->code ?? ''],
            [...$types, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );

        return false;
    }

    /**
     * Replaces an outcome recorded for another credential (a new secret, tenant or client id): every health column is
     * cleared and the given ones are set, conditional on the marker read, so of two workers only one resets.
     *
     * @param array<string, int|string|null> $values
     */
    private function reset(Connection $connection, CredentialHealthRow $row, #[SensitiveParameter] string $marker, array $values, int $now): bool
    {
        $columns = ['secret_marker' => $marker, 'last_success_at' => null, 'last_failure_at' => null, 'failure_category' => null, 'failure_status_class' => null, 'failure_code' => null, 'transport_failures' => 0, 'revoked_at' => null];
        $columns = $values + $columns + ['updated_at' => $now];
        $set     = [];
        $params  = [];
        foreach ($columns as $column => $value) {
            $set[]    = $column . ' = ?';
            $params[] = $value;
        }
        $params[] = $row->key;
        if ($row->marker !== null) {
            $params[] = $row->marker;
        }

        return $this->statement(
            $connection,
            'UPDATE ' . $this->table() . ' SET ' . implode(', ', $set) . ' WHERE credential_key = ? AND ' . ($row->marker !== null ? 'secret_marker = ?' : 'secret_marker IS NULL'),
            $params,
            [],
        ) === 1;
    }

    /**
     * The stored row of a credential, by a plain (non-locking) read.
     */
    private function find(Connection $connection, string $key): ?CredentialHealthRow
    {
        $row = $connection->fetchAssociative('SELECT ' . self::COLUMNS . ' FROM ' . $this->table() . ' WHERE credential_key = ?', [$key], [ParameterType::STRING]);

        return $row !== false ? self::row($row) : null;
    }

    /**
     * Inserts a first row; false when a concurrent writer inserted it first (duplicate key).
     *
     * @param array<string, int|string|null> $row
     */
    private function insert(Connection $connection, #[SensitiveParameter] array $row): bool
    {
        try {
            $this->statement(
                $connection,
                'INSERT INTO ' . $this->table() . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')',
                array_values($row),
                [],
            );
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * One auto-committed statement, on PostgreSQL in a transaction of its own with a short `lock_timeout`; the number
     * of rows it changed.
     *
     * @param list<int|string|null> $params
     * @param list<ParameterType> $types
     */
    private function statement(Connection $connection, string $sql, #[SensitiveParameter] array $params, array $types): int
    {
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return (int) $connection->executeStatement($sql, $params, $types);
        }

        return (int) $connection->transactional(static function (Connection $c) use ($sql, $params, $types): int {
            $c->executeStatement("SET LOCAL lock_timeout = '" . self::LOCK_TIMEOUT . "'");

            return (int) $c->executeStatement($sql, $params, $types);
        });
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function row(array $row): CredentialHealthRow
    {
        return new CredentialHealthRow(
            self::text($row['credential_key'] ?? null) ?? '',
            self::text($row['secret_marker'] ?? null),
            self::int($row['last_success_at'] ?? null),
            self::int($row['last_failure_at'] ?? null),
            self::text($row['failure_category'] ?? null),
            self::text($row['failure_status_class'] ?? null),
            self::text($row['failure_code'] ?? null),
            self::int($row['transport_failures'] ?? null) ?? 0,
            self::int($row['revoked_at'] ?? null),
        );
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
