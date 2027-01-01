<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support;

use Closure;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Throwable;

use function count;

/**
 * Messenger bus that keeps the dispatched messages (no handler).
 */
final class RecordingBus implements MessageBusInterface
{
    /** @var list<object> */
    public array $messages = [];

    /** @var list<array<StampInterface>> */
    public array $stamps = [];

    /** Thrown by the dispatch that would be number `$failAt` (0-based); null = never. */
    public ?Throwable $failure = null;

    public int $failAt = 0;

    /** @var (Closure(object): void)|null runs before a message is kept (throw to refuse that message) */
    public ?Closure $before = null;

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        if ($this->failure instanceof Throwable && count($this->messages) === $this->failAt) {
            throw $this->failure;
        }
        if ($this->before instanceof Closure) {
            ($this->before)($message);
        }
        $this->messages[] = $message instanceof Envelope ? $message->getMessage() : $message;
        $this->stamps[]   = $stamps;

        return Envelope::wrap($message, $stamps);
    }
}
