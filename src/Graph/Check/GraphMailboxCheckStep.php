<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Check;

use Nowo\MailKitBundle\Graph\GraphException;

/**
 * One step of a {@see GraphMailboxCheck} (2.10.0): its name ({@see self::TOKEN} or {@see self::MAILBOX}), its outcome
 * (a `GraphMailboxCheck::OUTCOME_*` code) and, on failure, the HTTP status, the Graph `error.code` / OAuth `error`,
 * Entra's `AADSTS<n>` code (token step), the `request-id` and the `Retry-After` seconds. Every code is kept only when it
 * is a short token (letters, digits, `.`, `_`, `-`), so no free text from a response can reach the value.
 */
final readonly class GraphMailboxCheckStep
{
    /** Client-credentials token request to Entra. */
    public const TOKEN = 'token';

    /** `GET /users/{mailbox}/mailFolders/inbox?$select=id` with that token. */
    public const MAILBOX = 'mailbox';

    /** Graph `error.code` (mailbox step) or OAuth `error` (token step), e.g. `ErrorAccessDenied`, `invalid_client`. */
    public ?string $errorCode;

    /** Entra's `AADSTS<n>` code of a refused token request, e.g. `AADSTS7000215`. */
    public ?string $entraCode;

    /** Graph `request-id` header (for Microsoft support). */
    public ?string $requestId;

    /**
     * @param string $name {@see self::TOKEN} or {@see self::MAILBOX}
     * @param string $outcome a `GraphMailboxCheck::OUTCOME_*` code
     * @param int|null $status HTTP status of the failed call (null: none, e.g. a network error)
     * @param int|null $retryAfter seconds from `Retry-After` on 429 / 503
     */
    public function __construct(
        public string $name,
        public string $outcome,
        public ?int $status = null,
        ?string $errorCode = null,
        ?string $entraCode = null,
        ?string $requestId = null,
        public ?int $retryAfter = null,
    ) {
        $this->errorCode = GraphException::safeToken($errorCode);
        $this->entraCode = GraphException::safeToken($entraCode);
        $this->requestId = GraphException::safeToken($requestId);
    }

    /**
     * True when the step succeeded.
     */
    public function isOk(): bool
    {
        return $this->outcome === GraphMailboxCheck::OUTCOME_OK;
    }
}
