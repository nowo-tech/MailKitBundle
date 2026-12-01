<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Value;

use DateTimeImmutable;

/**
 * The result of a delegated-mailbox send (2.5.0, design section 5.3): the provider ids of the sent message (Graph
 * immutable ids survive the move to Sent Items, so `$id` is the sent copy's id too), its Message-ID (without angle
 * brackets; '' when the provider gave none yet: the sent copy delivered to the sink carries it), the provider thread,
 * the thread key and when MailKit recorded the send. `$replayed` is true when the idempotency key had already been
 * sent: nothing was sent by this call.
 *
 * 2.11.0 (D-20261129-15, Beacon "sent on behalf"): this is the send receipt. `$id` is the provider message id the host
 * stores to match the sent copy later (`SyncedMessage::$id` of `MessageOrigin::SentCopy`, and `$onBehalfOf` on it);
 * `$idempotencyKey` echoes the key; `$trackingSendId` is the `mail_kit_tracking_send` row of a tracked send (null when
 * the send is not tracked), the id `EmailTrackingReaderInterface` and `MailOpenedEvent` use.
 */
final readonly class SentMessage
{
    /**
     * @param string $internetMessageId Message-ID without angle brackets, or '' when unknown
     * @param string|null $providerThreadId provider thread id (Graph conversationId)
     * @param bool $replayed the key was already sent; this call sent nothing
     * @param string|null $idempotencyKey 2.11.0: the key of the send (null only when built by a host)
     * @param string|null $trackingSendId 2.11.0: tracking send id (32 hexadecimal characters) of a tracked send, else null
     */
    public function __construct(
        public ProviderMessageId $id,
        public string $internetMessageId,
        public ?string $providerThreadId,
        public ThreadKey $threadKey,
        public DateTimeImmutable $sentAt,
        public bool $replayed,
        public ?string $idempotencyKey = null,
        public ?string $trackingSendId = null,
    ) {
    }
}
