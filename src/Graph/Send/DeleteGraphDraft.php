<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Send;

/**
 * Messenger message (1.9, audit NQ-L5): delete a draft left by an ambiguous send, **only if it is still a draft**
 * when the message is handled (dispatched with a `DelayStamp` of `graph.draft_cleanup.delay_ms`). Ids only.
 *
 * A message queued before 2.19.0 has no `$messageId`: the native serializer leaves that property uninitialised, so read
 * it with `??`.
 */
final class DeleteGraphDraft
{
    /**
     * 2.19.0: the clean-up deleted this draft and Graph confirmed it. Set by the handler, never by the sender of the message:
     * Messenger's retry sends the same object, so the next try knows whose delete it was. Lost, without harm, when the worker
     * dies before the retry is stored or when the transport sends the received body again (Symfony's JSON serializer): the
     * next try then decides from what Graph answers.
     */
    public bool $draftDeleted = false;

    /**
     * 2.19.0: the clean-up tried to delete this draft and got no usable answer (timeout, 5xx, 429). A later try that finds the
     * draft in Deleted Items takes that delete as done. Set and lost like {@see $draftDeleted}.
     */
    public bool $deleteTried = false;

    /**
     * @param string $profile mailbox profile
     * @param string $graphId immutable Graph id of the draft
     * @param string|null $messageId 2.19.0: the Message-ID the host gave ({@see GraphOutgoingMail::$messageId}, without angle
     *                               brackets), null when it gave none
     */
    public function __construct(
        public readonly string $profile,
        public readonly string $graphId,
        public readonly ?string $messageId = null,
    ) {
    }
}
