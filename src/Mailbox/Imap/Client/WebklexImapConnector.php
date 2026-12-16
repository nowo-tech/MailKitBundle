<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Client;

use Closure;
use Nowo\MailKitBundle\Mailbox\Imap\ImapAuthMode;
use Nowo\MailKitBundle\Mailbox\Imap\ImapEncryption;
use SensitiveParameter;
use Throwable;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;

use function is_resource;
use function str_contains;
use function stream_set_timeout;

use const STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
use const STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

/**
 * The default {@see ImapConnectorInterface} (2.12.0) on `webklex/php-imap`'s protocol layer (pure PHP; `ext-imap` is not
 * used). Only the low-level protocol is used: no client, folder or query object, no cache.
 *
 * - The connection goes to the address the host guard checked, never to a fresh DNS answer; the certificate is verified
 *   against the account's host name (`peer_name`, also sent as SNI). Verification cannot be turned off.
 * - TLS 1.2 or 1.3 (implicit TLS), STARTTLS before any credential otherwise.
 * - Connect deadline (TCP and handshake) and a separate read deadline on every later read.
 * - Failures become {@see ImapFailure} with a fixed message: the library's exceptions can quote the command (credentials
 *   included), so they are never rethrown, logged or chained.
 *
 * Stateless: every call builds its own protocol object; the connection belongs to the caller.
 */
final readonly class WebklexImapConnector implements ImapConnectorInterface
{
    /**
     * @param (Closure(ImapEncryption): ImapProtocol)|null $protocols builds the protocol object (tests); null = a new
     *                                                                {@see ImapProtocol} with certificate validation on
     */
    public function __construct(private ?Closure $protocols = null)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function connect(ImapEndpoint $endpoint, string $username, #[SensitiveParameter] string $secret, ImapAuthMode $mode): ImapConnectionInterface
    {
        $protocol = $this->protocols instanceof Closure ? ($this->protocols)($endpoint->encryption) : new ImapProtocol(Config::make(), true, $endpoint->encryption->value);
        // @igor-ignore - The protocol object is built for this connection only (one per call) and never shared.
        $protocol->setConnectionTimeout($endpoint->connectTimeout);
        // @igor-ignore - The protocol object is built for this connection only (one per call) and never shared.
        $protocol->setSslOptions([
            'peer_name'         => $endpoint->host,
            'SNI_enabled'       => true,
            'verify_peer'       => true,
            'verify_peer_name'  => true,
            'allow_self_signed' => false,
            'crypto_method'     => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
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
            $response = $mode === ImapAuthMode::Password ? $protocol->login($username, $secret) : $protocol->authenticate($username, $secret);
            $refused  = $response->getErrors() !== [];
        } catch (Throwable) {
            $refused = true;
        }
        if ($refused) {
            $connection->close();

            throw new ImapFailure(ImapFailure::AUTH, 'login');
        }

        return $connection;
    }
}
