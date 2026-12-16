<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Client;

use RuntimeException;

/**
 * A failed IMAP step (2.12.0) with a fixed message: never the server's answer, a credential, a folder or an address.
 *
 * @internal
 */
final class ImapFailure extends RuntimeException
{
    /** The server could not be reached, or TLS could not be established. */
    public const CONNECT = 'connect_failed';

    /** The server refused the credentials. */
    public const AUTH = 'auth_failed';

    /** The folder does not exist or cannot be opened. */
    public const FOLDER_MISSING = 'folder_missing';

    /** The server answered a command with an error, or the connection broke or timed out mid-command. */
    public const PROTOCOL = 'protocol_error';

    /** The host guard refused the server: private, reserved, local or cloud-metadata address (no connection made). */
    public const HOST_NOT_ALLOWED = 'host_not_allowed';

    /** The server's name resolves to no address (no connection made). */
    public const HOST_UNRESOLVABLE = 'host_unresolvable';

    /** The isolated MIME parse could not run (disk, child process, PHP binary): not the message's doing. */
    public const PARSE_UNAVAILABLE = 'parse_unavailable';

    /**
     * @param string $kind one of the constants
     */
    public function __construct(public readonly string $kind, string $step)
    {
        parent::__construct('IMAP ' . $step . ' failed (' . $kind . ').');
    }
}
