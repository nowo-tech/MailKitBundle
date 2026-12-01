<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Integration\UserKit;

use Nowo\MailKitBundle\Mailbox\Port\MailboxWriterResolverInterface;
use Nowo\MailKitBundle\Mailbox\Service\MailboxWriterPersonalDataInterface;
use Nowo\UserKitBundle\PersonalData\ErasureRequest;
use Nowo\UserKitBundle\PersonalData\PersonalDataEraserInterface;

/**
 * UserKit personal-data eraser `mailbox_writers` (2.11.0; registered with `mailboxes.enabled`, `personal_data.enabled`
 * and UserKit installed): deletes the writer rows of every writer id of the user ({@see MailboxWriterResolverInterface})
 * recorded with delegated-mailbox sends made on behalf. Runs before the host identity eraser (priority
 * {@see self::PRIORITY}), while the account still has its id; inside UserKit's transaction the statements join it.
 */
final readonly class MailboxWritersPersonalDataEraser implements PersonalDataEraserInterface
{
    /** Eraser key (stable). */
    public const KEY = 'mailbox_writers';

    /** Tag priority: before the host identity eraser (REQ-DATA-002). */
    public const PRIORITY = 110;

    /**
     * Wires the eraser.
     */
    public function __construct(
        private MailboxWriterPersonalDataInterface $writers,
        private MailboxWriterResolverInterface $ids,
    ) {
    }

    /**
     * `mailbox_writers`.
     */
    public function getKey(): string
    {
        return self::KEY;
    }

    /**
     * Every user: one without a writer id simply has nothing to erase.
     */
    public function supports(object $user): bool
    {
        return true;
    }

    /**
     * Erases the rows of every writer id of the user (no flush).
     */
    public function erase(ErasureRequest $request): void
    {
        foreach ($this->ids->writerIdsFor($request->user) as $writerId) {
            $this->writers->eraseWriter($writerId);
        }
    }
}
