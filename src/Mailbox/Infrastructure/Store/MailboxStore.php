<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Infrastructure\Store;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use Nowo\MailKitBundle\Concurrency\SavepointWrites;
use Nowo\MailKitBundle\Doctrine\ExactCollation;
use Nowo\MailKitBundle\Mailbox\Engine\SendState;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Service\MailboxWriterPersonalDataInterface;
use Nowo\MailKitBundle\Mailbox\Service\PausedMailboxesInterface;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxStatus;
use Nowo\MailKitBundle\Mailbox\Value\MessageOrigin;
use Nowo\MailKitBundle\Mailbox\Value\OnBehalfOf;
use Nowo\MailKitBundle\Mailbox\Value\PausedMailbox;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Clock\NativeClock;
use Throwable;

use function array_chunk;
use function array_fill;
use function array_keys;
use function array_map;
use function array_values;
use function assert;
use function bin2hex;
use function count;
use function hash;
use function hash_equals;
use function implode;
use function in_array;
use function is_numeric;
use function is_string;
use function max;
use function random_bytes;
use function str_starts_with;
use function strlen;
use function substr;

use const DATE_ATOM;

/**
 * Sync state of the delegated mailboxes (2.5.0, design section 16), through DBAL on the configured connection
 * (resolved per call; never the host's entity manager, never a flush):
 *
 * - `<prefix>mail_kit_mailbox`: status, grant-failure reason, SHA-256 of the provider account id;
 * - `<prefix>mail_kit_mailbox_cursor`: per followed folder the provider cursor (delta link), its version, the sweep
 *   lease (owner, until), the `rerun` flag, the end of the last complete sweep and the folder's sync error;
 * - `<prefix>mail_kit_mailbox_subscription`: change-notification subscriptions per folder with the **SHA-256 of the
 *   client state** only;
 * - `<prefix>mail_kit_mailbox_send` (2.5.0 part 2): one row per idempotency key of a send ({@see SendState}), with the
 *   SHA-256 of the message description, the claim token of the current holder and the provider ids once known;
 * - `<prefix>mail_kit_mailbox_send_writer` (2.11.0): the writer of a send made on the owner's behalf (host user id,
 *   display name and, once the send is purged, the provider id of the sent message), only written when a send names a
 *   writer. Kept while the message exists: the send purge keeps the writer of a sent message (it copies the provider id
 *   onto the writer row first) and deletes only the writers of sends that never got one; the writer goes with an
 *   erasure ({@see MailboxWriterPersonalDataInterface}), `disconnect()`, the message reported deleted from the mailbox
 *   ({@see forgetWriterOfMessage()}) or `mailboxes.send.writer_retention` ({@see purgeWriters()});
 * - `<prefix>mail_kit_mailbox_send_link` (2.11.0, audit ZFX-M2 / V-M1): the tracked URL (and its SHA-256), the original
 *   URL and the tracking send id of each link a tracked send rewrote, so any synced message quoting it reaches the sink
 *   with the original links; kept for `tracking.retention` (as its tracking row), deleted by the tracking erasure of
 *   the recipient and by `disconnect()`;
 * - `<prefix>mail_kit_mailbox_held` (2.19.0): the fetches and sent copies that met a pause (folder, provider message id
 *   and origin), queued again by the sweep after the resume ({@see hold()}, {@see held()}); deleted then and by
 *   `disconnect()`.
 *
 * No table holds an address, a subject, a body, a token or a recipient (the writer table holds the writer's id and name). Every state change is one conditional
 * statement (REQ-RUNTIME-003): first rows are inserted with a caught duplicate key, status transitions and the lease
 * are conditional updates, the cursor advances by compare-and-set on its version and the lease owner. Inside an open
 * host transaction each statement runs in a savepoint ({@see SavepointWrites}); multi-statement swaps run through
 * transaction-doctrine. Times are UNIX seconds (BIGINT).
 */
final class MailboxStore implements MailboxWriterPersonalDataInterface, PausedMailboxesInterface
{
    /** Unprefixed table names. */
    public const MAILBOX_TABLE = 'mail_kit_mailbox';

    public const CURSOR_TABLE = 'mail_kit_mailbox_cursor';

    public const SUBSCRIPTION_TABLE = 'mail_kit_mailbox_subscription';

    public const SEND_TABLE = 'mail_kit_mailbox_send';

    /** 2.11.0: writers of sends made on behalf. */
    public const WRITER_TABLE = 'mail_kit_mailbox_send_writer';

    /** 2.11.0 (audit ZFX-M2): tracked link => original link of a tracked send, to restore its sent copy. */
    public const LINK_TABLE = 'mail_kit_mailbox_send_link';

    /** 2.19.0: fetches and sent copies that wait for the end of a pause. */
    public const HELD_TABLE = 'mail_kit_mailbox_held';

    /** Width of the cursor's `sync_error` column since 2.10.1: the longest folder sync error stored. */
    public const SYNC_ERROR_LENGTH = 128;

    /** Width of `sync_error` in tables created before 2.10.1 (a longer error is cut to it there). */
    public const LEGACY_SYNC_ERROR_LENGTH = 32;

    /** Columns a send transition may set besides the status. */
    private const SEND_COLUMNS = ['provider_message_id', 'internet_message_id', 'thread_id', 'reason', 'sent_at'];

    private const SAVEPOINT = 'nowo_mail_kit_mailbox';

    /** Settled rows that still name a draft: the cut-off, `released` and `failed`. */
    private const ORPHAN_DRAFTS = 'updated_at < ? AND status IN (?, ?) AND provider_message_id IS NOT NULL';

    /** Send states a purge deletes past the retention. */
    private const SETTLED = [SendState::Sent->value, SendState::Failed->value, SendState::Unknown->value, SendState::Released->value];

    /** Mailboxes per page of a dry run (2.19.0). */
    private const PREVIEW_PAGE = 500;

    /** SQL test of the `folder_missing` state, with or without a provider code (2.13.0). */
    private const IS_MISSING = "SUBSTR(sync_error, 1, 14) = '" . MailboxProviderFailure::FOLDER_MISSING . "'";

    /**
     * @param string|null $connectionName DBAL connection (null = default)
     * @param string $tablePrefix `doctrine.table_prefix`
     */
    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly ?string $connectionName = null,
        private readonly string $tablePrefix = '',
        private readonly ?ClockInterface $clock = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Prefixed name of the mailbox table.
     */
    public function mailboxTable(): string
    {
        return $this->tablePrefix . self::MAILBOX_TABLE;
    }

    /**
     * Prefixed name of the cursor table.
     */
    public function cursorTable(): string
    {
        return $this->tablePrefix . self::CURSOR_TABLE;
    }

    /**
     * Prefixed name of the subscription table.
     */
    public function subscriptionTable(): string
    {
        return $this->tablePrefix . self::SUBSCRIPTION_TABLE;
    }

    /**
     * Prefixed name of the send table (2.5.0 part 2).
     */
    public function sendTable(): string
    {
        return $this->tablePrefix . self::SEND_TABLE;
    }

    /**
     * Prefixed name of the writer table (2.11.0).
     */
    public function writerTable(): string
    {
        return $this->tablePrefix . self::WRITER_TABLE;
    }

    /**
     * Prefixed name of the tracked-link table (2.11.0).
     */
    public function linkTable(): string
    {
        return $this->tablePrefix . self::LINK_TABLE;
    }

    /**
     * Prefixed name of the held-work table (2.19.0).
     */
    public function heldTable(): string
    {
        return $this->tablePrefix . self::HELD_TABLE;
    }

    /**
     * Replaces the tracked links of a key (2.11.0, audit ZFX-M2) in one transaction: every attempt of a key rewrites its
     * links again, and only the attempt actually sent must be restorable. Called only with links (audit ZFX-V-L3): an
     * earlier attempt's rows name tracking URLs that were never delivered, so they are harmless until the retention.
     *
     * @param string $sendId tracking send id of the body (the tracking erasure deletes its links, audit ZFX-V-L2)
     * @param non-empty-array<string, string> $links tracked URL => original URL
     */
    public function recordTrackedLinks(MailboxId $mailbox, string $key, string $sendId, array $links): void
    {
        $connection = $this->connection();
        $now        = $this->now();
        // @igor-ignore - Closure runs synchronously inside run(); it is not stored on the service.
        DoctrineTransactionRunner::forConnection($connection, null, $this->logger)->run(function () use ($connection, $mailbox, $key, $sendId, $links, $now): void {
            $connection->executeStatement('DELETE FROM ' . $this->linkTable() . ' WHERE mailbox_id = ? AND idempotency_key = ?', [$mailbox->value, $key]);
            $position = 0;
            foreach ($links as $tracked => $original) {
                $connection->insert($this->linkTable(), [
                    'mailbox_id'      => $mailbox->value,
                    'idempotency_key' => $key,
                    'position'        => ++$position,
                    'tracked_hash'    => hash('sha256', (string) $tracked),
                    'tracked_url'     => (string) $tracked,
                    'original_url'    => $original,
                    'send_id'         => $sendId,
                    'recorded_at'     => $now,
                ]);
            }
        });
    }

    /**
     * The original URL of each of `$urls` that a tracked send of this mailbox rewrote (2.11.0, audit ZFX-V-M1: looked up
     * by the tracked URL itself, so any message that quotes or files the send is restored while the rows are kept);
     * tracked URL => original URL. Empty without URLs or without the table (one table check per call).
     *
     * @param list<string> $urls candidate URLs found in a message
     *
     * @return array<string, string>
     */
    public function linksFor(MailboxId $mailbox, array $urls): array
    {
        if ($urls === [] || !$this->tableExists($this->linkTable())) {
            return [];
        }
        $wanted = [];
        foreach ($urls as $url) {
            $wanted[hash('sha256', $url)] = $url;
        }
        $links = [];
        foreach (array_chunk(array_keys($wanted), 500) as $chunk) {
            foreach ($this->connection()->fetchAllAssociative(
                'SELECT tracked_url, original_url FROM ' . $this->linkTable() . ' WHERE mailbox_id = ? AND tracked_hash IN (?)',
                [$mailbox->value, $chunk],
                [ParameterType::STRING, ArrayParameterType::STRING],
            ) as $row) {
                // Exact match re-checked in PHP (the hash only narrows the rows).
                if (in_array($row['tracked_url'], $wanted, true)) {
                    $links[(string) $row['tracked_url']] = (string) $row['original_url'];
                }
            }
        }

        return $links;
    }

    /**
     * Deletes the tracked links of these tracking send ids (2.11.0, audit ZFX-V-L2: the tracking erasure of a
     * recipient); returns how many. 0 without the table.
     *
     * @param list<string> $sendIds
     */
    public function forgetTrackedLinks(array $sendIds): int
    {
        if ($sendIds === [] || !$this->tableExists($this->linkTable())) {
            return 0;
        }
        $deleted = 0;
        foreach (array_chunk($sendIds, 500) as $chunk) {
            $deleted += (int) $this->connection()->executeStatement('DELETE FROM ' . $this->linkTable() . ' WHERE send_id IN (?)', [$chunk], [ArrayParameterType::STRING]);
        }

        return $deleted;
    }

