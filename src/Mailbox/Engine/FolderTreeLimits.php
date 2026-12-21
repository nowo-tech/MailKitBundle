<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Engine;

/**
 * Configured limits of one folder listing (2.13.0, `nowo_mail_kit.mailboxes.folder_tree`). Immutable.
 *
 * @internal
 */
final readonly class FolderTreeLimits
{
    /**
     * @param int $maxFolders `max_folders`
     * @param int $maxDepth `max_depth` (1 = top-level folders only)
     * @param int $maxCalls `max_calls` (the well-known names take one)
     * @param int $maxSeconds `max_seconds`
     */
    public function __construct(
        public int $maxFolders = 500,
        public int $maxDepth = 10,
        public int $maxCalls = 50,
        public int $maxSeconds = 20,
    ) {
    }
}
