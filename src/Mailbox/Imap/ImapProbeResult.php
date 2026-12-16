<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap;

/**
 * The answer of a *Test connection* (2.12.0, {@see ImapConnectionProbeInterface}): whether MailKit could reach the
 * server through its guard, establish TLS, log in and open the followed folder (no message is read), and whether the
 * processed folder exists yet (it is created at the first acknowledgement otherwise).
 */
final readonly class ImapProbeResult
{
    /** The guard refused the server address (private, reserved, local or cloud metadata). */
    public const HOST_NOT_ALLOWED = 'host_not_allowed';

    /** The server name resolves to no address. */
    public const HOST_UNRESOLVABLE = 'host_unresolvable';

    /** The server could not be reached, or TLS failed (certificate, protocol). */
    public const CONNECT_FAILED = 'connect_failed';

    /** The server refused the credentials. */
    public const AUTH_FAILED = 'auth_failed';

    /** The followed folder does not exist or cannot be opened. */
    public const FOLDER_MISSING = 'folder_missing';

    /** The server answered a command with an error, or the connection broke or timed out. */
    public const PROTOCOL_ERROR = 'protocol_error';

    /** An XOAUTH2 account was probed without an access token. */
    public const TOKEN_MISSING = 'token_missing';

    /**
     * @param string|null $failure null when the probe passed, else one of the constants
     * @param bool $processedFolderExists the processed folder exists (false also when the probe failed earlier)
     * @param int $durationMs wall time of the probe
     */
    public function __construct(
        public ?string $failure,
        public bool $processedFolderExists,
        public int $durationMs,
    ) {
    }

    /**
     * True when the server, TLS, the login and the folder all worked.
     */
    public function isOk(): bool
    {
        return $this->failure === null;
    }
}