    /**
     * Deletes the tracked links recorded before `$before` (2.11.0: `tracking.retention`, the life of their tracking
     * row, audit ZFX-V-M1); returns how many. 0 without the table. 2.11.1 (audit ZGM-I4): in batches of the `$batch`
     * oldest rows (at least 1, audit ZGQ-I2; by `recorded_at`, audit ZGQ-I3), one `DELETE` per send of the batch through
     * the savepoint write path, so no single statement covers the whole table; it stops at a batch that deletes nothing
     * (rows already deleted by a concurrent purge, audit ZGR-I1).
     *
     * 2.17.0 (LH-PURGE-HOOKS): each batch is one unit of work: its rows are locked, the run's hold hook is asked once
     * for the batch's mailboxes, and the links of a kept mailbox stay (counted on `$run`; the next batches skip it).
     *
     * @param int $before UNIX seconds
     * @param MailboxPurgeRun|null $run the run's hold hook and counters (null: keeps nothing)
     */
    public function purgeTrackedLinks(int $before, int $batch = 500, ?MailboxPurgeRun $run = null): int
    {
        if (!$this->tableExists($this->linkTable())) {
            return 0;
        }
        $run ??= new MailboxPurgeRun();
        $batch      = max(1, $batch);
        $connection = $this->connection();
        $deleted    = 0;
        $held       = [];

        [$only, $onlyArgs] = $this->onlyMailbox($run);
        do {
            $exclude = array_keys($held);
            $rows    = $connection->fetchAllAssociative(
                $connection->getDatabasePlatform()->modifyLimitQuery('SELECT mailbox_id, idempotency_key FROM ' . $this->linkTable() . ' WHERE recorded_at < ?' . $only . ($exclude !== [] ? ' AND mailbox_id NOT IN (' . $this->marks($exclude) . ')' : '') . ' ORDER BY recorded_at', $batch),
                [$before, ...$onlyArgs, ...array_map('strval', $exclude)],
            );
            $batchDeleted = 0;
            $newlyHeld    = [];
            if ($rows !== []) {
                // @igor-ignore - Closure runs synchronously inside run(); it is not stored on the service.
                DoctrineTransactionRunner::forConnection($connection, null, $this->logger)->run(function () use ($connection, $rows, $before, $run, &$batchDeleted, &$newlyHeld): void {
                    $batchDeleted = 0;
                    $locked       = $this->lockKeys($connection, $this->linkTable(), $rows, 'recorded_at < ?', [$before]);
                    $newlyHeld    = $run->held($this->mailboxesOf($locked), $connection);
                    foreach ($locked as [$mailbox, $key]) {
                        if (!isset($newlyHeld[$mailbox])) {
                            $batchDeleted += $this->write('DELETE FROM ' . $this->linkTable() . ' WHERE mailbox_id = ? AND idempotency_key = ? AND recorded_at < ?', [$mailbox, $key, $before]);
                        }
                    }
                    if ($newlyHeld !== []) {
                        $run->keep(MailboxPurgeRun::LINKS, $this->countIn($connection, $this->linkTable(), 'recorded_at < ?', [$before], array_keys($newlyHeld)));
                    }
                });
            }
            $deleted += $batchDeleted;
            $held += $newlyHeld;
            // A batch that deletes nothing and keeps no new mailbox ends the purge (audit ZGR-I1): inside a REPEATABLE
            // READ host transaction a concurrent purge may have deleted rows this snapshot still reads; the next run
            // takes the rest.
        } while (count($rows) === $batch && ($batchDeleted > 0 || $newlyHeld !== []));

        return $deleted;
    }

    /**
     * The mailbox row, or null.
     *
     * @return array{provider: string, status: MailboxStatus, reason: GrantFailureReason|null, account_hash: string|null}|null
     */
    public function mailbox(MailboxId $mailbox): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT provider, status, reason, account_hash FROM ' . $this->mailboxTable() . ' WHERE mailbox_id = ?', [$mailbox->value]);
        if ($row === false) {
            return null;
        }

