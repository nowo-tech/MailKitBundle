<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support;

use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;

/**
 * The library's IMAP protocol without its destructor (which logs out again), so a test double only records the calls
 * the code under test makes.
 */
class QuietImapProtocol extends ImapProtocol
{
    public function __destruct()
    {
    }
}
