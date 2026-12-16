<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Client;

/**
 * A quoted string read from a `FETCH` answer (2.12.0): kept apart from an atom such as `NIL`.
 *
 * @internal
 */
final readonly class QuotedValue
{
    /**
     * @param string $value the string, unescaped
     */
    public function __construct(public string $value)
    {
    }
}
