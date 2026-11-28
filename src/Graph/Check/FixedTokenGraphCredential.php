<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Check;

use Nowo\MailKitBundle\Graph\GraphCredentialInterface;
use SensitiveParameter;

/**
 * Credential of the mailbox step of one check (2.10.0): the token the token step just obtained, so the mailbox call
 * never requests (or drops) a token of its own — a concurrent check or send cannot change which token is tested.
 * Built per check and dropped with it; a 401 changes nothing in the cache (the senders' own credential handles that).
 *
 * @internal
 */
final readonly class FixedTokenGraphCredential implements GraphCredentialInterface
{
    /**
     * @param string $token bearer token of this check (never logged)
     * @param string $profile profile name for the log context
     */
    public function __construct(
        #[SensitiveParameter]
        private string $token,
        private string $profile,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function token(): string
    {
        return $this->token;
    }

    /**
     * {@inheritDoc}
     */
    public function rejected(): void
    {
    }

    /**
     * {@inheritDoc}
     */
    public function logContext(): array
    {
        return ['profile' => $this->profile];
    }

    /**
     * {@inheritDoc}
     */
    public function called(string $operation, int $status, int $durationMs, int $bytes, ?int $retryAfter, int $attempt): void
    {
    }

    /**
     * Debug output without the token.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['token' => '[redacted]', 'profile' => $this->profile];
    }
}
