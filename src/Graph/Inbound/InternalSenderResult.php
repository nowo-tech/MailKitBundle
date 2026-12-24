<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound;

use InvalidArgumentException;

/**
 * The internal-sender verdict of a Graph inbound message and, when it is not internal, the reason (2.15.0).
 * Invariant: `$reason` is null if and only if `$verdict` is {@see InternalSenderVerdict::Internal}.
 */
final class InternalSenderResult
{
    /**
     * @param InternalSenderVerdict $verdict the verdict
     * @param InternalSenderReason|null $reason why it is not internal (null for Internal)
     *
     * @throws InvalidArgumentException when the invariant does not hold
     */
    public function __construct(
        public readonly InternalSenderVerdict $verdict,
        public readonly ?InternalSenderReason $reason,
    ) {
        if ((!$reason instanceof InternalSenderReason) !== ($verdict === InternalSenderVerdict::Internal)) {
            throw new InvalidArgumentException('An internal-sender result has a reason if and only if it is not internal.');
        }
    }

    /**
     * The internal verdict.
     */
    public static function internal(): self
    {
        return new self(InternalSenderVerdict::Internal, null);
    }

    /**
     * A verdict of none, with its reason.
     */
    public static function none(InternalSenderReason $reason): self
    {
        return new self(InternalSenderVerdict::None, $reason);
    }

    /**
     * True for the internal verdict.
     */
    public function isInternal(): bool
    {
        return $this->verdict === InternalSenderVerdict::Internal;
    }
}
