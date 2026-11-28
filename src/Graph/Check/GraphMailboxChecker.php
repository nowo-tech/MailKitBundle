<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Check;

use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

use function hash;
use function in_array;

/**
 * Default {@see GraphMailboxCheckerInterface} (2.10.0). The token step drops the cached token of these credentials and
 * asks Entra for a fresh one (so the answer reflects the credentials as they are now); the mailbox step reads the inbox
 * folder id through the bundle's Graph client — the same client, HTTP client, `graph.timeout`, `max_redirects: 0`,
 * Graph-host-only bearer token and size-bounded answer as the sender — without the retry after a 401 (a fresh token
 * that is refused means the access is denied). Nothing is sent and no message is read.
 *
 * At most `graph.mailbox_check.rate_limit` checks per `rate_interval` for one set of credentials (key: SHA-256 of
 * tenant, client id and mailbox). Stateless (FrankenPHP worker mode, kernel reset false): nothing is kept between
 * calls; the token is never assigned, returned or logged.
 */
final readonly class GraphMailboxChecker implements GraphMailboxCheckerInterface
{
    /** Operation label of the mailbox call in logs and errors. */
    public const OPERATION = 'mailbox check';

    /** Largest answer of the mailbox call (the folder id fits in a few hundred bytes). */
    public const MAX_RESPONSE_BYTES = 65_536;

    /**
     * @param RateLimiterFactoryInterface|null $limiter limiter `nowo_mail_kit.graph.mailbox_check` (null: no limit)
     */
    public function __construct(
        private GraphTokenProvider $tokens,
        private GraphApiClient $client,
        private ?RateLimiterFactoryInterface $limiter = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function check(GraphMailbox $mailbox): GraphMailboxCheck
    {
        if ($this->limiter instanceof RateLimiterFactoryInterface
            && !$this->limiter->create(hash('sha256', $mailbox->tenantId . "\n" . $mailbox->clientId . "\n" . $mailbox->address))->consume()->isAccepted()
        ) {
            return $this->logged(GraphMailboxCheck::rateLimited($mailbox->profile));
        }

        $this->tokens->forget($mailbox);

        try {
            $this->tokens->token($mailbox);
        } catch (GraphException $failure) {
            return $this->logged(GraphMailboxCheck::completed($mailbox->profile, $this->step(GraphMailboxCheckStep::TOKEN, $this->tokenOutcome($failure), $failure)));
        }
        $token = new GraphMailboxCheckStep(GraphMailboxCheckStep::TOKEN, GraphMailboxCheck::OUTCOME_OK);

        try {
            $this->client->call($mailbox, 'GET', GraphApiClient::userPath($mailbox) . '/mailFolders/inbox?$select=id', [], [200], self::OPERATION, self::MAX_RESPONSE_BYTES, false);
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
