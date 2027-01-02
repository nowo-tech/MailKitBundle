<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Send;

/**
 * What Graph says about the message of an unclear send (2.19.0).
 *
 * @internal
 */
enum GraphDraftState
{
    /** `isDraft: true`. */
    case Draft;

    /** `isDraft: false`: sent (immutable ids keep the draft's id). */
    case Sent;

    /** 404: not there, so nothing proves that it was sent or that it was not. */
    case Gone;

    /** No usable answer right now. */
    case Unreadable;
}
