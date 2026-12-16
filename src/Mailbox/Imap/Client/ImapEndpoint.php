<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Client;

use Nowo\MailKitBundle\Mailbox\Imap\ImapEncryption;

/**
 * Where one IMAP connection goes (2.12.0): the host name the certificate must match, the address the host guard
 * resolved and checked (the connection is made to that address, so a second DNS answer cannot redirect it), the port,
 * the TLS mode and the deadlines.
 *
 * @internal
 */
final readonly class ImapEndpoint
{
    /**
     * @param string $host host name (or IP literal) checked against the server certificate and sent as SNI
     * @param string $address IP address the guard resolved and accepted
     * @param int $connectTimeout seconds to open the connection (TCP and TLS)
     * @param int $readTimeout seconds of silence tolerated on every later read
     * @param int $operationTimeout seconds the whole operation (connect, login, commands, reads) may take
     */
    public function __construct(
        public string $host,
        public string $address,
        public int $port,
        public ImapEncryption $encryption,
        public int $connectTimeout = 10,
        public int $readTimeout = 30,
        public int $operationTimeout = 120,
    ) {
    }
}
