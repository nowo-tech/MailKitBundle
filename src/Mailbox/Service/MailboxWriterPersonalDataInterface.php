<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Service;

use InvalidArgumentException;

/**
 * GDPR port of the writers recorded with delegated-mailbox sends (2.11.0, art. 15 / 17 / 20; public alias with
 * `mailboxes.enabled`): every row of `mail_kit_mailbox_send_writer` naming a host user id (`OnBehalfOf::$id`), exported
 * or erased. Exact (binary) match of the id; the erasure is complete and idempotent (a second run returns 0). Rows are
 * also deleted with their send row by `nowo:mail-kit:mailbox:purge` (`send.retention`) and by `disconnect()`.
 *
 * What MailKit sent cannot be recalled: the writer's signature and the optional `on_behalf_header` are part of the
 * message in the mailbox and at its recipients (the host's own record of the message).
 *
 * Writer ids are matched across every mailbox and tenant (audit ZFX-L6): use ids that are unique in the whole
 * application (a user UUID, not a per-tenant number). Erase after the person's sends in flight have settled: a send
 * still being composed records its writer once more when it is retried.
 *
 * Inside an open transaction on the mailbox connection the erasure joins it (savepoint). Through UserKit the
 * `mailbox_writers` eraser runs in UserKit's transaction: when the mailbox connection is another one, that erasure is
 * not atomic with the rest (run the erasure again after a failure; it is idempotent). A database without the table
 * (the host never sends on behalf and never created it) answers 0 / an empty list.
 */
interface MailboxWriterPersonalDataInterface
{
    /**
     * Deletes the writer's rows; returns how many.
     *
     * @throws InvalidArgumentException for an unacceptable id (empty, longer than 128 characters, control characters)
     */
    public function eraseWriter(string $writerId): int;

    /**
     * The writer's rows, oldest first (dates in ISO 8601, UTC).
     *
     * @throws InvalidArgumentException for an unacceptable id
     *
     * @return list<array{mailbox_id: string, idempotency_key: string, name: string, recorded_at: string, provider_message_id: string|null}>
     */
    public function exportWriter(string $writerId): array;
}
