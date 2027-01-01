<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound\Message;

use Closure;
use Nowo\MailKitBundle\Concurrency\DispatchFailures;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\Inbound\GraphDeltaSweeper;
use Nowo\MailKitBundle\Graph\Inbound\GraphInboundProcessor;
use Nowo\MailKitBundle\Graph\Inbound\GraphInboundProfilesProviderInterface;
use Nowo\MailKitBundle\Graph\Inbound\GraphSubscriptionManager;
use Nowo\MailKitBundle\Graph\Inbound\Store\GraphInboundStore;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\NativeClock;
use Throwable;

use function in_array;

/**
 * Messenger handler of the three inbound messages (1.9; registered with `messenger.message_handler` tags, one per
 * message class). Stateless.
 */
final class GraphInboundMessageHandler
{
    /**
     * @param int $maxPages pages of one sweep run
     * @param int $retentionDays idempotency records kept (purged after each sweep run)
     */
    public function __construct(
        private readonly GraphInboundProcessor $processor,
        private readonly GraphDeltaSweeper $sweeper,
        private readonly GraphSubscriptionManager $subscriptions,
        private readonly GraphInboundProfilesProviderInterface $profiles,
        private readonly GraphInboundStore $store,
        private readonly int $maxPages = 20,
        private readonly int $retentionDays = 30,
        private readonly ?ClockInterface $clock = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Fetches and processes one message.
     */
    public function fetch(FetchGraphMessage $message): void
    {
        $this->processor->process($message->profile, $message->graphMessageId);
    }

    /**
     * Sweeps one or every inbound profile, then purges old idempotency records. 2.18.1: a failing profile does not stop
     * the others nor the purge, unless the message transport is down; the failure is thrown afterwards. In a
     * transaction on the inbound connection (`doctrine_transaction`) that failure rolls back the links and the purge.
     *
     * @throws Throwable the last failure
     */
    public function sweep(SweepGraphMailbox $message): void
    {
        $this->each($message->profile, 'Microsoft Graph mailbox not swept.', fn (string $profile): array => $this->sweeper->sweep($profile, $this->maxPages));
    }

    /**
     * Deletes idempotency records older than `retention_days` (after sweeps and renewals, audit NQ-I7).
     */
    private function purge(): void
    {
        $this->store->purge(($this->clock ?? new NativeClock())->now()->getTimestamp() - $this->retentionDays * 86_400);
    }

    /**
     * Creates / renews the subscriptions of one or every inbound profile (a failing profile does not stop the others; the
     * failure is thrown afterwards).
     *
     * @throws Throwable the last failure
     */
    public function renew(RenewGraphSubscriptions $message): void
    {
        $this->each($message->profile, 'Microsoft Graph subscription not renewed.', fn (string $profile): string => $this->subscriptions->ensure($profile, $message->reason, $message->subscriptionId));
    }

    /**
     * Runs the work for one or every inbound profile, then the purge; a failure is logged (its class, and the reason and
     * status of a Graph one) and the last one is thrown at the end, so Messenger or the command still sees it.
     *
     * @param Closure(string): mixed $work
     *
     * @throws Throwable
     */
    private function each(?string $only, string $warning, Closure $work): void
    {
        $last = null;
        foreach ($this->targets($only) as $profile) {
            try {
                $work($profile);
            } catch (Throwable $failure) {
                $this->logger?->warning($warning, ['bundle' => 'NowoMailKitBundle', 'profile' => $profile, 'error' => $failure::class] + ($failure instanceof GraphException ? ['reason' => $failure->reason, 'status' => $failure->status] : []));
                $last = $failure;
                if (DispatchFailures::transportDown($failure) instanceof Throwable) {
                    // Nothing more can be enqueued: no call to Graph for the next profiles.
                    break;
                }
            }
        }
        $this->purge();
        if ($last instanceof Throwable) {
            throw $last;
        }
    }

    /**
     * Every inbound profile, or the one given; an explicit profile outside the inbound list is refused (2.10.3).
     *
     * @throws GraphException when the given profile is not an inbound profile
     *
     * @return list<string>
     */
    private function targets(?string $profile): array
    {
        $inbound = $this->profiles->inboundProfiles();
        if ($profile === null) {
            return $inbound;
        }
        if (!in_array($profile, $inbound, true)) {
            throw new GraphException('The mailbox profile is not an inbound profile.', GraphException::REASON_CONFIGURATION);
        }

        return [$profile];
    }
}
