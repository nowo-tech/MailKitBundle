<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Event;

use DateTimeImmutable;
use Nowo\MailKitBundle\Graph\GraphException;

/**
 * The delayed clean-up of an `ambiguous` Graph send read the message as no longer a draft (2.19.0): **it was sent, do not
 * send it again**. Only for an explicit `isDraft: false`; a message that is not there gives
 * {@see GraphDraftCleanupUnresolvedEvent}. Graph does not say who sent it: a person may have sent the draft by hand. Sent
 * means submitted, not delivered to the recipient.
 *
 * It is the last word for its `graphId`: it wins over the other two events, whatever the order. After a
 * {@see GraphUnsentDraftDeletedEvent} (Exchange completed the send at the moment the draft was deleted) it says that an
 * e-mail sent again is a duplicate. At least once, and a listener that throws fails the clean-up message, as there. Ids
 * only.
 */
final readonly class GraphDraftFoundSentEvent
{
    /**
     * @param string $profile mailbox profile
     * @param non-empty-string $graphId immutable Graph id of the draft, as in {@see GraphException::$graphId}
     *                                  (the sent copy keeps it)
     * @param string|null $messageId the Message-ID the host gave, without angle brackets (never the one Graph reports);
     *                               null when it gave none, or when the clean-up was queued before 2.19.0
     * @param DateTimeImmutable $occurredAt when the clean-up settled it (not when the message was sent)
     * @param string|null $conversationId Graph conversation id, when the same answer carries it
     */
    public function __construct(
        public string $profile,
        public string $graphId,
        public ?string $messageId,
        public DateTimeImmutable $occurredAt,
        public ?string $conversationId = null,
    ) {
    }
}
