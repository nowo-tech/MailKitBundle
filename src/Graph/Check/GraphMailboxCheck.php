<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Check;

/**
 * Result of {@see GraphMailboxCheckerInterface::check()} (2.10.0): the profile, the overall outcome and the steps that
 * ran. The outcome is {@see self::OUTCOME_OK} when both steps succeeded, the outcome of the first failed step otherwise,
 * or {@see self::OUTCOME_RATE_LIMITED} when no call was made (both steps null).
 *
 * Holds no secret, token, response body or mailbox address: safe to log, flash or render.
 */
final readonly class GraphMailboxCheck
{
    /** The step (or the whole check) succeeded. */
    public const OUTCOME_OK = 'ok';

    /** Too many checks of this mailbox or app registration in the window; nothing was called (see `retryAfter`). */
    public const OUTCOME_RATE_LIMITED = 'rate_limited';

    /** Token step: Entra refused the client credentials (wrong tenant, client id or secret; expired secret…). */
    public const OUTCOME_AUTHENTICATION = 'authentication';

    /** Network failure, timeout or a refused host pin. */
    public const OUTCOME_TRANSPORT = 'transport';

    /** 429 / 503: retry later (see the step's `retryAfter`). */
    public const OUTCOME_THROTTLED = 'throttled';

    /** Mailbox step: 401 / 403 — application permission missing or the access policy excludes the mailbox. */
    public const OUTCOME_DENIED = 'denied';

    /** Mailbox step: 404 — no such mailbox in the tenant. */
    public const OUTCOME_NOT_FOUND = 'not_found';

    /** Any other answer (5xx, an oversized or refused answer…); see the step's status and code. */
    public const OUTCOME_UNEXPECTED = 'unexpected';

    /**
     * @param string $profile the mailbox profile name
     * @param string $outcome one of the OUTCOME_* constants
     * @param GraphMailboxCheckStep|null $token the token step (null: not run)
     * @param GraphMailboxCheckStep|null $mailbox the mailbox step (null: not run)
     * @param int|null $retryAfter seconds until a rate-limited check may run again (rate limited only)
     */
    private function __construct(
        public string $profile,
        public string $outcome,
        public ?GraphMailboxCheckStep $token,
        public ?GraphMailboxCheckStep $mailbox,
        public ?int $retryAfter = null,
    ) {
    }

    /**
     * A check whose token step ran (the mailbox step runs only after a successful token step).
     */
    public static function completed(string $profile, GraphMailboxCheckStep $token, ?GraphMailboxCheckStep $mailbox = null): self
    {
        $outcome = !$token->isOk() ? $token->outcome : ($mailbox->outcome ?? self::OUTCOME_UNEXPECTED);

        return new self($profile, $outcome, $token, $token->isOk() ? $mailbox : null);
    }

    /**
     * A check refused by the rate limit before any call.
     */
    public static function rateLimited(string $profile, ?int $retryAfter = null): self
    {
        return new self($profile, self::OUTCOME_RATE_LIMITED, null, null, $retryAfter);
    }

    /**
     * True when Entra issued a token and the mailbox could be opened with it.
     */
    public function isOk(): bool
    {
        return $this->outcome === self::OUTCOME_OK;
    }

    /**
     * The first step that failed, or null (success, or rate limited).
     */
    public function failedStep(): ?GraphMailboxCheckStep
    {
        foreach ([$this->token, $this->mailbox] as $step) {
            if ($step instanceof GraphMailboxCheckStep && !$step->isOk()) {
                return $step;
            }
        }

        return null;
    }
}
