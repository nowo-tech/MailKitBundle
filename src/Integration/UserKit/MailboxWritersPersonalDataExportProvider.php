<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Integration\UserKit;

use Nowo\MailKitBundle\Mailbox\Port\MailboxWriterResolverInterface;
use Nowo\MailKitBundle\Mailbox\Service\MailboxWriterPersonalDataInterface;
use Nowo\UserKitBundle\PersonalData\PersonalDataExportProviderInterface;

/**
 * UserKit personal-data export section `mailbox_writers` (2.11.0; registered like
 * {@see MailboxWritersPersonalDataEraser}): the delegated-mailbox sends the user wrote on an owner's behalf (mailbox,
 * key, display name, date, provider message id).
 */
final readonly class MailboxWritersPersonalDataExportProvider implements PersonalDataExportProviderInterface
{
    /** Section key (stable). */
    public const SECTION = 'mailbox_writers';

    /** Tag priority (UserKit's built-in sections use negative priorities). */
    public const PRIORITY = 0;

    /**
     * Wires the provider.
     */
    public function __construct(
        private MailboxWriterPersonalDataInterface $writers,
        private MailboxWriterResolverInterface $ids,
    ) {
    }

    /**
     * `mailbox_writers`.
     */
    public function getSectionKey(): string
    {
        return self::SECTION;
    }

    /**
     * Every user: one without a writer id gets an empty section.
     */
    public function supports(object $user): bool
    {
        return true;
    }

    /**
     * Rows of every writer id of the user.
     *
     * @return list<array<string, mixed>>
     */
    public function export(object $user): array
    {
        $rows = [];
        foreach ($this->ids->writerIdsFor($user) as $writerId) {
            foreach ($this->writers->exportWriter($writerId) as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
