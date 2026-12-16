<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap;

use InvalidArgumentException;
use LogicException;
use Nowo\MailKitBundle\Mailbox\Port\MailboxImapAccountProviderInterface;
use SensitiveParameter;
use SensitiveParameterValue;

use function is_string;
use function preg_match;
use function rtrim;
use function strlen;
use function strtolower;
use function trim;

/**
 * The IMAP account of one mailbox (2.12.0), as the host's
 * {@see MailboxImapAccountProviderInterface} serves it: server, port, mandatory TLS,
 * user name, password (or XOAUTH2), the followed folder and the folder processed messages are moved to.
 *
 * Every value is validated here (REQ-RUNTIME-004 rule 9: a provider is never trusted): a plain connection cannot be
 * expressed ({@see ImapEncryption}), control characters are refused in every field, and the two folders must differ.
 * The password is wrapped: dumps show `[redacted]` and serialisation is refused. Keep it in encrypted storage on your
 * side (InstanceSettings encrypted field, RuntimeEnv encrypted value); MailKit never stores, logs or caches it.
 */
final class ImapAccount
{
    /** Default followed folder. */
    public const DEFAULT_FOLDER = 'INBOX';

    /** Default folder processed messages are moved to (created when missing). */
    public const DEFAULT_PROCESSED_FOLDER = 'Processed';

    /** Longest password accepted. */
    public const MAX_PASSWORD_LENGTH = 1024;

    /** Accepted host: no whitespace, path, user info, query or control character (the host guard checks the rest). */
    private const HOST_PATTERN = '/^[^\s\/@?#\\\\\x00-\x1F\x7F]{1,253}\z/u';

    /** Accepted user name and folder name: 1 to 255 characters, no control character; folders also no `*` or `%`. */
    private const NAME_PATTERN = '/^[^\x00-\x1F\x7F]{1,255}\z/u';

    /** Lower-cased host name or IP address, without brackets and trailing dot. */
    public readonly string $host;

    /** Port (the encryption's usual one when the provider gives none). */
    public readonly int $port;

    /** The password, wrapped (null with XOAUTH2). */
    private readonly ?SensitiveParameterValue $password;

    /**
     * @throws InvalidArgumentException on any invalid value
     */
    private function __construct(
        string $host,
        ?int $port,
        public readonly ImapEncryption $encryption,
        public readonly string $username,
        public readonly ImapAuthMode $authMode,
        #[SensitiveParameter]
        ?string $password,
        public readonly string $folder,
        public readonly string $processedFolder,
    ) {
        $host = strtolower(rtrim(trim(trim($host), '[]'), '.'));
        if (preg_match(self::HOST_PATTERN, $host) !== 1) {
            throw new InvalidArgumentException('The IMAP host must be a host name or an IP address.');
        }
        $port ??= $encryption->defaultPort();
        if ($port < 1 || $port > 65_535) {
            throw new InvalidArgumentException('The IMAP port must be between 1 and 65535.');
        }
        if (preg_match(self::NAME_PATTERN, $username) !== 1 || trim($username) === '') {
            throw new InvalidArgumentException('The IMAP user name must be 1 to 255 characters without control characters.');
        }
        if ($authMode === ImapAuthMode::Password && (!is_string($password) || $password === '' || strlen($password) > self::MAX_PASSWORD_LENGTH || preg_match('/[\x00\r\n]/', $password) === 1)) {
            throw new InvalidArgumentException('The IMAP password must be 1 to 1024 bytes without NUL or line breaks.');
        }
        foreach ([$folder, $processedFolder] as $name) {
            if (preg_match(self::NAME_PATTERN, $name) !== 1 || trim($name) !== $name || preg_match('/[*%]/', $name) === 1) {
                throw new InvalidArgumentException('An IMAP folder name must be 1 to 255 characters without control characters, "*", "%" or surrounding spaces.');
            }
        }
        if (strtolower($folder) === strtolower($processedFolder)) {
            throw new InvalidArgumentException('The IMAP processed folder must differ from the followed folder.');
        }
        $this->host     = $host;
        $this->port     = $port;
        $this->password = $password !== null && $authMode === ImapAuthMode::Password ? new SensitiveParameterValue($password) : null;
    }

    /**
     * An account that logs in with a password.
     *
     * @param int|null $port null = the encryption's usual port (993 / 143)
     *
     * @throws InvalidArgumentException on any invalid value
     */
    public static function withPassword(
        string $host,
        ?int $port,
        ImapEncryption $encryption,
        string $username,
        #[SensitiveParameter]
        string $password,
        string $folder = self::DEFAULT_FOLDER,
        string $processedFolder = self::DEFAULT_PROCESSED_FOLDER,
    ): self {
        return new self($host, $port, $encryption, $username, ImapAuthMode::Password, $password, $folder, $processedFolder);
    }

    /**
     * An account that logs in with `AUTHENTICATE XOAUTH2` and the token of the host's token provider.
     *
     * @param int|null $port null = the encryption's usual port (993 / 143)
     *
     * @throws InvalidArgumentException on any invalid value
     */
    public static function withXOAuth2(
        string $host,
        ?int $port,
        ImapEncryption $encryption,
        string $username,
        string $folder = self::DEFAULT_FOLDER,
        string $processedFolder = self::DEFAULT_PROCESSED_FOLDER,
    ): self {
        return new self($host, $port, $encryption, $username, ImapAuthMode::XOAuth2, null, $folder, $processedFolder);
    }

    /**
     * The password, for the `LOGIN` command only.
     *
     * @throws LogicException for an XOAUTH2 account
     */
    public function revealPassword(): string
    {
        $value = $this->password?->getValue();
        if (!is_string($value)) {
            throw new LogicException('This IMAP account logs in with XOAUTH2: it has no password.');
        }

        return $value;
    }

    /**
     * A stable id of the account (server, port and user name; never the password): what MailKit binds to the mailbox.
     */
    public function accountId(): string
    {
        return 'imap:' . $this->host . ':' . $this->port . ':' . $this->username;
    }

    /**
     * Debug output without the password.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'host'            => $this->host,
            'port'            => $this->port,
            'encryption'      => $this->encryption,
            'username'        => '[redacted]',
            'authMode'        => $this->authMode,
            'password'        => '[redacted]',
            'folder'          => $this->folder,
            'processedFolder' => $this->processedFolder,
        ];
    }

    /**
     * Serialisation is refused (credentials must never reach a cache, a queue or a log).
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('An IMAP account cannot be serialized.');
    }

    /**
     * Unserialisation is refused.
     *
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('An IMAP account cannot be unserialized.');
    }
}
