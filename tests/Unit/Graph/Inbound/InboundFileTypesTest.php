<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph\Inbound;

use Nowo\MailKitBundle\Graph\Inbound\InboundFileTypes;
use PHPUnit\Framework\TestCase;

/**
 * The extension of a file name, as a desktop saves it (trailing dots, spaces and invisible characters dropped).
 */
final class InboundFileTypesTest extends TestCase
{
    public function testExtension(): void
    {
        self::assertSame('pdf', InboundFileTypes::extension('Report.PDF'));
        self::assertSame('gz', InboundFileTypes::extension('a.tar.gz'));
        self::assertSame('', InboundFileTypes::extension('README'));
        self::assertSame('exe', InboundFileTypes::extension('x.exe.'));
        self::assertSame('exe', InboundFileTypes::extension('x.exe .'));
        self::assertSame('exe', InboundFileTypes::extension("x.exe\t. "));
        self::assertSame('exe', InboundFileTypes::extension("x.exe\u{200B}."));
        self::assertSame('exe', InboundFileTypes::extension("x.exe\u{00A0}"));
        self::assertSame('exe', InboundFileTypes::extension("x\xFF.exe. "), 'invalid UTF-8 still trimmed');
        self::assertSame('', InboundFileTypes::extension('...'));
        self::assertTrue(InboundFileTypes::dangerous(InboundFileTypes::extension('evil.exe. ')));
    }
}
