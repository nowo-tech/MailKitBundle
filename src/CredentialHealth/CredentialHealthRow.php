<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\CredentialHealth;

/**
 * 2.16.0 (credential health): one stored credential outcome, what the last token requests with an app's client secret
 * said. Dates are Unix timestamps (seconds); the category, status class and code are the raw stored strings, validated
 * again by the reporter. No secret, no person, no provider message.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final readonly class CredentialHealthRow
{
    /**
     * @param string $key credential key ({@see CredentialHealthKeys})
     * @param string|null $marker marker of the credential the outcome is about ({@see CredentialHealthKeys::marker()})
     * @param int|null $lastSuccessAt last token request that proved the credential works
     * @param int|null $lastFailureAt last token request that failed because of the credential (or transport)
     * @param string|null $failureCategory FailureCategory value of the last failure
     * @param string|null $failureStatusClass `4xx`, `5xx`, `none` of the last failure (null: not HTTP)
     * @param string|null $failureCode allow-listed machine code of the last failure
     * @param int $transportFailures consecutive recorded transport failures
     * @param int|null $revokedAt when the provider said the application was withdrawn (`AADSTS7000112`)
     */
    public function __construct(
        public string $key,
        public ?string $marker = null,
        public ?int $lastSuccessAt = null,
        public ?int $lastFailureAt = null,
        public ?string $failureCategory = null,
        public ?string $failureStatusClass = null,
        public ?string $failureCode = null,
        public int $transportFailures = 0,
        public ?int $revokedAt = null,
    ) {
    }

    /**
     * Whether the last known outcome is a failure (a failure at the same second as the success wins).
     */
    public function failedLast(): bool
    {
        return $this->lastFailureAt !== null && ($this->lastSuccessAt === null || $this->lastFailureAt >= $this->lastSuccessAt);
    }
}
