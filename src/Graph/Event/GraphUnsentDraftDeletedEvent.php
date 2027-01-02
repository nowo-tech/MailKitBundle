<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Event;

use DateTimeImmutable;
use Nowo\MailKitBundle\Graph\GraphException;

/**
 * The delayed clean-up of an `ambiguous` Graph send read the message as a draft and deleted it (2.19.0): it was not
 * sent, and **the host may send it again**. It is the only event that gives that permission; a send that failed with a
 * retryable error gets none of the three clean-up events.
 *
 * When the answer of the delete was lost and a later try finds the draft in Deleted Items, the delete is inferred, not
 * confirmed; the message is a draft, so it was not sent.
 *
 * At least once: a clean-up message that Messenger delivers again can repeat it, so a listener acts once per `graphId`
 * (a new attempt has a new one, also with the same Message-ID). When a {@see GraphDraftFoundSentEvent} for the same
 * `graphId` was handled before, do not send again. A listener that throws fails the clean-up message, which Messenger
 * then retries. Ids only.
 */
final readonly class GraphUnsentDraftDeletedEvent
{
    /**
     * @param string $profile mailbox profile
     * @param non-empty-string $graphId immutable Graph id of the draft, as in {@see GraphException::$graphId}
     * @param string|null $messageId the Message-ID the host gave, without angle brackets (never the one Graph reports);
     *                               null when it gave none, or when the clean-up was queued before 2.19.0
     * @param DateTimeImmutable $occurredAt when the clean-up settled it
     */
    public function __construct(
        public string $profile,
        public string $graphId,
        public ?string $messageId,
        public DateTimeImmutable $occurredAt,
    ) {
    }
}
