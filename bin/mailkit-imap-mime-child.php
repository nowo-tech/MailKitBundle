<?php

declare(strict_types=1);
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeChild;

/*
 * Child process of the IMAP MIME parse (MailKitBundle 2.12.0, `imap.parse_isolation`): started by
 * Nowo\MailKitBundle\Mailbox\Imap\Mime\IsolatedMimeRunner with hard CPU-time and memory limits.
 *
 * Arguments: the Composer autoloader, the message file, the result file.
 */

if (\PHP_SAPI !== 'cli' || !isset($argv[3])) {
    // @igor-ignore - A CLI child process, never a worker: its exit code is its answer.
    exit(2);
}
require $argv[1];

// @igor-ignore - A CLI child process, never a worker: its exit code is its answer.
exit(ImapMimeChild::main($argv[2], $argv[3]));
