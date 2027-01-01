<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Concurrency;

use Closure;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Throwable;

use function array_shift;
use function array_values;

/**
 * Finds the cause of a failed Messenger dispatch (2.18.1). On a synchronous transport the failure of the handler, and of
 * a message the handler dispatches, comes back wrapped (`HandlerFailedException`), at any depth. Stateless.
 *
 * @internal
 */
final class DispatchFailures
{
    /**
     * The failure that says the message transport is down, or null.
     */
    public static function transportDown(Throwable $failure): ?Throwable
    {
        return self::find($failure, static fn (Throwable $cause): bool => $cause instanceof TransportException);
    }

    /**
     * The first failure that matches among the given one, those it wraps and their previous ones.
     *
     * @param Closure(Throwable): bool $matches
     */
    public static function find(Throwable $failure, Closure $matches): ?Throwable
    {
        $queue = [$failure];
        while ($queue !== []) {
            $current = array_shift($queue);
            if ($matches($current)) {
                return $current;
            }
            if ($current instanceof WrappedExceptionsInterface) {
                // Its previous one is the first it wraps.
                $queue = [...$queue, ...array_values($current->getWrappedExceptions())];
            } elseif ($current->getPrevious() instanceof Throwable) {
                $queue[] = $current->getPrevious();
            }
        }

        return null;
    }
}
