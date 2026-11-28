<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Check;

use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

use function hash;
use function in_array;
use function max;

/**
 * Default {@see GraphMailboxCheckerInterface} (2.10.0). The token step asks Entra for a fresh token
 * ({@see GraphTokenProvider::refresh()}: the cache is overwritten only on success, so an Entra outage or throttling during
 * a check never takes the senders' cached token away); the mailbox step reads the inbox folder id with **that** token
 * through the bundle's Graph client — the same client, HTTP client, `graph.timeout`, `max_redirects: 0`,
 * Graph-host-only bearer token and size-bounded answer as the sender — without the retry after a 401 (a fresh token that
 * is refused means the access is denied). Nothing is sent and no message is read.
 *
 * Two rate limits, both consumed before any call: `graph.mailbox_check.rate_limit` per mailbox (tenant, client id,
 * address) and `graph.mailbox_check.token_rate_limit` per app registration (tenant, client id), so varying the address
 * cannot multiply token requests. Stateless (FrankenPHP worker mode, kernel reset false): nothing is kept between calls;
 * the token lives only in the per-check credential and is never returned or logged.
 */
final readonly class GraphMailboxChecker implements GraphMailboxCheckerInterface
{
    /** Operation label of the mailbox call in logs and errors. */
    public const OPERATION = 'mailbox check';

    /** Largest answer of the mailbox call (the folder id fits in a few hundred bytes). */
    public const MAX_RESPONSE_BYTES = 65_536;

    /**
     * @param RateLimiterFactoryInterface|null $limiter limiter per mailbox (null: no limit)
     * @param RateLimiterFactoryInterface|null $tokenLimiter limiter per app registration (null: no limit)
     */
    public function __construct(
        private GraphTokenProvider $tokens,
        private GraphApiClient $client,
        private ?RateLimiterFactoryInterface $limiter = null,
        private ?LoggerInterface $logger = null,
        private ?RateLimiterFactoryInterface $tokenLimiter = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function check(GraphMailbox $mailbox): GraphMailboxCheck
    {
        foreach ([
            [$this->limiter, $mailbox->tenantId . "\n" . $mailbox->clientId . "\n" . $mailbox->address],
            [$this->tokenLimiter, $mailbox->tenantId . "\n" . $mailbox->clientId],
        ] as [$limiter, $key]) {
            if (!$limiter instanceof RateLimiterFactoryInterface) {
                continue;
            }
            $limit = $limiter->create(hash('sha256', $key))->consume();
            if (!$limit->isAccepted()) {
                $now = ($this->clock ?? new NativeClock())->now()->getTimestamp();

                return $this->logged(GraphMailboxCheck::rateLimited($mailbox->profile, max(1, $limit->getRetryAfter()->getTimestamp() - $now)));
            }
        }

        try {
            $credential = new FixedTokenGraphCredential($this->tokens->refresh($mailbox), $mailbox->profile);
        } catch (GraphException $failure) {
            return $this->logged(GraphMailboxCheck::completed($mailbox->profile, $this->step(GraphMailboxCheckStep::TOKEN, $this->tokenOutcome($failure), $failure)));
        }
        $token = new GraphMailboxCheckStep(GraphMailboxCheckStep::TOKEN, GraphMailboxCheck::OUTCOME_OK);

        try {
            $this->client->call($credential, 'GET', GraphApiClient::userPath($mailbox) . '/mailFolders/inbox?$select=id', [], [200], self::OPERATION, self::MAX_RESPONSE_BYTES, false);
        } catch (GraphException $failure) {
            return $this->logged(GraphMailboxCheck::completed($mailbox->profile, $token, $this->step(GraphMailboxCheckStep::MAILBOX, $this->mailboxOutcome($failure), $failure)));
        }

        return $this->logged(GraphMailboxCheck::completed($mailbox->profile, $token, new GraphMailboxCheckStep(GraphMailboxCheckStep::MAILBOX, GraphMailboxCheck::OUTCOME_OK)));
    }

    /**
     * Outcome of a failed token request.
     */
    private function tokenOutcome(GraphException $failure): string
    {
        return match (true) {
            $failure->reason === GraphException::REASON_THROTTLED                                                               => GraphMailboxCheck::OUTCOME_THROTTLED,
            $failure->reason === GraphException::REASON_TRANSPORT                                                               => GraphMailboxCheck::OUTCOME_TRANSPORT,
            $failure->reason === GraphException::REASON_AUTHENTICATION && ($failure->status === null || $failure->status < 500) => GraphMailboxCheck::OUTCOME_AUTHENTICATION,
            default                                                                                                             => GraphMailboxCheck::OUTCOME_UNEXPECTED,
        };
    }

    /**
     * Outcome of a failed mailbox call.
     */
    private function mailboxOutcome(GraphException $failure): string
    {
        return match (true) {
            $failure->reason === GraphException::REASON_THROTTLED                                           => GraphMailboxCheck::OUTCOME_THROTTLED,
            $failure->reason === GraphException::REASON_TRANSPORT                                           => GraphMailboxCheck::OUTCOME_TRANSPORT,
            $failure->reason === GraphException::REASON_API && in_array($failure->status, [401, 403], true) => GraphMailboxCheck::OUTCOME_DENIED,
            $failure->reason === GraphException::REASON_API && $failure->status === 404                     => GraphMailboxCheck::OUTCOME_NOT_FOUND,
            default                                                                                         => GraphMailboxCheck::OUTCOME_UNEXPECTED,
        };
    }

    /**
     * A failed step from the exception's status and short codes (never its message).
     */
    private function step(string $name, string $outcome, GraphException $failure): GraphMailboxCheckStep
    {
        return new GraphMailboxCheckStep($name, $outcome, $failure->status, $failure->graphCode, $failure->entraCode, $failure->requestId, $failure->retryAfter);
    }

    /**
     * Logs the result (profile, outcome, failed step, status and short codes only) and returns it.
     */
    private function logged(GraphMailboxCheck $check): GraphMailboxCheck
    {
        $failed = $check->failedStep();
        $this->logger?->info('Microsoft Graph mailbox check finished.', [
            'bundle'     => 'NowoMailKitBundle',
            'profile'    => $check->profile,
            'outcome'    => $check->outcome,
            'step'       => $failed?->name,
            'status'     => $failed?->status,
            'code'       => $failed?->errorCode,
            'entra_code' => $failed?->entraCode,
        ]);

        return $check;
    }
}
