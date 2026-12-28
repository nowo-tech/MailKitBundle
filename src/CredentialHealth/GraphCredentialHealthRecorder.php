<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\CredentialHealth;

use DateTimeImmutable;
use Nowo\CredentialHealthContract\CredentialKind;
use Nowo\CredentialHealthContract\CredentialRevokedEvent;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\Clock\NativeClock;
use Throwable;

/**
 * 2.16.0 (credential health): records the outcome of each Entra token request {@see GraphTokenProvider} makes with a
 * Graph profile's client secret, for {@see MailKitCredentialHealthReporter}: a success, or a failure Entra blamed on
 * the application (or transport) as {@see TokenEndpointOutcomes} classifies it. A caller error (`invalid_request`,
 * `invalid_scope`, an unknown tenant) is not recorded.
 *
 * When Entra says the secret expired (`AADSTS7000222`) or the application was disabled (`AADSTS7000112`) and this
 * worker's conditional write made the transition, {@see CredentialRevokedEvent} is dispatched once, after the write
 * committed (each statement auto-commits on the store's own connection). Recording never breaks a token request: a
 * store failure (table missing, database down, a lock timeout) and a failing listener are logged at `warning` with the
 * exception class only. Stateless (FrankenPHP worker mode, kernel reset off).
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final readonly class GraphCredentialHealthRecorder
{
    /**
     * @param CredentialHealthStore $store outcome store
     * @param string $applicationSecret key of the credential marker (`kernel.secret`, {@see CredentialHealthKeys::marker()})
     * @param EventDispatcherInterface|null $events dispatcher of {@see CredentialRevokedEvent} (null: no event)
     */
    public function __construct(
        private CredentialHealthStore $store,
        #[SensitiveParameter]
        private string $applicationSecret,
        private ?ClockInterface $clock = null,
        private ?EventDispatcherInterface $events = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * When a token request starts (Unix seconds): pass it to {@see self::record()} with its success.
     */
    public function startedAt(): int
    {
        return $this->now();
    }

    /**
     * Records the outcome of a token request.
     *
     * @param TokenOutcome|null $outcome null: the answer was about the request, not the credential (nothing recorded)
     * @param int|null $startedAt when the request started ({@see self::startedAt()}); a success clears a revocation only
     *                            when it is older than this (default: now)
     */
    public function record(#[SensitiveParameter] GraphMailbox $mailbox, ?TokenOutcome $outcome, ?int $startedAt = null): void
    {
        $key = CredentialHealthKeys::graphProfile($mailbox->profile);
        if (!$outcome instanceof TokenOutcome || $key === null) {
            return;
        }
        $now   = $this->now();
        $moved = false;
        try {
            $marker = CredentialHealthKeys::marker($mailbox, $this->applicationSecret);
            if ($outcome->success) {
                $this->store->recordSuccess($key, $marker, $now, $startedAt ?? $now);
            } else {
                $moved = $this->store->recordFailure($key, $marker, $outcome, $now);
            }
        } catch (Throwable $e) {
            $this->logger?->warning('Mail Kit credential health outcome could not be recorded ({exception_class}).', ['bundle' => 'NowoMailKitBundle', 'exception_class' => $e::class]);

            return;
        }
        if ($moved && $outcome->category instanceof FailureCategory) {
            $this->dispatch($key, $outcome->category, $outcome->code, $now);
        }
    }

    /**
     * After the durable write, outside it: a listener that throws is logged with its class only.
     */
    private function dispatch(string $key, FailureCategory $category, ?string $code, int $now): void
    {
        if (!$this->events instanceof EventDispatcherInterface) {
            return;
        }
        try {
            $this->events->dispatch(new CredentialRevokedEvent(
                CredentialHealthKeys::KIT,
                $key,
                CredentialHealthKeys::GRAPH_PROVIDER,
                CredentialKind::ClientSecret,
                null,
                new DateTimeImmutable('@' . $now),
                $category,
                $code,
            ));
        } catch (Throwable $e) {
            $this->logger?->warning('Mail Kit credential revoked event listener failed ({exception_class}).', ['bundle' => 'NowoMailKitBundle', 'exception_class' => $e::class]);
        }
    }

    private function now(): int
    {
        return ($this->clock ?? new NativeClock())->now()->getTimestamp();
    }
}
