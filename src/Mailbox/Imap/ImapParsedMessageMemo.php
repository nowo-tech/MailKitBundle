<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap;

use Closure;

use function hrtime;

/**
 * The last message parsed to open one of its attachments (2.12.0, audit ZLD-v2-H-1), so a host downloading several
 * attachments of one message does not have it fetched and parsed again for each.
 *
 * One entry, kept {@see TTL_SECONDS} at most, keyed by mailbox, account, folder, UIDVALIDITY and UID (a message never
 * changes under one UIDVALIDITY). The connection and the folder check still run for every call, so a revoked login or
 * an expunged UIDVALIDITY is still noticed. Worker mode: the entry expires by itself; no reset is needed.
 *
 * @internal
 */
final class ImapParsedMessageMemo
{
    /** Seconds an entry is reused. */
    public const TTL_SECONDS = 30;

    private ?string $key = null;

    private ?ImapParsedMessage $message = null;

    private int $expires = 0;

    /**
     * @param (Closure(): int)|null $clock nanoseconds (tests); null = `hrtime(true)`
     */
    public function __construct(private readonly ?Closure $clock = null)
    {
    }

    /**
     * The message parsed for `$key`, still fresh, or null.
     */
    public function get(string $key): ?ImapParsedMessage
    {
        if ($this->message instanceof ImapParsedMessage && $this->now() >= $this->expires) {
            // Expired: the message (bodies, attachments) is released, not only ignored.
            // @igor-ignore - Clearing the one bounded entry.
            $this->key = null;
            // @igor-ignore - Same entry.
            $this->message = null;
        }

        return $this->key === $key ? $this->message : null;
    }

    /**
     * Keeps `$message` for `$key` (replacing the previous entry).
     */
    public function put(string $key, ImapParsedMessage $message): void
    {
        // @igor-ignore - One bounded entry with a short expiry (see the class doc); keys bind it to mailbox and account.
        $this->key = $key;
        // @igor-ignore - Same entry.
        $this->message = $message;
        // @igor-ignore - Same entry.
        $this->expires = $this->now() + self::TTL_SECONDS * 1_000_000_000;
    }

    private function now(): int
    {
        return $this->clock instanceof Closure ? ($this->clock)() : (int) hrtime(true);
    }
}