        return [
            'provider'     => is_string($row['provider'] ?? null) ? $row['provider'] : '',
            'status'       => MailboxStatus::tryFrom(is_string($row['status'] ?? null) ? $row['status'] : '') ?? MailboxStatus::Unknown,
            'reason'       => GrantFailureReason::tryFrom(is_string($row['reason'] ?? null) ? $row['reason'] : ''),
            'account_hash' => is_string($row['account_hash'] ?? null) && $row['account_hash'] !== '' ? $row['account_hash'] : null,
        ];
    }

    /**
     * Inserts an active mailbox row; false when it exists already (caught duplicate key, never check-then-insert).
     */
    public function insertMailbox(MailboxId $mailbox, MailboxProvider $provider): bool
    {
        return SavepointWrites::insertOnce($this->connection(), self::SAVEPOINT, $this->mailboxTable(), [
            'mailbox_id'   => $mailbox->value,
            'provider'     => $provider->value,
            'status'       => MailboxStatus::Active->value,
            'reason'       => null,
            'account_hash' => null,
            'updated_at'   => $this->now(),
        ]);
    }

    /**
     * Paused → active (one conditional statement); true when this call made the transition.
     */
    public function activate(MailboxId $mailbox): bool
    {
        return $this->write('UPDATE ' . $this->mailboxTable() . ' SET status = ?, reason = NULL, updated_at = ? WHERE mailbox_id = ? AND status IN (?, ?)', [
            MailboxStatus::Active->value, $this->now(), $mailbox->value, MailboxStatus::PausedByHost->value, MailboxStatus::PausedGrant->value,
        ]) === 1;
    }

    /**
     * Active → paused by the host; true when this call made the transition. One unit of work, as {@see deleteMailbox()}
     * (2.19.0): a host calls both in the transaction that erases an account, and a lock conflict has one class.
     *
     * @throws TransientStorageFailure on a deadlock or a lock wait timeout (nothing was written)
     */
    public function pauseByHost(MailboxId $mailbox): bool
    {
        $connection = $this->connection();

        // @igor-ignore - Closure runs synchronously inside run(); it is not stored on the service.
        return DoctrineTransactionRunner::forConnection($connection, null, $this->logger)->run(fn (): int => (int) $connection->executeStatement('UPDATE ' . $this->mailboxTable() . ' SET status = ?, updated_at = ? WHERE mailbox_id = ? AND status = ?', [
            MailboxStatus::PausedByHost->value, $this->now(), $mailbox->value, MailboxStatus::Active->value,
        ])) === 1;
    }

    /**
     * Active → paused by a grant failure; true for exactly one caller of all concurrent ones (it dispatches the event).
     */
    public function pauseGrant(MailboxId $mailbox, GrantFailureReason $reason): bool
    {
        return $this->write('UPDATE ' . $this->mailboxTable() . ' SET status = ?, reason = ?, updated_at = ? WHERE mailbox_id = ? AND status = ?', [
            MailboxStatus::PausedGrant->value, $reason->value, $this->now(), $mailbox->value, MailboxStatus::Active->value,
        ]) === 1;
    }

    /**
     * {@inheritDoc}
     *
     * `updated_at` is only written by a change of status, so it is the start of the pause.
     */
    public function paused(MailboxStatus $status = MailboxStatus::PausedByHost, ?MailboxId $after = null, int $limit = 100): array
    {
        if ($status !== MailboxStatus::PausedByHost && $status !== MailboxStatus::PausedGrant) {
            throw new InvalidArgumentException('The status must be a pause: paused_host or paused_grant.');
        }
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('The limit must be between 1 and 500.');
        }
        $connection = $this->connection();
        $paused     = [];
        foreach ($connection->fetchAllAssociative(
            $connection->getDatabasePlatform()->modifyLimitQuery('SELECT mailbox_id, updated_at FROM ' . $this->mailboxTable() . ' WHERE status = ?' . ($after instanceof MailboxId ? ' AND mailbox_id > ?' : '') . ' ORDER BY mailbox_id', $limit),
            [$status->value, ...($after instanceof MailboxId ? [$after->value] : [])],
        ) as $row) {
            $paused[] = new PausedMailbox(new MailboxId((string) $row['mailbox_id']), $status, new DateTimeImmutable('@' . (int) $row['updated_at']));
        }

        return $paused;
    }

    /**
     * Keeps a fetch or a sent copy that met a pause (2.19.0) until a sweep queues it again: true when it is kept, false
     * when MailKit no longer has the mailbox (nothing is written), null without the table.
     *
     * One transaction that first locks the mailbox row, which {@see deleteMailbox()} deletes before the held ones: no row
     * can outlive its mailbox.
     * The status is not asked: work held just after a resume is queued by the next sweep. A row that exists already gets
     * a new token, so a release that read it before does not delete it ({@see forgetHeld()}).
     *
     * @throws RuntimeException when the row changed under every try (Messenger retries the message)
     */
    public function hold(MailboxId $mailbox, string $folder, string $messageId, MessageOrigin $origin): ?bool
    {
        if (!$this->tableExists($this->heldTable())) {
            return null;
        }
        $connection = $this->connection();
        // A sent copy and a sync of one message are two pieces of work; `sync` and `resync` are the same one.
        $hash = hash('sha256', ($origin === MessageOrigin::SentCopy ? 'sent_copy' : 'fetch') . "\n" . $folder . "\n" . $messageId);

        // @igor-ignore - Closure runs synchronously inside run(); it is not stored on the service.
        return DoctrineTransactionRunner::forConnection($connection, null, $this->logger)->run(function () use ($connection, $mailbox, $folder, $messageId, $origin, $hash): bool {
            if (!$this->lockMailbox($connection, $mailbox)) {
                return false;
            }
            for ($i = 0; $i < 3; ++$i) {
                $token = bin2hex(random_bytes(16));
                if (SavepointWrites::insertOnce($connection, self::SAVEPOINT, $this->heldTable(), [
                    'mailbox_id' => $mailbox->value,
                    'work_hash'  => $hash,
                    'folder_key' => $folder,
                    'message_id' => $messageId,
                    'origin'     => $origin->value,
                    'hold_token' => $token,
                    'held_at'    => $this->now(),
                ]) || $this->write('UPDATE ' . $this->heldTable() . ' SET hold_token = ? WHERE mailbox_id = ? AND work_hash = ?', [$token, $mailbox->value, $hash]) === 1) {
                    return true;
                }
            }

            throw new RuntimeException('The held mailbox message changed under every try.');
        });
    }

    /**
     * The oldest held work a sweep of `$folder` queues again (2.19.0): its own, and that of folders outside `$followed`
     * (a sent copy when Sent Items is not followed). Empty without the table.
     *
     * @param list<string> $followed keys of the followed folders
     *
     * @return list<array{hash: string, token: string, folder: string, message: string, origin: MessageOrigin}>
     */
    public function held(MailboxId $mailbox, string $folder, array $followed, int $limit): array
    {
        if (!$this->tableExists($this->heldTable())) {
            return [];
        }
        $connection = $this->connection();
        $held       = [];
        foreach ($connection->fetchAllAssociative(
            $connection->getDatabasePlatform()->modifyLimitQuery('SELECT work_hash, hold_token, folder_key, message_id, origin FROM ' . $this->heldTable() . ' WHERE mailbox_id = ? AND (folder_key = ?' . ($followed !== [] ? ' OR folder_key NOT IN (' . $this->marks($followed) . ')' : '') . ') ORDER BY held_at, work_hash', $limit),
            [$mailbox->value, $folder, ...$followed],
        ) as $row) {
            $held[] = [
                'hash'    => (string) $row['work_hash'],
                'token'   => (string) $row['hold_token'],
                'folder'  => (string) $row['folder_key'],
                'message' => (string) $row['message_id'],
                'origin'  => MessageOrigin::tryFrom((string) $row['origin']) ?? MessageOrigin::Sync,
            ];
        }

        return $held;
    }

    /**
     * Forgets held work that was queued again (2.19.0), unless it was held once more since it was read (another token).
     */
    public function forgetHeld(MailboxId $mailbox, string $hash, string $token): bool
    {
        return $this->write('DELETE FROM ' . $this->heldTable() . ' WHERE mailbox_id = ? AND work_hash = ? AND hold_token = ?', [$mailbox->value, $hash, $token]) === 1;
    }

    /**
     * Starts the retention of a sent message's row again (2.19.0): its copy waited for the end of a pause, perhaps longer
     * than `send.retention`, and is queued now; without the row it would be refused ({@see isSentMessage()}).
     */
    public function renewSentMessage(MailboxId $mailbox, string $providerMessageId): void
    {
        $this->write('UPDATE ' . $this->sendTable() . ' SET updated_at = ?, row_version = row_version + 1 WHERE mailbox_id = ? AND provider_message_id = ? AND status = ?', [$this->now(), $mailbox->value, $providerMessageId, SendState::Sent->value]);
    }

    /**
     * Locks the mailbox row until the end of the transaction; false when there is none. SQLite serialises writers itself.
     */
    private function lockMailbox(Connection $connection, MailboxId $mailbox): bool
    {
        return $connection->fetchOne(
            'SELECT mailbox_id FROM ' . $this->mailboxTable() . ' WHERE mailbox_id = ?' . ($connection->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE'),
            [$mailbox->value],
        ) !== false;
    }

    /**
     * Records the SHA-256 of the provider account id the first time and compares it afterwards: true when the account
     * is the one first seen (or the first one), false for another account.
     */
    public function bindAccount(MailboxId $mailbox, string $accountId): bool
    {
        $hash = hash('sha256', $accountId);
        // A conditional first write (the value changes from NULL, so MySQL / MariaDB count the row), then the read decides.
        $this->write('UPDATE ' . $this->mailboxTable() . ' SET account_hash = ? WHERE mailbox_id = ? AND account_hash IS NULL', [$hash, $mailbox->value]);
        $stored = $this->connection()->fetchOne('SELECT account_hash FROM ' . $this->mailboxTable() . ' WHERE mailbox_id = ?', [$mailbox->value]);

        return is_string($stored) && hash_equals($stored, $hash);
    }

    /**
     * True when the provider account id is the one bound to the mailbox (used by the link guard).
     */
    public function isAccount(MailboxId $mailbox, string $accountId): bool
    {
        $stored = $this->connection()->fetchOne('SELECT account_hash FROM ' . $this->mailboxTable() . ' WHERE mailbox_id = ?', [$mailbox->value]);

        return is_string($stored) && $stored !== '' && hash_equals($stored, hash('sha256', $accountId));
    }

    /**
     * Inserts the cursor row of a folder when missing (caught duplicate key).
     */
    public function ensureCursor(MailboxId $mailbox, string $folder): void
    {
        SavepointWrites::insertOnce($this->connection(), self::SAVEPOINT, $this->cursorTable(), [
            'mailbox_id'       => $mailbox->value,
            'folder_key'       => $folder,
            'cursor_value'     => null,
            'cursor_version'   => 0,
            'lease_owner'      => null,
            'lease_until'      => null,
            'rerun'            => 0,
            'last_complete_at' => null,
            'sync_error'       => null,
            'sync_error_at'    => null,
        ]);
    }

    /**
     * Takes the folder's sweep lease (one conditional statement; it also clears `rerun`): false when another worker
     * holds an unexpired lease.
     *
     * @param string $owner random id of this run
     * @param int $seconds lease length
     */
    public function acquireLease(MailboxId $mailbox, string $folder, string $owner, int $seconds): bool
    {
        $now = $this->now();

        return $this->write('UPDATE ' . $this->cursorTable() . ' SET lease_owner = ?, lease_until = ?, rerun = 0 WHERE mailbox_id = ? AND folder_key = ? AND (lease_until IS NULL OR lease_until < ?)', [
            $owner, $now + $seconds, $mailbox->value, $folder, $now,
        ]) === 1;
    }

    /**
     * Asks the lease holder for one more sweep after its run (a notification arrived meanwhile).
     */
    public function requestRerun(MailboxId $mailbox, string $folder): void
    {
        $this->write('UPDATE ' . $this->cursorTable() . ' SET rerun = 1 WHERE mailbox_id = ? AND folder_key = ?', [$mailbox->value, $folder]);
    }

    /**
     * The folder's cursor and its version, or null without a row.
     *
     * @return array{cursor: string|null, version: int}|null
     */
    public function cursor(MailboxId $mailbox, string $folder): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT cursor_value, cursor_version FROM ' . $this->cursorTable() . ' WHERE mailbox_id = ? AND folder_key = ?', [$mailbox->value, $folder]);
        if ($row === false) {
            return null;
        }

        return [
            'cursor'  => is_string($row['cursor_value'] ?? null) && $row['cursor_value'] !== '' ? $row['cursor_value'] : null,
            'version' => is_numeric($row['cursor_version'] ?? null) ? (int) $row['cursor_version'] : 0,
        ];
    }

    /**
     * When the folder's last complete sweep ended (2.19.0), or null when it never had one.
     */
    public function lastCompleteSweep(MailboxId $mailbox, string $folder): ?int
    {
        $ended = $this->connection()->fetchOne('SELECT last_complete_at FROM ' . $this->cursorTable() . ' WHERE mailbox_id = ? AND folder_key = ?', [$mailbox->value, $folder]);

        return is_numeric($ended) ? (int) $ended : null;
    }

    /**
     * Compare-and-set of the cursor by the lease holder: stores the new cursor (null = lost, restart from the resync
     * window), bumps the version and extends the lease. False when the version moved or the lease changed hands (the
     * caller stops without writing anything else).
     *
     * @param bool $complete the page ended with a delta link: records the end of a complete sweep
     */
    public function advanceCursor(MailboxId $mailbox, string $folder, string $owner, int $version, #[SensitiveParameter] ?string $cursor, int $leaseSeconds, bool $complete): bool
    {
        $now = $this->now();
        // 2.13.0: a lost cursor proves nothing about a folder known to be missing (only a page does), so that state
        // stays; both columns keep or lose their value on the same test, whatever order the platform assigns them in.
        $error = $cursor === null
            ? 'sync_error_at = CASE WHEN ' . self::IS_MISSING . ' THEN sync_error_at ELSE NULL END, sync_error = CASE WHEN ' . self::IS_MISSING . ' THEN sync_error ELSE NULL END'
            : 'sync_error = NULL, sync_error_at = NULL';

        return $this->write(
            'UPDATE ' . $this->cursorTable() . ' SET cursor_value = ?, cursor_version = cursor_version + 1, lease_until = ?, ' . $error . ', last_complete_at = ' . ($complete ? '?' : 'last_complete_at')
            . ' WHERE mailbox_id = ? AND folder_key = ? AND cursor_version = ? AND lease_owner = ?',
            $complete ? [$cursor, $now + $leaseSeconds, $now, $mailbox->value, $folder, $version, $owner] : [$cursor, $now + $leaseSeconds, $mailbox->value, $folder, $version, $owner],
        ) === 1;
    }

    /**
     * Extends the lease of this run (between slow provider checks); false when the lease changed hands.
     *
     * MySQL / MariaDB count changed rows only: an extension in the same second as the previous lease write changes
     * nothing and answers 0 although this run still holds the lease (audit ZAT-R4). A 0 is therefore confirmed with a
     * read of the owner (a primary-key look-up, only on that path) rather than by forcing a change (`GREATEST()` is not
     * portable to SQLite, a sequence column needs a schema change).
     */
    public function extendLease(MailboxId $mailbox, string $folder, string $owner, int $seconds): bool
    {
        return $this->write('UPDATE ' . $this->cursorTable() . ' SET lease_until = ? WHERE mailbox_id = ? AND folder_key = ? AND lease_owner = ?', [
            $this->now() + $seconds, $mailbox->value, $folder, $owner,
        ]) === 1 || $this->connection()->fetchOne('SELECT lease_owner FROM ' . $this->cursorTable() . ' WHERE mailbox_id = ? AND folder_key = ?', [$mailbox->value, $folder]) === $owner;
    }

    /**
     * Records a folder sync error (audit ZAT-R1): true only for the call that moved the folder from "no error" to this
     * error (one event per transition). The next good cursor advance clears it. 2.13.0: `folder_missing` is a state of
     * its own, so moving to it from another error, or from it to another one, is a transition too.
     *
     * @param string $error a short reason (`refused`, `too_large`, `not_found`, `folder_missing`, with
     *                      `:<provider code>` since 2.10.1), cut to {@see self::SYNC_ERROR_LENGTH} characters (to
     *                      {@see self::LEGACY_SYNC_ERROR_LENGTH} on a cursor table created before 2.10.1 and not widened)
     * @param string|null $owner 2.13.0: only while this run still holds the lease, as every sweep does (null: whoever
     *                           holds it)
     */
    public function markFolderError(MailboxId $mailbox, string $folder, string $error, ?string $owner = null): bool
    {
        $error = substr($error, 0, self::SYNC_ERROR_LENGTH);

        try {
            return $this->writeFolderError($mailbox, $folder, $error, $owner);
        } catch (DriverException $failure) {
            // A table created before 2.10.1 keeps `sync_error` VARCHAR(32): a longer error (SQLSTATE 22001, value too
            // long) is stored cut to that width. Any other failure, or a connection closed on a lost savepoint, is
            // rethrown.
            if ($failure->getSQLState() !== '22001' || strlen($error) <= self::LEGACY_SYNC_ERROR_LENGTH || !$this->connection()->isConnected()) {
                throw $failure;
            }

            return $this->writeFolderError($mailbox, $folder, substr($error, 0, self::LEGACY_SYNC_ERROR_LENGTH), $owner);
        }
    }

    private function writeFolderError(MailboxId $mailbox, string $folder, string $error, ?string $owner): bool
    {
        $missing = str_starts_with($error, MailboxProviderFailure::FOLDER_MISSING);

        return $this->write(
            'UPDATE ' . $this->cursorTable() . ' SET sync_error = ?, sync_error_at = ? WHERE mailbox_id = ? AND folder_key = ? AND (sync_error IS NULL OR ' . ($missing ? 'NOT ' : '') . '(' . self::IS_MISSING . '))'
            . ($owner !== null ? ' AND lease_owner = ?' : ''),
            [$error, $this->now(), $mailbox->value, $folder, ...($owner !== null ? [$owner] : [])],
        ) === 1;
    }

    /**
     * Whether a followed folder is known to be missing from the mailbox (2.13.0): null when it is not, false when it is
     * and nothing should ask the provider about it, true when it is and one more check was asked for. A lease that is
     * held, or was left by a killed worker, counts as asked for (audit ZOE-L1): taking it cleared the request, and its
     * answer is not known yet.
     */
    public function missingFolder(MailboxId $mailbox, string $folder): ?bool
    {
        $asked = $this->connection()->fetchOne('SELECT CASE WHEN rerun = 1 OR lease_owner IS NOT NULL THEN 1 ELSE 0 END FROM ' . $this->cursorTable() . ' WHERE mailbox_id = ? AND folder_key = ? AND ' . self::IS_MISSING, [$mailbox->value, $folder]);

        return $asked === false ? null : (int) (is_numeric($asked) ? $asked : 0) === 1;
    }

    /**
     * Asks for one more check of a folder known to be missing (2.13.0, one conditional update). A folder that is being
     * swept counts too: that run may be about to find it missing with an answer older than the request (audit ZOE-L1).
     * Nothing for any other folder. The flag is the one of {@see requestRerun()}, so the sweep that takes the lease
     * also takes the request.
     */
    public function requestMissingFolderCheck(MailboxId $mailbox, string $folder): void
    {
        $this->write('UPDATE ' . $this->cursorTable() . ' SET rerun = 1 WHERE mailbox_id = ? AND folder_key = ? AND (lease_owner IS NOT NULL OR ' . self::IS_MISSING . ')', [$mailbox->value, $folder]);
    }

    /**
     * Releases the lease of this run: true when a rerun was requested meanwhile (the caller enqueues one more sweep).
     * Each statement changes the owner, so MySQL / MariaDB count the row; a rerun requested between them is caught by
     * the loop. The flag of a folder known to be missing stays set for the sweep the caller enqueues, which would skip
     * the folder without it (audit ZOE-L1).
     */
    public function releaseLease(MailboxId $mailbox, string $folder, string $owner): bool
    {
        for ($i = 0; $i < 3; ++$i) {
            if ($this->write('UPDATE ' . $this->cursorTable() . ' SET lease_owner = NULL, lease_until = NULL, rerun = CASE WHEN ' . self::IS_MISSING . ' THEN 1 ELSE 0 END WHERE mailbox_id = ? AND folder_key = ? AND lease_owner = ? AND rerun = 1', [$mailbox->value, $folder, $owner]) === 1) {
                return true;
            }
            if ($this->write('UPDATE ' . $this->cursorTable() . ' SET lease_owner = NULL, lease_until = NULL WHERE mailbox_id = ? AND folder_key = ? AND lease_owner = ? AND rerun = 0', [$mailbox->value, $folder, $owner]) === 1) {
                return false;
            }
        }

        // The lease changed hands (it expired): the new holder sweeps.
        return false;
    }

    /**
     * Cursor rows of a mailbox.
     *
     * @return list<array{folder_key: string, last_complete_at: int|null, sync_error: string|null, sync_error_at: int|null}>
     */
    public function cursors(MailboxId $mailbox): array
    {
        $rows = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT folder_key, last_complete_at, sync_error, sync_error_at FROM ' . $this->cursorTable() . ' WHERE mailbox_id = ? ORDER BY folder_key', [$mailbox->value]) as $row) {
            if (is_string($row['folder_key'] ?? null)) {
                $rows[] = [
                    'folder_key'       => $row['folder_key'],
                    'last_complete_at' => is_numeric($row['last_complete_at'] ?? null) ? (int) $row['last_complete_at'] : null,
                    'sync_error'       => is_string($row['sync_error'] ?? null) && $row['sync_error'] !== '' ? $row['sync_error'] : null,
                    'sync_error_at'    => is_numeric($row['sync_error_at'] ?? null) ? (int) $row['sync_error_at'] : null,
                ];
            }
        }

        return $rows;
    }

    /**
     * Forgets the cursor of a folder the host no longer follows.
     */
    public function deleteCursor(MailboxId $mailbox, string $folder): void
    {
        $this->write('DELETE FROM ' . $this->cursorTable() . ' WHERE mailbox_id = ? AND folder_key = ?', [$mailbox->value, $folder]);
    }

    /**
     * Stores the subscription of a folder (the client state is hashed) and drops the folder's previous one, in one
     * transaction (a failed insert keeps the previous subscription).
     */
    public function saveSubscription(string $subscriptionId, MailboxId $mailbox, string $folder, string $clientState, int $expiresAt): void
    {
        $connection = $this->connection();
        $row        = [
            'subscription_id'   => $subscriptionId,
            'mailbox_id'        => $mailbox->value,
            'folder_key'        => $folder,
            'client_state_hash' => hash('sha256', $clientState),
            'expires_at'        => $expiresAt,
            'created_at'        => $this->now(),
        ];
        // @igor-ignore - Closure runs synchronously inside run(); it is not stored on the service.
        DoctrineTransactionRunner::forConnection($connection, null, $this->logger)->run(function () use ($connection, $mailbox, $folder, $row): void {
            $connection->executeStatement('DELETE FROM ' . $this->subscriptionTable() . ' WHERE mailbox_id = ? AND folder_key = ?', [$mailbox->value, $folder]);
            $connection->insert($this->subscriptionTable(), $row);
        });
    }

    /**
     * Subscriptions of a mailbox.
     *
     * @return list<array{id: string, folder_key: string, expires_at: int}>
     */
    public function subscriptions(MailboxId $mailbox): array
    {
        $rows = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT subscription_id, folder_key, expires_at FROM ' . $this->subscriptionTable() . ' WHERE mailbox_id = ? ORDER BY folder_key', [$mailbox->value]) as $row) {
            if (is_string($row['subscription_id'] ?? null) && is_string($row['folder_key'] ?? null) && is_numeric($row['expires_at'] ?? null)) {
                $rows[] = ['id' => $row['subscription_id'], 'folder_key' => $row['folder_key'], 'expires_at' => (int) $row['expires_at']];
            }
        }

        return $rows;
    }

    /**
     * The mailbox and folder of a notification whose subscription is known and unexpired and whose client state
     * matches (SHA-256 digests compared in constant time, also for unknown ids), else null. `active` tells whether the
     * mailbox is synced (a paused mailbox's notifications are acknowledged without work).
     *
     * @return array{mailbox: MailboxId, folder: string, active: bool}|null
     */
    public function verifyNotification(string $subscriptionId, string $clientState): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT s.mailbox_id, s.folder_key, s.client_state_hash, s.expires_at, m.status FROM ' . $this->subscriptionTable() . ' s LEFT JOIN ' . $this->mailboxTable() . ' m ON m.mailbox_id = s.mailbox_id WHERE s.subscription_id = ?',
            [$subscriptionId],
        );
        $expected = $row !== false && is_string($row['client_state_hash'] ?? null) ? $row['client_state_hash'] : hash('sha256', 'nowo-mail-kit-unknown-subscription');
        $valid    = hash_equals($expected, hash('sha256', $clientState));
        if (!$valid || $row === false || !is_numeric($row['expires_at'] ?? null) || (int) $row['expires_at'] <= $this->now() || !is_string($row['mailbox_id'] ?? null) || !is_string($row['folder_key'] ?? null)) {
            return null;
        }

        return ['mailbox' => new MailboxId($row['mailbox_id']), 'folder' => $row['folder_key'], 'active' => ($row['status'] ?? null) === MailboxStatus::Active->value];
    }

    /**
     * New expiry of a renewed subscription.
     */
    public function updateSubscriptionExpiry(string $subscriptionId, int $expiresAt): void
    {
        $this->write('UPDATE ' . $this->subscriptionTable() . ' SET expires_at = ? WHERE subscription_id = ?', [$expiresAt, $subscriptionId]);
    }

    /**
     * Forgets a subscription.
     */
    public function deleteSubscription(string $subscriptionId): void
    {
        $this->write('DELETE FROM ' . $this->subscriptionTable() . ' WHERE subscription_id = ?', [$subscriptionId]);
    }

    /**
     * Claims an idempotency key (design section 9.4): inserts a `drafting` row held by `$token`; false when the key
     * exists already for this mailbox (caught duplicate key, never check-then-insert).
     *
     * @param string $payloadHash SHA-256 of the message description
     * @param string $token random claim token of this call
     */
    public function claimSend(MailboxId $mailbox, string $key, string $payloadHash, string $token): bool
    {
        $now = $this->now();

        return SavepointWrites::insertOnce($this->connection(), self::SAVEPOINT, $this->sendTable(), [
            'mailbox_id'          => $mailbox->value,
            'idempotency_key'     => $key,
            'payload_hash'        => $payloadHash,
            'status'              => SendState::Drafting->value,
            'claim_token'         => $token,
            'provider_message_id' => null,
            'internet_message_id' => null,
            'thread_id'           => null,
            'reason'              => null,
            'attempts'            => 1,
            'row_version'         => 0,
            'claimed_at'          => $now,
            'updated_at'          => $now,
            'sent_at'             => null,
        ]);
    }

    /**
     * Records the writer of a send (2.11.0) once: a caught duplicate key keeps the first row (every attempt of one key
     * has the same writer, the fingerprint covers it).
     */
    public function recordWriter(MailboxId $mailbox, string $key, OnBehalfOf $writer): void
    {
        SavepointWrites::insertOnce($this->connection(), self::SAVEPOINT, $this->writerTable(), [
            'mailbox_id'          => $mailbox->value,
            'idempotency_key'     => $key,
            'writer_id'           => $writer->id,
            'writer_name'         => $writer->name,
            'recorded_at'         => $this->now(),
            'provider_message_id' => null,
        ]);
    }

    /**
     * The writer recorded for the `sent` send of this mailbox with this provider message id (2.11.0, the sent copy), or
     * null (none recorded, the table does not exist, or the row is gone).
     */
    public function writerOfSentMessage(MailboxId $mailbox, string $providerMessageId): ?OnBehalfOf
    {
        if (!$this->writerTableExists()) {
            return null;
        }
        $writer = $this->writerTable();
        $send   = $this->sendTable();
        $row    = $this->connection()->fetchAssociative(
            'SELECT ' . $writer . '.writer_id, ' . $writer . '.writer_name FROM ' . $writer . ' INNER JOIN ' . $send . ' ON ' . $send . '.mailbox_id = ' . $writer . '.mailbox_id AND ' . $send . '.idempotency_key = ' . $writer . '.idempotency_key WHERE ' . $send . '.mailbox_id = ? AND ' . $send . '.provider_message_id = ? AND ' . $send . '.status = ?',
            [$mailbox->value, $providerMessageId, SendState::Sent->value],
        );
        if ($row === false || !is_string($row['writer_id'] ?? null) || !is_string($row['writer_name'] ?? null)) {
            return null;
        }

        try {
            return new OnBehalfOf($row['writer_id'], $row['writer_name']);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Deletes the writers recorded before `$before` (2.11.0, `mailboxes.send.writer_retention`); returns how many. 0
     * without the table.
     *
     * 2.17.0 (LH-PURGE-HOOKS): per batch of mailboxes (at most `$batch`), the hold hook is asked inside the unit of
     * work that deletes; the writers of a kept mailbox stay. `$run` counts them, except those the {@see purgeSends()} of
     * the same run already counted.
     *
     * @param int $before UNIX seconds
     * @param MailboxPurgeRun|null $run the run's hold hook and counters (null: keeps nothing)
     */
    public function purgeWriters(int $before, ?MailboxPurgeRun $run = null, int $batch = 500): int
    {
        if (!$this->writerTableExists()) {
            return 0;
        }
        $run ??= new MailboxPurgeRun();
        $batch      = max(1, $batch);
        $connection = $this->connection();
        $deleted    = 0;
        $held       = [];

        [$only, $onlyArgs] = $this->onlyMailbox($run);
        do {
            $exclude   = array_keys($held);
            $mailboxes = [];
            foreach ($connection->fetchFirstColumn(
                $connection->getDatabasePlatform()->modifyLimitQuery('SELECT DISTINCT mailbox_id FROM ' . $this->writerTable() . ' WHERE recorded_at < ?' . $only . ($exclude !== [] ? ' AND mailbox_id NOT IN (' . $this->marks($exclude) . ')' : '') . ' ORDER BY mailbox_id', $batch),
                [$before, ...$onlyArgs, ...array_map('strval', $exclude)],
            ) as $mailbox) {
                $mailboxes[] = (string) $mailbox;
            }
            $batchDeleted = 0;
            $newlyHeld    = [];
            if ($mailboxes !== []) {
                // @igor-ignore - Closure runs synchronously inside run(); it is not stored on the service.
                DoctrineTransactionRunner::forConnection($connection, null, $this->logger)->run(function () use ($connection, $mailboxes, $before, $run, &$batchDeleted, &$newlyHeld): void {
                    $newlyHeld = $run->held($mailboxes, $connection);
                    $free      = [];
                    foreach ($mailboxes as $mailbox) {
                        if (!isset($newlyHeld[$mailbox])) {
                            $free[] = $mailbox;
                        }
                    }
                    $batchDeleted = $free !== [] ? $this->write('DELETE FROM ' . $this->writerTable() . ' WHERE recorded_at < ? AND mailbox_id IN (' . $this->marks($free) . ')', [$before, ...$free]) : 0;
                    if ($newlyHeld !== []) {
                        // Each row is counted once: not the writers this run's send purge counted.
                        $writer                  = $this->writerTable();
                        $sendsBefore             = $run->sendsBefore();
                        [$counted, $countedArgs] = $sendsBefore === null ? ['', []] : $this->writersGoingWithTheirSend($sendsBefore);
                        $run->keep(MailboxPurgeRun::WRITERS, $this->countIn($connection, $writer, $writer . '.recorded_at < ?' . ($counted !== '' ? ' AND NOT (' . $counted . ')' : ''), [$before, ...$countedArgs], array_keys($newlyHeld), $writer . '.mailbox_id'));
                    }
                });
            }
            $deleted += $batchDeleted;
            $held += $newlyHeld;
        } while (count($mailboxes) === $batch && ($batchDeleted > 0 || $newlyHeld !== []));

        return $deleted;
    }

    /**
     * Deletes the writer of a message the mailbox no longer holds (2.11.0: the sweep found it deleted, not moved), by the
     * provider id kept on the writer row or on its send row; returns how many. 0 without the table.
     */
    public function forgetWriterOfMessage(MailboxId $mailbox, string $providerMessageId): int
    {
        if (!$this->writerTableExists()) {
            return 0;
        }
        $writer = $this->writerTable();
        $send   = $this->sendTable();

        return $this->write(
            'DELETE FROM ' . $writer . ' WHERE mailbox_id = ? AND (provider_message_id = ? OR EXISTS (SELECT 1 FROM ' . $send . ' WHERE ' . $send . '.mailbox_id = ' . $writer . '.mailbox_id AND ' . $send . '.idempotency_key = ' . $writer . '.idempotency_key AND ' . $send . '.provider_message_id = ?))',
            [$mailbox->value, $providerMessageId, $providerMessageId],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function eraseWriter(string $writerId): int
    {
        $writerId = OnBehalfOf::validId($writerId);
        if (!$this->writerTableExists()) {
            return 0;
        }
        $deleted = 0;
        foreach ($this->writerRows($writerId) as $row) {
            $deleted += $this->write('DELETE FROM ' . $this->writerTable() . ' WHERE mailbox_id = ? AND idempotency_key = ? AND writer_id = ?', [$row['mailbox_id'], $row['idempotency_key'], $writerId]);
        }

        return $deleted;
    }

    /**
     * {@inheritDoc}
     */
    public function exportWriter(string $writerId): array
    {
        $writerId = OnBehalfOf::validId($writerId);
        if (!$this->writerTableExists()) {
            return [];
        }
        $rows = [];
        foreach ($this->writerRows($writerId) as $row) {
            $rows[] = [
                'mailbox_id'          => $row['mailbox_id'],
                'idempotency_key'     => $row['idempotency_key'],
                'name'                => $row['name'],
                'recorded_at'         => (new DateTimeImmutable('@' . $row['recorded_at']))->format(DATE_ATOM),
                'provider_message_id' => $row['provider_message_id'],
            ];
        }

        return $rows;
    }

    /**
     * The send row of a key, or null.
     *
     * @return array{status: SendState, token: string, payload_hash: string, message_id: string|null, internet_message_id: string, thread_id: string|null, reason: string|null, attempts: int, updated_at: int, sent_at: int|null}|null
     */
    public function sendRow(MailboxId $mailbox, string $key): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT status, claim_token, payload_hash, provider_message_id, internet_message_id, thread_id, reason, attempts, updated_at, sent_at FROM ' . $this->sendTable() . ' WHERE mailbox_id = ? AND idempotency_key = ?',
            [$mailbox->value, $key],
        );
        if ($row === false) {
            return null;
        }
        $text = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        return [
            'status'              => SendState::tryFrom(is_string($row['status'] ?? null) ? $row['status'] : '') ?? SendState::Unknown,
            'token'               => $text($row['claim_token'] ?? null) ?? '',
            'payload_hash'        => $text($row['payload_hash'] ?? null) ?? '',
            'message_id'          => $text($row['provider_message_id'] ?? null),
            'internet_message_id' => $text($row['internet_message_id'] ?? null) ?? '',
            'thread_id'           => $text($row['thread_id'] ?? null),
            'reason'              => $text($row['reason'] ?? null),
            'attempts'            => is_numeric($row['attempts'] ?? null) ? (int) $row['attempts'] : 0,
            'updated_at'          => is_numeric($row['updated_at'] ?? null) ? (int) $row['updated_at'] : 0,
            'sent_at'             => is_numeric($row['sent_at'] ?? null) ? (int) $row['sent_at'] : null,
        ];
    }

    /**
     * True when a send of this mailbox is `sent` with this provider message id (audit ZAV-I2: only MailKit's own sends
     * are delivered as sent copies).
     */
    public function isSentMessage(MailboxId $mailbox, string $providerMessageId): bool
    {
        return $this->connection()->fetchOne('SELECT 1 FROM ' . $this->sendTable() . ' WHERE mailbox_id = ? AND provider_message_id = ? AND status = ?', [$mailbox->value, $providerMessageId, SendState::Sent->value]) !== false;
    }

    /**
     * Idempotency keys of a mailbox left `sending` (audit ZBUv-L2): reconciled when the mailbox is resumed.
     *
     * @return list<string>
     */
    public function sendingKeys(MailboxId $mailbox, int $limit = 500): array
    {
        $connection = $this->connection();
        $keys       = [];
        foreach ($connection->fetchFirstColumn(
            $connection->getDatabasePlatform()->modifyLimitQuery('SELECT idempotency_key FROM ' . $this->sendTable() . ' WHERE mailbox_id = ? AND status = ? ORDER BY updated_at', $limit),
            [$mailbox->value, SendState::Sending->value],
        ) as $key) {
            $keys[] = (string) $key;
        }

        return $keys;
    }

    /**
     * Settled rows (`released`, `failed`) not updated since `$before` that still name a draft (audit ZAV-I4), without
     * those of the mailboxes in `$exclude` (2.17.0), or only those of `$only` (2.19.0).
     *
     * @param list<int|string> $exclude
     *
     * @return list<array{mailbox_id: string, idempotency_key: string, token: string, status: SendState, draft: string}>
     */
    public function orphanDrafts(int $before, int $limit = 500, array $exclude = [], ?MailboxId $only = null): array
    {
        $connection = $this->connection();
        $rows       = [];
        foreach ($connection->fetchAllAssociative(
            $connection->getDatabasePlatform()->modifyLimitQuery('SELECT mailbox_id, idempotency_key, claim_token, status, provider_message_id FROM ' . $this->sendTable() . ' WHERE ' . self::ORPHAN_DRAFTS . ($only instanceof MailboxId ? ' AND mailbox_id = ?' : '') . ($exclude !== [] ? ' AND mailbox_id NOT IN (' . $this->marks($exclude) . ')' : '') . ' ORDER BY updated_at', $limit),
            [$before, SendState::Released->value, SendState::Failed->value, ...($only instanceof MailboxId ? [$only->value] : []), ...array_map('strval', $exclude)],
        ) as $row) {
            $rows[] = [
                'mailbox_id'      => (string) $row['mailbox_id'],
                'idempotency_key' => (string) $row['idempotency_key'],
                'token'           => (string) $row['claim_token'],
                'status'          => SendState::from((string) $row['status']),
                'draft'           => (string) $row['provider_message_id'],
            ];
        }

        return $rows;
    }

    /**
     * How many rows of {@see orphanDrafts()} the given mailboxes have (the drafts a hold keeps, 2.17.0).
     *
     * @param non-empty-list<int|string> $mailboxes
     */
    public function countOrphanDrafts(int $before, array $mailboxes): int
    {
        return $this->countIn($this->connection(), $this->sendTable(), self::ORPHAN_DRAFTS, [$before, SendState::Released->value, SendState::Failed->value], $mailboxes);
    }

    /**
     * Forgets the draft id of a settled row whose draft was dealt with (purge `--drafts`), without touching
     * `updated_at`, so the same purge run deletes the row. Conditional on the token and state; `row_version` changes.
     */
    public function forgetDraft(MailboxId $mailbox, string $key, string $token, SendState $status): void
    {
        $this->write('UPDATE ' . $this->sendTable() . ' SET provider_message_id = NULL, row_version = row_version + 1 WHERE mailbox_id = ? AND idempotency_key = ? AND claim_token = ? AND status = ?', [$mailbox->value, $key, $token, $status->value]);
    }

    /**
     * A transition by the claim holder (one conditional statement): `$from` → `$to` with the given columns, only while
     * the row is held by `$token` in state `$from`. Every transition bumps `row_version`, so MySQL / MariaDB count the
     * row even when nothing else changes within the same second (audit ZAT-R4): `$from === $to` is the heartbeat of a
     * long upload.
     *
     * @param array<string, int|string|null> $set columns among provider_message_id, internet_message_id, thread_id, reason, sent_at
     */
    public function updateSend(MailboxId $mailbox, string $key, string $token, SendState $from, SendState $to, array $set = []): bool
    {
        $sql    = 'UPDATE ' . $this->sendTable() . ' SET status = ?, row_version = row_version + 1, updated_at = ?';
        $params = [$to->value, $this->now()];
        foreach ($set as $column => $value) {
            if (!in_array($column, self::SEND_COLUMNS, true)) {
                throw new InvalidArgumentException('Unknown send column.');
            }
            $sql .= ', ' . $column . ' = ?';
            $params[] = $value;
        }

        return $this->write($sql . ' WHERE mailbox_id = ? AND idempotency_key = ? AND claim_token = ? AND status = ?', [...$params, $mailbox->value, $key, $token, $from->value]) === 1;
    }

    /**
     * Takes a key over from its previous holder (design section 9.4): one conditional statement on the old claim token
     * and state (and, for an in-flight state, on no progress since `$staleBefore`); it writes a new random token, so
     * exactly one of several concurrent callers wins. Counts the attempt.
     *
     * @param int|null $staleBefore UNIX seconds: the row must not have moved since (null for a released row)
     */
    public function takeOverSend(MailboxId $mailbox, string $key, string $oldToken, SendState $from, string $newToken, SendState $to, ?int $staleBefore): bool
    {
        $params = [$newToken, $to->value, $this->now(), $mailbox->value, $key, $oldToken, $from->value];
        if ($staleBefore !== null) {
            $params[] = $staleBefore;
        }

        return $this->write(
            'UPDATE ' . $this->sendTable() . ' SET claim_token = ?, status = ?, attempts = attempts + 1, row_version = row_version + 1, updated_at = ? WHERE mailbox_id = ? AND idempotency_key = ? AND claim_token = ? AND status = ?' . ($staleBefore !== null ? ' AND updated_at < ?' : ''),
            $params,
        ) === 1;
    }

    /**
     * Deletes settled send rows (`sent`, `failed`, `unknown`, `released`) not updated since `$before`, in batches;
     * in-flight rows (`drafting`, `sending`) are never purged. With `$keepDrafts`, `released` / `failed` rows that still
     * name a draft are kept, so the next `--drafts` purge retries that draft (audit ZAV-I). Returns the rows deleted.
     * The writer of a purged `sent` / `unknown` send with a provider id keeps that id and stays; every other writer of a
     * purged send is deleted (2.11.0 failed / released, 2.11.1 audit ZGA-L4 also without a provider id).
     *
     * 2.17.0 (LH-PURGE-HOOKS): each batch is one unit of work: its rows are locked, the run's hold hook is asked once
     * for the batch's mailboxes, and only the rows of the other mailboxes are deleted. The rows and writers of a kept
     * mailbox stay as they are and are counted on `$run`; the next batches skip that mailbox. A mailbox kept while its
     * writers were dealt with is not asked again for its sends.
     *
     * @param int $before UNIX seconds
     * @param MailboxPurgeRun|null $run the run's hold hook and counters (null: keeps nothing)
     */
    public function purgeSends(int $before, int $batch = 500, bool $keepDrafts = false, ?MailboxPurgeRun $run = null): int
    {
        $run ??= new MailboxPurgeRun();
        $batch      = max(1, $batch);
        $connection = $this->connection();
        $deleted    = 0;
        $held       = [];

        [$where, $args] = $this->settledSends($before, $keepDrafts, $run);
        if ($this->writerTableExists()) {
            // A mailbox kept here stays kept for its sends, whatever the hook answers next: a send deleted without its
            // writer pass would leave a writer that never gets its message id (audit ZRX-L2).
            $held = $this->purgeWritersOfSends($connection, $before, $batch, self::SETTLED, $run);
            $run->sendsPurged($before);
            if ($held !== []) {
                $run->keep(MailboxPurgeRun::SENDS, $this->countIn($connection, $this->sendTable(), $where, $args, array_keys($held)));
            }
        }
        do {
            $exclude = array_keys($held);
            $rows    = $connection->fetchAllAssociative(
                $connection->getDatabasePlatform()->modifyLimitQuery('SELECT mailbox_id, idempotency_key FROM ' . $this->sendTable() . ' WHERE ' . $where . ($exclude !== [] ? ' AND mailbox_id NOT IN (' . $this->marks($exclude) . ')' : '') . ' ORDER BY updated_at', $batch),
                [...$args, ...array_map('strval', $exclude)],
            );
            $batchDeleted = 0;
            $newlyHeld    = [];
            if ($rows !== []) {
                // @igor-ignore - Closure runs synchronously inside run(); it is not stored on the service.
                DoctrineTransactionRunner::forConnection($connection, null, $this->logger)->run(function () use ($connection, $rows, $where, $args, $run, &$batchDeleted, &$newlyHeld): void {
                    $batchDeleted = 0;
                    $locked       = $this->lockKeys($connection, $this->sendTable(), $rows, $where, $args);
                    $newlyHeld    = $run->held($this->mailboxesOf($locked), $connection);
                    foreach ($locked as [$mailbox, $key]) {
                        if (!isset($newlyHeld[$mailbox])) {
                            $batchDeleted += $this->write('DELETE FROM ' . $this->sendTable() . ' WHERE mailbox_id = ? AND idempotency_key = ? AND ' . $where, [$mailbox, $key, ...$args]);
                        }
                    }
                    if ($newlyHeld !== []) {
                        $run->keep(MailboxPurgeRun::SENDS, $this->countIn($connection, $this->sendTable(), $where, $args, array_keys($newlyHeld)));
                    }
                });
            }
            $deleted += $batchDeleted;
            $held += $newlyHeld;
            // A batch that deletes nothing and keeps no new mailbox ends the purge (rows already deleted by a
            // concurrent purge, audit ZGR-I1); the next run takes the rest.
        } while (count($rows) === $batch && ($batchDeleted > 0 || $newlyHeld !== []));

        return $deleted;
    }

    /**
     * True when any table has a row of the mailbox (2.19.0). The host's directory is not asked.
     */
    public function knowsMailbox(MailboxId $mailbox): bool
    {
        $connection = $this->connection();
        foreach ($this->presentTables() as $table) {
            if ($connection->fetchOne($connection->getDatabasePlatform()->modifyLimitQuery('SELECT mailbox_id FROM ' . $table . ' WHERE mailbox_id = ?', 1), [$mailbox->value]) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Counts on `$run` what {@see purgeSends()}, {@see purgeWriters()} and {@see purgeTrackedLinks()} would delete, per
     * mailbox (2.19.0, `--dry-run`). Reads only: no transaction, no row lock. The hold hook is asked once per page of
     * mailboxes and kind; the rows of a kept mailbox count as kept. A writer that goes for two reasons (with its send, and
     * by its own retention) counts once. With `$keepDrafts`, the rows that still name a draft are counted by the pass that
     * reads the drafts; here only those of a kept mailbox.
     *
     * @param int $before cut-off of the sends (UNIX seconds)
     * @param int|null $writersBefore cut-off of the writers (null: no retention of their own)
     * @param int|null $linksBefore cut-off of the tracked links (null: not purged)
     */
    public function previewPurge(int $before, bool $keepDrafts, ?int $writersBefore, ?int $linksBefore, MailboxPurgeRun $run): void
    {
        [$where, $args] = $this->settledSends($before, $keepDrafts, $run);
        $this->previewRows($run, MailboxPurgeRun::SENDS, $this->sendTable(), $where, $args);
        if ($keepDrafts) {
            $this->previewRows($run, MailboxPurgeRun::DRAFTS, $this->sendTable(), self::ORPHAN_DRAFTS, [$before, SendState::Released->value, SendState::Failed->value], true);
        }
        if ($this->writerTableExists()) {
            [$where, $args] = $this->writersGoingWithTheirSend($before);
            if ($writersBefore !== null) {
                $where = '((' . $where . ') OR ' . $this->writerTable() . '.recorded_at < ?)';
                $args  = [...$args, $writersBefore];
            }
            $this->previewRows($run, MailboxPurgeRun::WRITERS, $this->writerTable(), $where, $args);
        }
        if ($linksBefore !== null && $this->tableExists($this->linkTable())) {
            $this->previewRows($run, MailboxPurgeRun::LINKS, $this->linkTable(), 'recorded_at < ?', [$linksBefore]);
        }
    }

    /**
     * Counts the rows of `$table` matching `$where` per mailbox, a page of mailboxes at a time.
     *
     * @param MailboxPurgeRun::DRAFTS|MailboxPurgeRun::LINKS|MailboxPurgeRun::SENDS|MailboxPurgeRun::WRITERS $what
     * @param list<int|string> $args
     * @param bool $heldOnly count only the mailboxes the hook keeps
     */
    private function previewRows(MailboxPurgeRun $run, string $what, string $table, string $where, array $args, bool $heldOnly = false): void
    {
        $connection = $this->connection();
        $column     = $table . '.mailbox_id';
        $last       = null;

        [$only, $onlyArgs] = $this->onlyMailbox($run, $column);
        do {
            /** @var array<int|string, int> $counts a numeric mailbox id becomes an integer key */
            $counts = [];
            foreach ($connection->fetchAllAssociative(
                $connection->getDatabasePlatform()->modifyLimitQuery('SELECT ' . $column . ' AS mailbox_id, COUNT(*) AS due FROM ' . $table . ' WHERE ' . $where . $only . ($last !== null ? ' AND ' . $column . ' > ?' : '') . ' GROUP BY ' . $column . ' ORDER BY ' . $column, self::PREVIEW_PAGE),
                [...$args, ...$onlyArgs, ...($last !== null ? [$last] : [])],
            ) as $row) {
                $last          = (string) $row['mailbox_id'];
                $counts[$last] = (int) $row['due'];
            }
            $held = $run->held(array_map('strval', array_keys($counts)), $connection);
            foreach ($counts as $mailbox => $due) {
                if (isset($held[$mailbox]) || !$heldOnly) {
                    $run->count((string) $mailbox, $what, $due, isset($held[$mailbox]));
                }
            }
        } while (count($counts) === self::PREVIEW_PAGE);
    }

    /**
     * The condition (and its parameters) of the send rows a purge deletes: settled, not updated since `$before`, of the
     * run's mailbox; with `$keepDrafts` without those that still name a draft. A send whose sent copy waits for the end of
     * a pause stays: without its row the copy would be refused ({@see isSentMessage()}).
     *
     * @return array{0: string, 1: list<int|string>}
     */
    private function settledSends(int $before, bool $keepDrafts, MailboxPurgeRun $run): array
    {
        [$only, $onlyArgs] = $this->onlyMailbox($run);
        $held              = $this->tableExists($this->heldTable());
        $same              = $this->heldTable() . '.mailbox_id = ' . $this->sendTable() . '.mailbox_id AND ' . $this->heldTable() . '.message_id = ' . $this->sendTable() . '.provider_message_id';

        return [
            'updated_at < ? AND status IN (' . $this->marks(self::SETTLED) . ')' . ($keepDrafts ? ' AND NOT (status IN (?, ?) AND provider_message_id IS NOT NULL)' : '') . $only
            . ($held ? ' AND NOT EXISTS (SELECT 1 FROM ' . $this->heldTable() . ' WHERE ' . $same . ' AND ' . $this->heldTable() . '.origin = ?)' : ''),
            [$before, ...self::SETTLED, ...($keepDrafts ? [SendState::Released->value, SendState::Failed->value] : []), ...$onlyArgs, ...($held ? [MessageOrigin::SentCopy->value] : [])],
        ];
    }

    /**
     * The condition that limits a purge to the run's mailbox (2.19.0); empty for every mailbox.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function onlyMailbox(MailboxPurgeRun $run, string $column = 'mailbox_id'): array
    {
        return $run->only instanceof MailboxId ? [' AND ' . $column . ' = ?', [$run->only->value]] : ['', []];
    }

    /**
     * The writers of the sends {@see purgeSends()} is about to delete (2.11.0 / 2.11.1 rules), per batch of their
     * mailboxes (2.17.0): the hold hook is asked inside the unit of work that updates and deletes them; the writers of
     * a kept mailbox are left as they are. Returns the kept mailboxes.
     *
     * @param list<string> $settled
     *
     * @return array<string, true>
     */
    private function purgeWritersOfSends(Connection $connection, int $before, int $batch, array $settled, MailboxPurgeRun $run): array
    {
        // 2.11.0: a writer outlives its send row while the message may exist (sent, or unknown: audit ZFX-V-L1), so it
        // keeps the message's id. 2.11.1 (audit ZGA-L4): every other writer of a purged send goes with its row — a send
        // that never left (failed, released), and a sent / unknown send without a provider id, whose message can never
        // be matched again (nothing would ever delete that writer with `writer_retention: null`).
        $writer        = $this->writerTable();
        $send          = $this->sendTable();
        $in            = implode(', ', array_fill(0, count($settled), '?'));
        $sentOrUnknown = $send . '.status IN (?, ?) AND ' . $send . '.provider_message_id IS NOT NULL';
        $same          = $send . '.mailbox_id = ' . $writer . '.mailbox_id AND ' . $send . '.idempotency_key = ' . $writer . '.idempotency_key';
        $pair          = [SendState::Sent->value, SendState::Unknown->value];
        $due           = $writer . '.provider_message_id IS NULL AND EXISTS (SELECT 1 FROM ' . $send . ' WHERE ' . $same . ' AND ' . $send . '.status IN (' . $in . ') AND ' . $send . '.updated_at < ?)';
        $dueArgs       = [...$settled, $before];
        $held          = [];

        [$only, $onlyArgs] = $this->onlyMailbox($run, $writer . '.mailbox_id');
        do {
            $exclude   = array_keys($held);
            $mailboxes = [];
            foreach ($connection->fetchFirstColumn(
                $connection->getDatabasePlatform()->modifyLimitQuery('SELECT DISTINCT ' . $writer . '.mailbox_id FROM ' . $writer . ' WHERE ' . $due . $only . ($exclude !== [] ? ' AND ' . $writer . '.mailbox_id NOT IN (' . $this->marks($exclude) . ')' : '') . ' ORDER BY ' . $writer . '.mailbox_id', $batch),
                [...$dueArgs, ...$onlyArgs, ...array_map('strval', $exclude)],
            ) as $mailbox) {
                $mailboxes[] = (string) $mailbox;
            }
            $newlyHeld = [];
            if ($mailboxes !== []) {
                // @igor-ignore - Closure runs synchronously inside run(); it is not stored on the service.
                DoctrineTransactionRunner::forConnection($connection, null, $this->logger)->run(function () use ($connection, $mailboxes, $writer, $send, $same, $sentOrUnknown, $pair, $in, $settled, $before, $run, &$newlyHeld): void {
                    $newlyHeld = $run->held($mailboxes, $connection);
                    $free      = [];
                    foreach ($mailboxes as $mailbox) {
                        if (!isset($newlyHeld[$mailbox])) {
                            $free[] = $mailbox;
                        }
                    }
                    if ($free !== []) {
                        $this->write('UPDATE ' . $writer . ' SET provider_message_id = (SELECT ' . $send . '.provider_message_id FROM ' . $send . ' WHERE ' . $same . ' AND ' . $sentOrUnknown . ') WHERE provider_message_id IS NULL AND mailbox_id IN (' . $this->marks($free) . ') AND EXISTS (SELECT 1 FROM ' . $send . ' WHERE ' . $same . ' AND ' . $sentOrUnknown . ' AND ' . $send . '.updated_at < ?)', [...$pair, ...$free, ...$pair, $before]);
                        $this->write('DELETE FROM ' . $writer . ' WHERE provider_message_id IS NULL AND mailbox_id IN (' . $this->marks($free) . ') AND EXISTS (SELECT 1 FROM ' . $send . ' WHERE ' . $same . ' AND ' . $send . '.status IN (' . $in . ') AND ' . $send . '.updated_at < ?)', [...$free, ...$settled, $before]);
                    }
                    if ($newlyHeld !== []) {
                        // The writers the purge would have deleted (not those it would only have given the message id).
                        [$going, $goingArgs] = $this->writersGoingWithTheirSend($before);
                        $run->keep(MailboxPurgeRun::WRITERS, $this->countIn($connection, $writer, $going, $goingArgs, array_keys($newlyHeld), $writer . '.mailbox_id'));
                    }
                });
            }
            $held += $newlyHeld;
            // Every due writer of the other mailboxes was resolved (given its message id or deleted): the next batch
            // reads new mailboxes only.
        } while (count($mailboxes) === $batch);

        return $held;
    }

    /**
     * The condition (and its parameters) of the writers {@see purgeSends()} deletes with their send: no provider id,
     * and a settled send not updated since `$before` that has none to give them either.
     *
     * @return array{0: string, 1: list<int|string>}
     */
    private function writersGoingWithTheirSend(int $before): array
    {
        $writer = $this->writerTable();
        $send   = $this->sendTable();
        $same   = $send . '.mailbox_id = ' . $writer . '.mailbox_id AND ' . $send . '.idempotency_key = ' . $writer . '.idempotency_key';

        return [
            $writer . '.provider_message_id IS NULL AND EXISTS (SELECT 1 FROM ' . $send . ' WHERE ' . $same . ' AND ' . $send . '.updated_at < ? AND (' . $send . '.status IN (?, ?) OR (' . $send . '.status IN (?, ?) AND ' . $send . '.provider_message_id IS NULL)))',
            [$before, SendState::Failed->value, SendState::Released->value, SendState::Sent->value, SendState::Unknown->value],
        ];
    }

    /**
     * Locks the rows of a batch that still match `$where` (2.17.0): `SELECT … FOR UPDATE` by primary key prefix
     * (`mailbox_id`, `idempotency_key`), so two overlapping purges never both decide on one row; SQLite (no row locks)
     * serialises writers itself. Returns the distinct keys locked.
     *
     * @param list<array<string, mixed>> $rows the batch (`mailbox_id`, `idempotency_key`)
     * @param list<int|string> $args the parameters of `$where`
     *
     * @return list<array{0: string, 1: string}>
     */
    private function lockKeys(Connection $connection, string $table, array $rows, string $where, array $args): array
    {
        $pairs  = [];
        $params = [];
        foreach ($rows as $row) {
            $pair = [(string) $row['mailbox_id'], (string) $row['idempotency_key']];
            if (!isset($pairs[$pair[0] . "\n" . $pair[1]])) {
                $pairs[$pair[0] . "\n" . $pair[1]] = $pair;
                $params[]                          = $pair[0];
                $params[]                          = $pair[1];
            }
        }
        $sql = 'SELECT mailbox_id, idempotency_key FROM ' . $table . ' WHERE (mailbox_id, idempotency_key) IN (' . implode(', ', array_fill(0, count($pairs), '(?, ?)')) . ') AND ' . $where;
        $sql .= $connection->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
        $locked = [];
        foreach ($connection->fetchAllAssociative($sql, [...$params, ...$args]) as $row) {
            $locked[$row['mailbox_id'] . "\n" . $row['idempotency_key']] = [(string) $row['mailbox_id'], (string) $row['idempotency_key']];
        }

        return array_values($locked);
    }

    /**
     * The distinct mailbox ids of locked keys.
     *
     * @param list<array{0: string, 1: string}> $keys
     *
     * @return list<string>
     */
    private function mailboxesOf(array $keys): array
    {
        $mailboxes = [];
        foreach ($keys as [$mailbox]) {
            $mailboxes[$mailbox] = $mailbox;
        }

        return array_values($mailboxes);
    }

    /**
     * Rows of `$table` matching `$where` in the given mailboxes (the rows a hold keeps).
     *
     * @param list<int|string> $args
     * @param list<int|string> $mailboxes
     */
    private function countIn(Connection $connection, string $table, string $where, array $args, array $mailboxes, string $column = 'mailbox_id'): int
    {
        $count = $connection->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $where . ' AND ' . $column . ' IN (' . $this->marks($mailboxes) . ')', [...$args, ...array_map('strval', $mailboxes)]);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * `?, ?, …` for a list.
     *
     * @param list<mixed> $values
     */
    private function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    /**
     * Deletes every row of a mailbox in one transaction (disconnect, or a mailbox the host no longer knows); returns
     * the rows deleted.
     *
     * @throws TransientStorageFailure on a deadlock or a lock wait timeout (nothing was deleted)
     */
    public function deleteMailbox(MailboxId $mailbox): int
    {
        $connection = $this->connection();
        $deleted    = 0;
        // @igor-ignore - Closure runs synchronously inside run(); it is not stored on the service.
        DoctrineTransactionRunner::forConnection($connection, null, $this->logger)->run(function () use ($connection, $mailbox, &$deleted): void {
            $deleted = 0;
            foreach ($this->presentTables() as $table) {
                $deleted += (int) $connection->executeStatement('DELETE FROM ' . $table . ' WHERE mailbox_id = ?', [$mailbox->value]);
            }
        });

        return $deleted;
    }

    /**
     * Adds the tables to a schema (ORM `postGenerateSchema`, migrations, the schema command). Key columns get a binary
     * NO PAD collation on MySQL / MariaDB (REQ-SEC-006); hashes, statuses and the lease owner keep the table collation.
     *
     * @param AbstractPlatform|Connection|null $source the connection the schema is built for, its platform, or null for the
     *                                                 store's connection
     */
    public function defineSchema(Schema $schema, AbstractPlatform|Connection|null $source = null): void
    {
        $exact = ExactCollation::columnOptions($source ?? $this->connection(), $this->logger);
        if (!$schema->hasTable($this->mailboxTable())) {
            $table = $schema->createTable($this->mailboxTable());
            $table->addColumn('mailbox_id', 'string', ['length' => 128] + $exact);
            $table->addColumn('provider', 'string', ['length' => 16]);
            $table->addColumn('status', 'string', ['length' => 16]);
            $table->addColumn('reason', 'string', ['length' => 32, 'notnull' => false]);
            $table->addColumn('account_hash', 'string', ['length' => 64, 'notnull' => false]);
            $table->addColumn('updated_at', 'bigint');
            $table->setPrimaryKey(['mailbox_id']);
        }
        if (!$schema->hasTable($this->cursorTable())) {
            $table = $schema->createTable($this->cursorTable());
            $table->addColumn('mailbox_id', 'string', ['length' => 128] + $exact);
            $table->addColumn('folder_key', 'string', ['length' => 255] + $exact);
            $table->addColumn('cursor_value', 'text', ['notnull' => false]);
            $table->addColumn('cursor_version', 'integer', ['default' => 0]);
            $table->addColumn('lease_owner', 'string', ['length' => 32, 'notnull' => false]);
            $table->addColumn('lease_until', 'bigint', ['notnull' => false]);
            $table->addColumn('rerun', 'smallint', ['default' => 0]);
            $table->addColumn('last_complete_at', 'bigint', ['notnull' => false]);
            $table->addColumn('sync_error', 'string', ['length' => self::SYNC_ERROR_LENGTH, 'notnull' => false]);
            $table->addColumn('sync_error_at', 'bigint', ['notnull' => false]);
            $table->setPrimaryKey(['mailbox_id', 'folder_key']);
        }
        if (!$schema->hasTable($this->subscriptionTable())) {
            $table = $schema->createTable($this->subscriptionTable());
            $table->addColumn('subscription_id', 'string', ['length' => 128] + $exact);
            $table->addColumn('mailbox_id', 'string', ['length' => 128] + $exact);
            $table->addColumn('folder_key', 'string', ['length' => 255] + $exact);
            $table->addColumn('client_state_hash', 'string', ['length' => 64]);
            $table->addColumn('expires_at', 'bigint');
            $table->addColumn('created_at', 'bigint');
            $table->setPrimaryKey(['subscription_id']);
            $table->addUniqueIndex(['mailbox_id', 'folder_key'], $this->tablePrefix . 'uniq_mail_kit_mailbox_sub_folder');
        }
        if (!$schema->hasTable($this->sendTable())) {
            $table = $schema->createTable($this->sendTable());
            $table->addColumn('mailbox_id', 'string', ['length' => 128] + $exact);
            $table->addColumn('idempotency_key', 'string', ['length' => 128] + $exact);
            $table->addColumn('payload_hash', 'string', ['length' => 64]);
            $table->addColumn('status', 'string', ['length' => 16]);
            $table->addColumn('claim_token', 'string', ['length' => 32]);
            $table->addColumn('provider_message_id', 'string', ['length' => 512, 'notnull' => false]);
            $table->addColumn('internet_message_id', 'string', ['length' => 512, 'notnull' => false]);
            $table->addColumn('thread_id', 'string', ['length' => 512, 'notnull' => false]);
            $table->addColumn('reason', 'string', ['length' => 128, 'notnull' => false]);
            $table->addColumn('attempts', 'integer', ['default' => 1]);
            $table->addColumn('row_version', 'integer', ['default' => 0]);
            $table->addColumn('claimed_at', 'bigint');
            $table->addColumn('updated_at', 'bigint');
            $table->addColumn('sent_at', 'bigint', ['notnull' => false]);
            $table->setPrimaryKey(['mailbox_id', 'idempotency_key']);
            $table->addIndex(['updated_at'], $this->tablePrefix . 'idx_mail_kit_mailbox_send_updated');
            $table->addIndex(['mailbox_id', 'provider_message_id'], $this->tablePrefix . 'idx_mail_kit_mailbox_send_message');
        }
        if (!$schema->hasTable($this->writerTable())) {
            $table = $schema->createTable($this->writerTable());
            $table->addColumn('mailbox_id', 'string', ['length' => 128] + $exact);
            $table->addColumn('idempotency_key', 'string', ['length' => 128] + $exact);
            $table->addColumn('writer_id', 'string', ['length' => OnBehalfOf::MAX_ID] + $exact);
            $table->addColumn('writer_name', 'string', ['length' => OnBehalfOf::MAX_NAME]);
            $table->addColumn('recorded_at', 'bigint');
            $table->addColumn('provider_message_id', 'string', ['length' => 512, 'notnull' => false]);
            $table->setPrimaryKey(['mailbox_id', 'idempotency_key']);
            $table->addIndex(['writer_id'], $this->tablePrefix . 'idx_mail_kit_mailbox_writer');
            $table->addIndex(['mailbox_id', 'provider_message_id'], $this->tablePrefix . 'idx_mail_kit_mailbox_writer_message');
        }
        if (!$schema->hasTable($this->linkTable())) {
            $table = $schema->createTable($this->linkTable());
            $table->addColumn('mailbox_id', 'string', ['length' => 128] + $exact);
            $table->addColumn('idempotency_key', 'string', ['length' => 128] + $exact);
            $table->addColumn('position', 'integer');
            $table->addColumn('tracked_hash', 'string', ['length' => 64]);
            $table->addColumn('tracked_url', 'text');
            $table->addColumn('original_url', 'text');
            $table->addColumn('send_id', 'string', ['length' => 32]);
            $table->addColumn('recorded_at', 'bigint');
            $table->setPrimaryKey(['mailbox_id', 'idempotency_key', 'position']);
            $table->addIndex(['mailbox_id', 'tracked_hash'], $this->tablePrefix . 'idx_mail_kit_mailbox_link_hash');
            $table->addIndex(['send_id'], $this->tablePrefix . 'idx_mail_kit_mailbox_link_send');
            $table->addIndex(['recorded_at'], $this->tablePrefix . 'idx_mail_kit_mailbox_link_recorded');
        }
        if (!$schema->hasTable($this->heldTable())) {
            $table = $schema->createTable($this->heldTable());
            $table->addColumn('mailbox_id', 'string', ['length' => 128] + $exact);
            // The key: folder and message id together are longer than an index of MySQL takes.
            $table->addColumn('work_hash', 'string', ['length' => 64]);
            $table->addColumn('folder_key', 'string', ['length' => 255] + $exact);
            $table->addColumn('message_id', 'string', ['length' => 512] + $exact);
            $table->addColumn('origin', 'string', ['length' => 16]);
            $table->addColumn('hold_token', 'string', ['length' => 32]);
            $table->addColumn('held_at', 'bigint');
            $table->setPrimaryKey(['mailbox_id', 'work_hash']);
            $table->addIndex(['mailbox_id', 'held_at'], $this->tablePrefix . 'idx_mail_kit_mailbox_held_at');
        }
    }

    /**
     * CREATE statements of the tables missing on the connection.
     *
     * @return list<string>
     */
    public function missingTablesSql(): array
    {
        $connection = $this->connection();
        $manager    = $connection->createSchemaManager();
        $schema     = new Schema();
        $this->defineSchema($schema, $connection);
        $sql = [];
        foreach ($this->tables() as $name) {
            if (!$manager->tablesExist([$name])) {
                foreach ($connection->getDatabasePlatform()->getCreateTableSQL($schema->getTable($name)) as $statement) {
                    $sql[] = $statement;
                }
            }
        }

        return $sql;
    }

    /**
     * 2.16.0 (credential health): the mailbox rows per provider, status and grant-failure reason, in one grouped query
     * (counts only, no mailbox id). Inside a host transaction the read runs in a savepoint, so a failure never aborts it.
     *
     * @return list<array{provider: string, status: string, reason: string|null, count: int}>
     */
    public function statusCounts(): array
    {
        $connection = $this->connection();
        $sql        = 'SELECT provider, status, reason, COUNT(*) AS n FROM ' . $this->mailboxTable() . ' GROUP BY provider, status, reason';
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
        $counts = [];
        foreach ($rows as $row) {
            $counts[] = [
                'provider' => (string) $this->text($row['provider'] ?? null),
                'status'   => (string) $this->text($row['status'] ?? null),
                'reason'   => $this->text($row['reason'] ?? null),
                'count'    => is_numeric($row['n'] ?? null) ? (int) $row['n'] : 0,
            ];
        }

        return $counts;
    }

    /**
     * Runs SQL statements on the store connection (the schema command).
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
     * The DBAL connection the store writes to (resolved per call).
     */
    public function connection(): Connection
    {
        $connection = $this->doctrine->getConnection($this->connectionName);
        assert($connection instanceof Connection);

        return $connection;
    }

    /**
     * The mailbox tables in the order {@see deleteMailbox()} deletes them, which is the order the other writers lock them
     * in (2.19.0): the cursor first, as a sweep does (its lease); writers before sends, as the purge does; the mailbox and
     * then the held work, as {@see hold()} does, so that it adds no row this delete does not see.
     *
     * @return list<string>
     */
    private function tables(): array
    {
        return [$this->cursorTable(), $this->subscriptionTable(), $this->linkTable(), $this->writerTable(), $this->sendTable(), $this->mailboxTable(), $this->heldTable()];
    }

    /**
     * A non-empty string, else null.
     */
    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The tables that exist: a host that never sends on behalf may not have created the two of 2.11.0, nor yet the one of
     * 2.19.0.
     *
     * @return list<string>
     */
    private function presentTables(): array
    {
        $tables = [];
        foreach ($this->tables() as $table) {
            if (!in_array($table, [$this->writerTable(), $this->linkTable(), $this->heldTable()], true) || $this->tableExists($table)) {
                $tables[] = $table;
            }
        }

        return $tables;
    }

    /**
     * True when the writer table exists (2.11.0; asked per call, never memoised: worker mode).
     */
    private function writerTableExists(): bool
    {
        return $this->tableExists($this->writerTable());
    }

    /**
     * True when the table exists (asked per call, never memoised: worker mode).
     */
    private function tableExists(string $table): bool
    {
        return $this->connection()->createSchemaManager()->tablesExist([$table]);
    }

    /**
     * The writer's rows, oldest first, with the provider id of their send; exact match re-checked in PHP (case /
     * accent-insensitive collations).
     *
     * @return list<array{mailbox_id: string, idempotency_key: string, name: string, recorded_at: int, provider_message_id: string|null}>
     */
    private function writerRows(string $writerId): array
    {
        $writer = $this->writerTable();
        $send   = $this->sendTable();
        $rows   = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT ' . $writer . '.mailbox_id, ' . $writer . '.idempotency_key, ' . $writer . '.writer_id, ' . $writer . '.writer_name, ' . $writer . '.recorded_at, ' . $writer . '.provider_message_id AS kept_message_id, ' . $send . '.provider_message_id FROM ' . $writer . ' LEFT JOIN ' . $send . ' ON ' . $send . '.mailbox_id = ' . $writer . '.mailbox_id AND ' . $send . '.idempotency_key = ' . $writer . '.idempotency_key WHERE ' . $writer . '.writer_id = ? ORDER BY ' . $writer . '.recorded_at, ' . $writer . '.idempotency_key',
            [$writerId],
        ) as $row) {
            if ($row['writer_id'] === $writerId) {
                $rows[] = [
                    'mailbox_id'          => (string) $row['mailbox_id'],
                    'idempotency_key'     => (string) $row['idempotency_key'],
                    'name'                => (string) $row['writer_name'],
                    'recorded_at'         => (int) $row['recorded_at'],
                    'provider_message_id' => $this->text($row['kept_message_id'] ?? null) ?? $this->text($row['provider_message_id'] ?? null),
                ];
            }
        }

        return $rows;
    }

    /**
     * Every other state change decides on its affected rows only where the statement always changes the row it matches
     * (a new status, owner or version, NULL to a value), so MySQL's changed-rows count equals the matched rows (audit
     * ZAT-R4). The parameters may hold a delta link: sensitive (audit ZAT-R5).
     *
     * @param list<mixed> $params
     */
    private function write(string $sql, #[SensitiveParameter] array $params): int
    {
        return SavepointWrites::write($this->connection(), self::SAVEPOINT, $sql, $params);
    }

    private function now(): int
    {
        return ($this->clock ?? new NativeClock())->now()->getTimestamp();
    }
}
