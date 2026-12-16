<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap;

use InvalidArgumentException;

use function strtolower;
use function trim;

/**
 * Transport security of an IMAP account (2.12.0). TLS is mandatory: implicit TLS (`ssl`, usually port 993) or
 * `starttls` (usually port 143, upgraded before any credential is sent). A plain connection is refused when the account
 * is built ({@see fromConfig()}): there is no option to allow it.
 */
enum ImapEncryption: string
{
    /** Implicit TLS from the first byte (IMAPS, port 993). */
    case Ssl = 'ssl';

    /** Plain TCP upgraded with STARTTLS before the login. */
    case StartTls = 'starttls';

    /**
     * The encryption of a host setting (`ssl`, `tls` as an alias of `ssl`, or `starttls`, any case).
     *
     * @throws InvalidArgumentException for a plain connection (`none`, `plain`, empty) or an unknown value
     */
    public static function fromConfig(string $value): self
    {
        return match (strtolower(trim($value))) {
            'ssl', 'tls', 'imaps' => self::Ssl,
            'starttls'            => self::StartTls,
            default               => throw new InvalidArgumentException('IMAP needs TLS: encryption must be "ssl" (port 993) or "starttls"; plain connections are refused.'),
        };
    }

    /**
     * The usual port of this encryption (993 or 143).
     */
    public function defaultPort(): int
    {
        return $this === self::Ssl ? 993 : 143;
    }
}
