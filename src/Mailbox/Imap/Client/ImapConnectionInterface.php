<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Client;

use DateTimeImmutable;

/**
 * One authenticated IMAP session (2.12.0), for one operation only: opened by {@see ImapConnectorInterface}, closed by the
 * caller in a `finally` (never kept by a service; FrankenPHP worker mode). Every method addresses messages by UID.
 * Reads run on a folder opened with {@see examine()} (read-only: reading never sets `\Seen`); flag changes and moves need
 * {@see select()}.
 */
interface ImapConnectionInterface
{
    /**
     * Opens a folder read-only (`EXAMINE`).
     *
     * @throws ImapFailure {@see ImapFailure::FOLDER_MISSING} or {@see ImapFailure::PROTOCOL}
     */
    public function examine(string $folder): ImapFolderStatus;

    /**
     * Opens a folder read-write (`SELECT`).
     *
     * @throws ImapFailure {@see ImapFailure::FOLDER_MISSING} or {@see ImapFailure::PROTOCOL}
     */
    public function select(string $folder): ImapFolderStatus;

    /** Default cap of UIDs one search keeps (`imap.max_uids_per_run`). */
    public const MAX_UIDS = 100_000;

    /**
     * UIDs of the open folder's messages received on or after that day (`UID SEARCH SINCE`), ascending: the `$limit`
     * lowest only (a later run goes on from the cursor).
     *
     * @throws ImapFailure
     *
     * @return list<int>
     */
    public function searchSince(DateTimeImmutable $day, int $limit = self::MAX_UIDS): array;

    /**
     * UIDs of the open folder's messages with a UID of at least `$uid` (`UID SEARCH UID n:*`), ascending: the `$limit`
     * lowest only (a later run goes on from the cursor).
     *
     * @throws ImapFailure
     *
     * @return list<int>
     */
    public function searchFrom(int $uid, int $limit = self::MAX_UIDS): array;

    /**
     * The highest UID in the open folder (`UID SEARCH UID *`), or 0 when it is empty.
     *
     * @throws ImapFailure
     */
    public function highestUid(): int;

    /**
     * `RFC822.SIZE` of each listed message still in the open folder (a missing one is left out).
     *
     * @param list<int> $uids
     *
     * @throws ImapFailure
     *
     * @return array<int, int> UID => bytes
     */
    public function sizes(array $uids): array;

    /**
     * The message (RFC 5322 source), at most its first `$maxBytes` bytes (a partial fetch: the server never sends
     * more), or null when it is gone. Ask for one byte more than the limit to tell a message over it.
     *
     * @throws ImapFailure
     */
    public function fetchRaw(int $uid, int $maxBytes): ?string;

    /**
     * The message's header section, at most its first `$maxBytes` bytes, or null when it is gone.
     *
     * @throws ImapFailure
     */
    public function fetchHeader(int $uid, int $maxBytes): ?string;

    /**
     * Adds `\Seen` to a message of the folder opened with {@see select()}.
     *
     * @throws ImapFailure
     */
    public function addSeen(int $uid): void;

    /**
     * Moves a message of the folder opened with {@see select()} to another folder (`UID MOVE`, or copy, delete flag and
     * `UID EXPUNGE` of that message only on a server without MOVE).
     *
     * @throws ImapFailure
     */
    public function move(int $uid, string $folder): void;

    /**
     * Whether a folder exists (`LIST`).
     *
     * @phpstan-impure
     *
     * @throws ImapFailure
     */
    public function exists(string $folder): bool;

    /**
     * Creates a folder.
     *
     * @throws ImapFailure
     */
    public function create(string $folder): void;

    /**
     * Logs out and closes the connection (never throws; idempotent).
     */
    public function close(): void;
}
