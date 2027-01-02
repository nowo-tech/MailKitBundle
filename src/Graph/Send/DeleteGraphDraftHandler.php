<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Send;

use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

use function preg_match;

/**
 * Messenger handler of {@see DeleteGraphDraft} (registered with `graph.draft_cleanup.bus`).
 *
 * 2.19.0: a state that cannot be read, a failed delete or a failing event listener fails the message, so Messenger retries
 * it and its failure transport keeps it.
 */
final class DeleteGraphDraftHandler
{
    /** Graph ids accepted (as for inbound messages). */
    private const ID_PATTERN = '/^[A-Za-z0-9+\/=_@.-]{1,512}\z/';

    /**
     * @param GraphMailSender $sender reads `isDraft` and deletes
     */
    public function __construct(
        private readonly GraphMailSender $sender,
    ) {
    }

    /**
     * Deletes the draft when it is still a draft, and reports the outcome.
     *
     * @throws UnrecoverableMessageHandlingException for a malformed Graph id
     */
    public function __invoke(DeleteGraphDraft $message): void
    {
        if (preg_match(self::ID_PATTERN, $message->graphId) !== 1) {
            throw new UnrecoverableMessageHandlingException('Microsoft Graph draft clean-up: malformed message id; nothing read or deleted.');
        }
        $this->sender->cleanUp($message);
    }
}
