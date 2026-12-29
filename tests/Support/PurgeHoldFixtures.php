<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support;

use Doctrine\DBAL\Connection;

use function hash;
use function sprintf;

/**
 * Seeds settled send rows with their writers and tracked links (2.17.0 purge hold tests).
 */
final class PurgeHoldFixtures
{
    /**
     * Per send: one settled send row (`failed`, no provider id: its writer goes with it), one writer and two tracked
     * links, all last touched at `$at`.
     */
    public static function seed(Connection $connection, string $prefix, string $mailbox, int $sends, int $at): void
    {
        for ($i = 1; $i <= $sends; ++$i) {
            $key = sprintf('key-%s-%06d', $mailbox, $i);
            $connection->insert($prefix . 'mail_kit_mailbox_send', ['mailbox_id' => $mailbox, 'idempotency_key' => $key, 'payload_hash' => 'h', 'status' => 'failed', 'claim_token' => 't', 'attempts' => 1, 'row_version' => 0, 'claimed_at' => $at, 'updated_at' => $at]);
            $connection->insert($prefix . 'mail_kit_mailbox_send_writer', ['mailbox_id' => $mailbox, 'idempotency_key' => $key, 'writer_id' => 'u-1', 'writer_name' => 'Ana', 'recorded_at' => $at]);
            foreach ([1, 2] as $position) {
                $connection->insert($prefix . 'mail_kit_mailbox_send_link', ['mailbox_id' => $mailbox, 'idempotency_key' => $key, 'position' => $position, 'tracked_hash' => hash('sha256', $key . $position), 'tracked_url' => 'https://t.example/' . $position, 'original_url' => 'https://example.com/' . $position, 'send_id' => 's' . $i, 'recorded_at' => $at]);
            }
        }
    }

    /**
     * Rows of one mailbox in one table (`send`, `send_writer` or `send_link`).
     */
    public static function rows(Connection $connection, string $prefix, string $table, string $mailbox): int
    {
        return (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $prefix . 'mail_kit_mailbox_' . $table . ' WHERE mailbox_id = ?', [$mailbox]);
    }
}
