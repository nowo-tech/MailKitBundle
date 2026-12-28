<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph;

use Nowo\MailKitBundle\CredentialHealth\GraphCredentialHealthRecorder;
use Nowo\MailKitBundle\CredentialHealth\TokenEndpointOutcomes;
use Nowo\MailKitBundle\CredentialHealth\TokenOutcome;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

use function hash;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function min;
use function rawurlencode;
use function strcasecmp;
use function strlen;

/**
 * App-only access tokens for Microsoft Graph (1.8): OAuth 2.0 client credentials against the Entra token endpoint of
 * the mailbox's tenant (`https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token`, scope
 * `https://graph.microsoft.com/.default`).
 *
 * Tokens are cached in a PSR-6 pool (`nowo_mail_kit.graph.token_cache`, default `cache.app`) under a key derived from
 * the tenant, the client id and the SHA-256 of the secret, until five minutes before they expire; the expiry is also
 * stored and checked on read. The service holds no token, tenant or secret in a property (FrankenPHP worker mode,
 * kernel reset false): two mailboxes alternating on one worker each get their own token.
 *
 * Neither the secret nor the token ever reaches a log or an exception message; the token request goes through the
 * configured HTTP client (the decorated `http_client` by default, so HttpLog counts it under the outbound provider the host
 * declares for these hosts, e.g. `microsoft_graph`; HttpLog never records bodies, query strings or headers).
 */
final class GraphTokenProvider
{
    /** Entra ID (global cloud) authority. */
    public const AUTHORITY = 'https://login.microsoftonline.com';

    /** Scope of an app-only Graph token (the app's application permissions). */
    public const SCOPE = 'https://graph.microsoft.com/.default';

    /** Seconds before the real expiry when a cached token stops being used. */
    public const EXPIRY_MARGIN = 300;

    /** Longest accepted access token (JWTs of app tokens are a few KiB). */
    private const MAX_TOKEN_LENGTH = 16_384;

