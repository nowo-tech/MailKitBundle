<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Engine;

/**
 * Why {@see MailboxSyncEngine::peek()} has no session for a mailbox (2.19.0).
 *
 * @internal
 */
enum MailboxAbsence
{
    /** Unknown to MailKit, paused here, or its provider is not enabled. */
    case NotActive;

    /** The host's directory no longer knows it: the next real work disconnects it. */
    case GoneFromDirectory;

    /** Paused in the host's directory: the next real work pauses it here. */
    case PausedByHost;
}
