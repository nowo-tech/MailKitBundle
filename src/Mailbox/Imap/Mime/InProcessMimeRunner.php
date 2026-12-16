<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Mime;

use Closure;
use Nowo\MailKitBundle\Mailbox\Imap\ImapMessageParser;
use Throwable;

/**
 * Parses in this process (2.12.0): used when `imap.parse_isolation` is off or no child process can be started. Only
 * the pre-scan ({@see ImapMessageParser::mimeBounded()}) bounds its cost; nothing stops a slow parse.
 *
 * @internal
 */
final readonly class InProcessMimeRunner implements ImapMimeRunnerInterface
{
    /**
     * @param (Closure(string): ImapMimeResult)|null $library the parse (tests; null: {@see ImapMessageParser::library()})
     */
    public function __construct(private ?Closure $library = null)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function run(string $raw): ?ImapMimeResult
    {
        try {
            return $this->library instanceof Closure ? ($this->library)($raw) : ImapMessageParser::library($raw);
        } catch (Throwable) {
            return null;
        }
    }
}
