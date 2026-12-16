<?php

declare(strict_types=1);
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeChild;

/*
 * Child process of the IMAP MIME parse (MailKitBundle 2.12.0, `imap.parse_isolation`): started by
 * Nowo\MailKitBundle\Mailbox\Imap\Mime\IsolatedMimeRunner with hard CPU-time and memory limits.
 *
 * Arguments: the Composer autoloader, the message file, the result file. Exit codes: 0 answered, 1 could not read or
 * write its files, 2 wrong use, 3 out of memory (any other: a crash).
 */

if (\PHP_SAPI !== 'cli' || !isset($argv[3])) {
    // @igor-ignore - A CLI child process, never a worker: its exit code is its answer.
    exit(2);
}
require $argv[1];

// Room for the shutdown function after an out-of-memory end.
$reserve = str_repeat(' ', 262_144);
// @igor-ignore - A CLI child process, never a worker: one shutdown function, for its one run.
register_shutdown_function(static function () use (&$reserve): void {
    $reserve = null;
    $code    = ImapMimeChild::exitCode(error_get_last());
    if ($code !== null) {
        // @igor-ignore - A CLI child process, never a worker: its exit code is its answer.
        exit($code);
    }
});

// @igor-ignore - A CLI child process, never a worker: its exit code is its answer.
exit(ImapMimeChild::main($argv[2], $argv[3]));
