<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Value;

use SensitiveParameter;

/**
 * One folder of a delegated mailbox (2.13.0), part of {@see MailboxFolderTree}. {@see $folder} is ready to be followed:
 * put it in {@see MailboxSettings::$folders} as it is.
 *
 * The display name is **untrusted text** chosen by the mailbox's owner or by another application: it may hold `/`,
 * `\`, quotes or markup and two folders may share it. Escape it when you show it, never read it as a path or an
 * identifier, and keep it out of logs: it is personal data. Control and bidirectional formatting characters are
 * replaced by a space and it is cut to {@see MAX_NAME} characters.
 */
final readonly class MailboxFolder
{
    /** Longest display name kept, in characters. */
    public const MAX_NAME = 255;

    /**
     * @param FolderRef $folder the provider's folder id
     * @param FolderRef|null $parent the listed folder it is in, or null for a top-level folder
     * @param string $displayName untrusted text, possibly empty; escape it
     * @param int $unreadCount unread items, as the provider counts them (any kind of item)
     * @param int $totalCount items, as the provider counts them (any kind of item)
     * @param string|null $wellKnownName one of {@see FolderRef::WELL_KNOWN} (`inbox`, `sentitems`…) whatever the
     *                                   language of the mailbox, or null ({@see MailboxFolderTree::$wellKnownNamesRead})
     */
    public function __construct(
        public FolderRef $folder,
        public ?FolderRef $parent,
        #[SensitiveParameter]
        public string $displayName,
        public int $unreadCount,
        public int $totalCount,
        public ?string $wellKnownName = null,
    ) {
    }
}
