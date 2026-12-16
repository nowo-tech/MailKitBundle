<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support\Imap;

use Nowo\MailKitBundle\Mailbox\Imap\Client\GuardedImapProtocol;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Connection\Protocols\Response;

/**
 * The guarded protocol reading a scripted server answer from any stream (a temporary file for large answers) and
 * sending nothing: requests are tagged TAG1, TAG2….
 */
final class ScriptedImapProtocol extends GuardedImapProtocol
{
    private int $tags = 0;

    /**
     * @param resource $answer
     */
    public function __construct($answer)
    {
        parent::__construct(Config::make(), true, 'ssl');
        $this->stream = $answer;
    }

    public function __destruct()
    {
    }

    /**
     * {@inheritDoc}
     *
     * @param array<int, mixed> $tokens
     */
    public function sendRequest(string $command, array $tokens = [], ?string &$tag = null): Response // @phpstan-ignore parameterByRef.unusedType
    {
        // @igor-ignore - Test double: one per test.
        $tag ??= 'TAG' . ++$this->tags;

        return new Response(0);
    }
}
