<?php

declare(strict_types=1);

// Test child: parses a 25 MB header section under the memory_limit it is started with (argv[1]: the message shape).

use Nowo\MailKitBundle\Mailbox\Imap\ImapMessageParser;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$size  = 25 * 1024 * 1024;
$shape = (string) ($argv[1] ?? '');
$raw   = match ($shape) {
    'no-blank-line'    => "Subject: first\n" . str_repeat("ab\n", intdiv($size, 3)),
    'fields-then-body' => "Subject: first\r\n" . str_repeat("X-a: b\r\n", intdiv($size, 8)) . "\r\nbody\r\n",
    default            => '',
};
if ($raw === '') {
    fwrite(\STDERR, "unknown shape\n");

    return;
}
$parser = new ImapMessageParser();
$full   = $parser->parse($raw);
$only   = $parser->parse($raw, false);
echo json_encode([
    'bounded'     => $full->bounded,
    'headersOnly' => $only->bounded,
    'subject'     => $full->header('subject'),
    'text'        => $full->text,
    'fields'      => count($full->headers['x-a'] ?? []),
], \JSON_THROW_ON_ERROR);
