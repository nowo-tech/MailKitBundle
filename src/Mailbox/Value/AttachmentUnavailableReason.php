<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Value;

use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;

/**
 * Why the provider answered an attachment read with a permanent error (2.17.0): the attachment is listed on the synced
 * message without its details or content, and MailKit never reads it again. Only the code is kept: no provider answer,
 * message or error code.
 */
enum AttachmentUnavailableReason: string
{
    /**
     * HTTP 400: the provider refuses to read this attachment (a corrupt or unsupported part). Only an on-demand `open()`
     * reports it; the sync no longer does since 2.17.2.
     */
    case Refused = 'refused';

    /** HTTP 404: the attachment no longer exists. */
    case NotFound = 'not_found';

    /** HTTP 410: the attachment was removed for good. */
    case Gone = 'gone';

    /**
     * The reason of a permanent attachment read failure (HTTP 400, 404 or 410 on `get_attachment`), or null for any
     * other failure (throttling and 5xx stay transient and are retried with their backoff).
     */
    public static function fromFailure(MailboxProviderFailure $failure): ?self
    {
        if ($failure->isRetryable() || $failure->reason === MailboxProviderFailure::TOO_LARGE || $failure->operation !== 'get_attachment') {
            return null;
        }

        return match ($failure->status) {
            400     => self::Refused,
            404     => self::NotFound,
            410     => self::Gone,
            default => null,
        };
    }
}
