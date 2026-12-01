<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Port;

use InvalidArgumentException;
use Nowo\MailKitBundle\Mailbox\Value\OnBehalfOf;
use Stringable;

use function is_int;
use function is_string;
use function method_exists;

/**
 * Default {@see MailboxWriterResolverInterface} (2.11.0): the user's `getId()` as a string (int, string or Stringable,
 * e.g. a Uid) when it is an acceptable writer id ({@see OnBehalfOf::validId()}); otherwise none.
 */
final readonly class DefaultMailboxWriterResolver implements MailboxWriterResolverInterface
{
    /**
     * `[(string) $user->getId()]`, or `[]`.
     *
     * @return list<string>
     */
    public function writerIdsFor(object $user): array
    {
        if (!method_exists($user, 'getId')) {
            return [];
        }
        $id = $user->getId();
        $id = is_int($id) || $id instanceof Stringable ? (string) $id : $id;
        if (!is_string($id)) {
            return [];
        }

        try {
            return [OnBehalfOf::validId($id)];
        } catch (InvalidArgumentException) {
            return [];
        }
    }
}
