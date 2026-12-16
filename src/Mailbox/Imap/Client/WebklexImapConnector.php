<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Client;

use Closure;
use Nowo\MailKitBundle\Mailbox\Imap\ImapAuthMode;
use Nowo\MailKitBundle\Mailbox\Imap\ImapEncryption;
use SensitiveParameter;
use Throwable;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;

use function hrtime;
use function in_array;
use function is_resource;
use function preg_match;
use function str_contains;
use function stream_set_timeout;
use function strtoupper;

/**
 * The default {@see ImapConnectorInterface} (2.12.0) on `webklex/php-imap`'s protocol layer (pure PHP; `ext-imap` is not
 * used), through {@see GuardedImapProtocol}. Only the low-level protocol is used: no client, folder or query object, no
 * cache.
 *
 * - The connection goes to the address the host guard checked, never to a fresh DNS answer; the certificate is verified
 *   against the account's host name (`peer_name`, also sent as SNI). Verification cannot be turned off.
 * - TLS 1.2 or 1.3, implicit or after STARTTLS (before any credential).
 * - Connect deadline (TCP and handshake), a read deadline on every later read and a deadline for the whole operation;
 *   literals over the endpoint's read limit are refused unread and the operation has a byte budget.
 * - XOAUTH2: the token is a sensitive parameter (never in a stack trace).
 * - Only a `NO` / `BAD` answer to LOGIN / AUTHENTICATE, without a response code or with a credential one
 *   ({@see self::REFUSAL_CODES}), is a refusal ({@see ImapFailure::AUTH}: the mailbox pauses); any other response code
 *   (`[UNAVAILABLE]`, `[INUSE]`, `[LIMIT]`, `[SERVERBUG]`…), a timeout, a reset or `BYE` is {@see ImapFailure::CONNECT}
 *   (retried).
 * - Failures become {@see ImapFailure} with a fixed message: the library's exceptions can quote the command (credentials
 *   included), so they are never rethrown, logged or chained.
 *
 * Stateless: every call builds its own protocol object; the connection belongs to the caller.
 */
final readonly class WebklexImapConnector implements ImapConnectorInterface
{
    /** Response codes (RFC 5530, RFC 2060 `ALERT`, Gmail `WEBALERT`: the user must act) that are a verdict on the credentials or the account. */
    public const REFUSAL_CODES = ['AUTHENTICATIONFAILED', 'AUTHORIZATIONFAILED', 'EXPIRED', 'PRIVACYREQUIRED', 'CONTACTADMIN', 'NOPERM', 'ALERT', 'WEBALERT'];

    /**
     * @param (Closure(ImapEncryption): GuardedImapProtocol)|null $protocols builds the protocol object (tests); null = a
     *                                                                       new {@see GuardedImapProtocol} with
     *                                                                       certificate validation on
     */
    public function __construct(private ?Closure $protocols = null)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function connect(ImapEndpoint $endpoint, string $username, #[SensitiveParameter] string $secret, ImapAuthMode $mode): ImapConnectionInterface
    {
        $protocol = $this->protocols instanceof Closure ? ($this->protocols)($endpoint->encryption) : new GuardedImapProtocol(Config::make(), true, $endpoint->encryption->value);
        // @igor-ignore - The protocol object is built for this connection only (one per call) and never shared.
        $protocol->setDeadline((int) hrtime(true) + $endpoint->operationTimeout * 1_000_000_000);
        // @igor-ignore - The protocol object is built for this connection only (one per call) and never shared.
        $protocol->setReadLimits($endpoint->readTimeout, $endpoint->maxReadBytes, $endpoint->byteBudget());
        // @igor-ignore - The protocol object is built for this connection only (one per call) and never shared.
        $protocol->setConnectionTimeout($endpoint->connectTimeout);
        // @igor-ignore - The protocol object is built for this connection only (one per call) and never shared.
        $protocol->setSslOptions([
            'peer_name'         => $endpoint->host,
            'SNI_enabled'       => true,
            'verify_peer'       => true,
            'verify_peer_name'  => true,
            'allow_self_signed' => false,
            'crypto_method'     => GuardedImapProtocol::CRYPTO_METHOD,
        ]);
        $connection = new WebklexImapConnection($protocol);

        try {
            $protocol->connect(str_contains($endpoint->address, ':') ? '[' . $endpoint->address . ']' : $endpoint->address, $endpoint->port);
        } catch (Throwable) {
            $connection->close();

            throw new ImapFailure(ImapFailure::CONNECT, 'connect');
        }
        $stream = $protocol->getStream();
        if (is_resource($stream)) {
            stream_set_timeout($stream, $endpoint->readTimeout);
        }

        try {
            $mode === ImapAuthMode::Password ? $protocol->login($username, $secret) : $protocol->authenticate($username, $secret);

            return $connection;
        } catch (ImapServerErrorException $refusal) {
            $kind = $this->refused($refusal->getMessage()) ? ImapFailure::AUTH : ImapFailure::CONNECT;
        } catch (Throwable) {
            // Timeout, reset, deadline, an answer that is not a status: not a verdict on the credentials.
            $kind = ImapFailure::CONNECT;
        }
        $connection->close();

        throw new ImapFailure($kind, 'login');
    }

    /**
     * True for a `NO` / `BAD` status without a response code or with one of {@see REFUSAL_CODES}.
     */
    private function refused(string $status): bool
    {
        if (preg_match('/^\s*(?:NO|BAD)\b\s*(?:\[([A-Za-z-]+)[^\]]*\])?/i', $status, $match) !== 1) {
            return false;
        }

        return !isset($match[1]) || in_array(strtoupper($match[1]), self::REFUSAL_CODES, true);
    }
}
