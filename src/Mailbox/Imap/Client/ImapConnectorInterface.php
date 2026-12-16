<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Client;

use Nowo\MailKitBundle\Mailbox\Imap\ImapAuthMode;
use Nowo\MailKitBundle\Mailbox\Imap\Testing\InMemoryImapServer;
use SensitiveParameter;

/**
 * Opens authenticated IMAP connections (2.12.0). The default implementation drives `webklex/php-imap`; the in-memory
 * {@see InMemoryImapServer} serves tests without a network.
 */
interface ImapConnectorInterface
{
    /**
     * Connects to the endpoint's checked address with TLS (certificate verified against the endpoint's host name) and
     * logs in. The caller closes the connection.
     *
     * @param string $secret the password, or the access token with {@see ImapAuthMode::XOAuth2}
     *
     * @throws ImapFailure {@see ImapFailure::CONNECT} or {@see ImapFailure::AUTH} (the connection is closed)
     */
    public function connect(ImapEndpoint $endpoint, string $username, #[SensitiveParameter] string $secret, ImapAuthMode $mode): ImapConnectionInterface;
}
