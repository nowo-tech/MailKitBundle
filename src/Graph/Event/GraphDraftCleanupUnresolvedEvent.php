<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Event;

use DateTimeImmutable;
use Nowo\MailKitBundle\Graph\GraphException;

/**
 * The delayed clean-up of an `ambiguous` Graph send could not settle it (2.19.0): the message is not there any more, or it is
 * in Deleted Items and MailKit does not know that it put it there. **Do not send it again automatically**; let a person
 * decide. `$reason` says what was seen, not who did it. The values are stable: show your own text for each one, and a general
 * one for a value you do not know.
 *
 * It also follows a clean-up that deleted the draft but ended before it could report it (the worker died, for example).
 * After another clean-up event for the same `graphId` it says nothing new: ignore it, except {@see REASON_SENT_UNCONFIRMED}
 * after a {@see GraphUnsentDraftDeletedEvent}. At least once, and a listener that throws fails the clean-up message, as
 * there. Ids only.
 */
final readonly class GraphDraftCleanupUnresolvedEvent
{
    /** Graph does not find the message: deleted by a person or by an earlier run of the clean-up, or not visible yet. */
    public const REASON_NOT_FOUND = 'not_found';

    /**
     * Still a draft, but already in Deleted Items: somebody threw it away, or an earlier run of the clean-up that died before
     * it could report it. Not sent as far as Graph shows. The draft stays there.
     */
    public const REASON_DRAFT_IN_DELETED_ITEMS = 'draft_in_deleted_items';

    /**
     * Graph says that it is not a draft, but it is in Deleted Items or its folder could not be checked (a lasting refusal, or
     * no folder id). Probably sent (the sent copy was deleted afterwards), but not certain. After a
     * {@see GraphUnsentDraftDeletedEvent} it can mean that Exchange completed the send at the moment the draft was deleted:
     * an e-mail sent again may then be a duplicate.
     */
    public const REASON_SENT_UNCONFIRMED = 'sent_unconfirmed';

    /**
     * @param string $profile mailbox profile
     * @param non-empty-string $graphId immutable Graph id of the draft, as in {@see GraphException::$graphId}
     * @param string|null $messageId the Message-ID the host gave, without angle brackets (never the one Graph reports);
     *                               null when it gave none, or when the clean-up was queued before 2.19.0
     * @param self::REASON_* $reason one of the REASON_* constants
     * @param DateTimeImmutable $occurredAt when the clean-up ended
     */
    public function __construct(
        public string $profile,
        public string $graphId,
        public ?string $messageId,
        public string $reason,
        public DateTimeImmutable $occurredAt,
    ) {
    }
}
