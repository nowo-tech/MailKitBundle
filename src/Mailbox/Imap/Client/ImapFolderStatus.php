<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Client;

/**
 * The state of an opened IMAP folder (2.12.0): its UIDVALIDITY, the next UID and the message count.
 *
 * @internal
 */
final readonly class ImapFolderStatus
{
    /**
     * Status values.
     */
    public function __construct(
        public int $uidValidity,
        public int $uidNext,
        public int $exists,
    ) {
    }
}