    /**
     * @param HttpClientInterface $client HTTP client (the decorated `http_client` by default)
     * @param CacheItemPoolInterface $cache token cache
     * @param float $timeout deadline of the token request, in seconds
     * @param GraphCredentialHealthRecorder|null $health outcome recorder of the credential health report (2.16.0)
     */
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly CacheItemPoolInterface $cache,
        private readonly float $timeout = 30.0,
        private readonly ?ClockInterface $clock = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?GraphCredentialHealthRecorder $health = null,
    ) {
    }

    /**
     * A valid access token for the mailbox's app registration (cached or freshly requested).
     *
     * @throws GraphException
     */
    public function token(GraphMailbox $mailbox): string
    {
        $now  = $this->now();
        $item = $this->cache->getItem($this->key($mailbox));
        if ($item->isHit()) {
            $cached = $item->get();
            if (is_array($cached) && is_string($cached['token'] ?? null) && is_int($cached['expires'] ?? null) && $cached['expires'] > $now) {
                return $cached['token'];
            }
        }

        return $this->store($item, $now, ...$this->request($mailbox));
    }

    /**
     * A freshly requested token (2.10.0, for the mailbox check): the cache is overwritten **only on success**. When
     * Entra refuses or cannot be reached, the cached token (if any) stays in place for the senders.
     *
     * @internal
     *
     * @throws GraphException
     */
    public function refresh(GraphMailbox $mailbox): string
    {
        $now  = $this->now();
        $item = $this->cache->getItem($this->key($mailbox));

        return $this->store($item, $now, ...$this->request($mailbox));
    }

    /**
     * Caches a token until five minutes before it expires and returns it.
     */
    private function store(CacheItemInterface $item, int $now, #[SensitiveParameter] string $token, int $lifetime): string
    {
        $ttl = max(30, $lifetime - self::EXPIRY_MARGIN);
        $item->set(['token' => $token, 'expires' => $now + $ttl]);
        $item->expiresAfter($ttl);
        $this->cache->save($item);

        return $token;
    }

    /**
     * Drops the cached token (Graph answered 401: the token was revoked or the app's permissions changed).
     */
    public function forget(GraphMailbox $mailbox): void
    {
        $this->cache->deleteItem($this->key($mailbox));
    }

    /**
     * Cache key of a mailbox's token: tenant, client id and secret fingerprint, hashed (no identifier in clear).
     */
    public function key(GraphMailbox $mailbox): string
    {
        return 'nowo_mail_kit.graph_token.' . hash('sha256', $mailbox->tenantId . "\n" . $mailbox->clientId . "\n" . $mailbox->secret->fingerprint());
    }

    /**
     * @return array{0: string, 1: int} token and lifetime in seconds
     */
    private function request(GraphMailbox $mailbox): array
    {
        $startedAt = $this->health?->startedAt();
        try {
            $response = $this->client->request('POST', self::AUTHORITY . '/' . rawurlencode($mailbox->tenantId) . '/oauth2/v2.0/token', [
                'headers' => ['Accept' => 'application/json'],
                'body'    => [
                    'client_id'     => $mailbox->clientId,
                    'client_secret' => $mailbox->secret->reveal(),
                    'scope'         => self::SCOPE,
                    'grant_type'    => 'client_credentials',
                ],
                'timeout'       => $this->timeout,
                'max_duration'  => $this->timeout * 2,
                'max_redirects' => 0,
            ]);
            $status  = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            $data    = $response->toArray(false);
        } catch (HttpClientException) {
            $this->logger?->warning('Microsoft Graph token request failed.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'error' => 'transport']);
            $this->health?->record($mailbox, TokenEndpointOutcomes::transport());

            throw GraphException::transport('token request');
        } catch (Throwable $exception) {
            // Any other failure of the HTTP client records the request options, and so the client secret, in its trace
            // arguments: replaced without `previous` (audit ZAT-L5).
            $this->logger?->warning('Microsoft Graph token request failed.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'error' => 'transport', 'exception' => $exception::class]);
            $this->health?->record($mailbox, TokenEndpointOutcomes::transport());

            throw GraphException::transport('token request');
        }

        if ($status !== 200) {
            $code  = is_string($data['error'] ?? null) ? $data['error'] : null;
            $entra = $this->entraCode($data['error_codes'] ?? null);
            $this->logger?->warning('Microsoft Graph token request refused.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'status' => $status, 'code' => GraphException::safeToken($code), 'entra_code' => $entra]);
            $this->health?->record($mailbox, TokenEndpointOutcomes::failure($status, $data));

            $retryAfter = $headers['retry-after'][0] ?? null;

            throw GraphException::status('token request', $status, $code, null, is_numeric($retryAfter) ? (int) $retryAfter : null, $entra);
        }

        $token     = $data['access_token'] ?? null;
        $type      = $data['token_type'] ?? 'Bearer';
        $expiresIn = $data['expires_in'] ?? null;
        if (!is_string($token) || $token === '' || strlen($token) > self::MAX_TOKEN_LENGTH || !is_string($type) || strcasecmp($type, 'Bearer') !== 0 || !is_numeric($expiresIn)) {
            throw new GraphException('Microsoft Graph token request returned no usable bearer token.', GraphException::REASON_AUTHENTICATION, $status);
        }
        $this->health?->record($mailbox, TokenOutcome::success(), $startedAt);

        return [$token, min(86_400, max(60, (int) $expiresIn))];
    }

    /**
     * `AADSTS<n>` from the first entry of Entra's `error_codes` (2.10.0); null when absent or not a positive integer
     * of at most nine digits. The free-text `error_description` is never read.
     */
    private function entraCode(mixed $codes): ?string
    {
        $first = is_array($codes) ? ($codes[0] ?? null) : null;

        return is_int($first) && $first > 0 && $first < 1_000_000_000 ? 'AADSTS' . $first : null;
    }

    private function now(): int
    {
        return ($this->clock ?? new NativeClock())->now()->getTimestamp();
    }
}
