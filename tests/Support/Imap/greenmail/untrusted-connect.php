<?php

declare(strict_types=1);

/*
 * Child of GreenMailImapTest (2.14.0): connects to GreenMail with PHP's default trust store only (run with
 * `-d openssl.cafile=`), so the throw-away test CA is unknown. Prints `connected` or the failure kind.
 *
 *   php -d openssl.cafile= untrusted-connect.php <host> <address> <user> <password>
 */

use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapEndpoint;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFailure;
use Nowo\MailKitBundle\Mailbox\Imap\Client\WebklexImapConnector;
use Nowo\MailKitBundle\Mailbox\Imap\ImapAuthMode;
use Nowo\MailKitBundle\Mailbox\Imap\ImapEncryption;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

[, $host, $address, $user, $password] = $argv;

try {
    (new WebklexImapConnector())->connect(new ImapEndpoint($host, $address, 3993, ImapEncryption::Ssl, 5, 5, 20), $user, $password, ImapAuthMode::Password)->close();
    echo 'connected';
} catch (ImapFailure $failure) {
    echo $failure->kind;
}
