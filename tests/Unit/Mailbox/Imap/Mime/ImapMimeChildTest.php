<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap\Mime;

use Nowo\MailKitBundle\Mailbox\Imap\ImapMessageParser;
use Nowo\MailKitBundle\Mailbox\Imap\ImapParsedAttachment;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeAborted;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeChild;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeResult;
use Nowo\MailKitBundle\Tests\Support\ImapMessages;
use PHPUnit\Framework\TestCase;

use function file_get_contents;
use function file_put_contents;
use function serialize;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * 2.12.0: the child's side, run in process, and the exchanged format (plain arrays; no object is ever unserialised).
 */
final class ImapMimeChildTest extends TestCase
{
    public function testMainParsesOneFileIntoAnother(): void
    {
        $input  = (string) tempnam(sys_get_temp_dir(), 'mk-in');
        $output = (string) tempnam(sys_get_temp_dir(), 'mk-out');
        file_put_contents($input, ImapMessages::rich());
        self::assertSame(0, ImapMimeChild::main($input, $output));
        self::assertEquals(ImapMessageParser::library(ImapMessages::rich()), ImapMimeChild::decode((string) file_get_contents($output)));
        self::assertSame(1, ImapMimeChild::main('/nonexistent/message', $output));
        self::assertSame(1, ImapMimeChild::main($input, '/nonexistent/dir/result'));
        unlink($input);
        unlink($output);
    }

    public function testTheFormat(): void
    {
        $result = new ImapMimeResult('text', null, [new ImapParsedAttachment('a.pdf', 'application/pdf', false, null, "%PDF\0"), new ImapParsedAttachment(null, 'image/png', true, 'cid', 'png')]);
        self::assertEquals($result, ImapMimeChild::decode(ImapMimeChild::encode($result)));
        self::assertNull(ImapMimeChild::decode(ImapMimeChild::encode(null)));

        $invalid = [
            'object'        => 'O:8:"stdClass":0:{}',
            'not data'      => 'junk',
            'short'         => serialize(['a', 'b']),
            'not a list'    => serialize(['x' => 'a', 'y' => null, 'z' => []]),
            'bad text'      => serialize([1, null, []]),
            'bad html'      => serialize([null, 2, []]),
            'bad parts'     => serialize([null, null, 'x']),
            'bad part'      => serialize([null, null, ['x']]),
            'short part'    => serialize([null, null, [[null, 'a', true, null]]]),
            'part not list' => serialize([null, null, [['a' => null, 'b' => 'a', 'c' => true, 'd' => null, 'e' => 'x']]]),
            'part name'     => serialize([null, null, [[1, 'a', true, null, 'x']]]),
            'part type'     => serialize([null, null, [[null, 1, true, null, 'x']]]),
            'part inline'   => serialize([null, null, [[null, 'a', 1, null, 'x']]]),
            'part cid'      => serialize([null, null, [[null, 'a', true, 1, 'x']]]),
            'part content'  => serialize([null, null, [[null, 'a', true, null, 1]]]),
        ];
        foreach ($invalid as $name => $data) {
            try {
                ImapMimeChild::decode($data);
                self::fail($name);
            } catch (ImapMimeAborted $aborted) {
                self::assertSame('The MIME parse answered no result.', $aborted->getMessage(), $name);
            }
        }
    }
}
