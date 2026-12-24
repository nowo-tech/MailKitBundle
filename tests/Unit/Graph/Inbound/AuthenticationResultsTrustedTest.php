<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph\Inbound;

use Nowo\MailKitBundle\Graph\Inbound\AuthenticationResults;
use Nowo\MailKitBundle\Graph\Inbound\SenderVerdict;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 2.14.0 MK-RAW-MIME: a sender verdict for any receiver — the topmost `Authentication-Results` only, a trusted
 * authserv-id only, DMARC for the From domain only, else an aligned SPF / DKIM pass.
 */
final class AuthenticationResultsTrustedTest extends TestCase
{
    public function testATrustedTopmostHeaderIsNeeded(): void
    {
        $pass = 'mx.provider.test; dmarc=pass header.from=example.com';

        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted([$pass], ['MX.Provider.Test'], 'Example.com'));
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted([$pass], [], 'example.com'), 'nothing trusted');
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted([$pass], [' ', ''], 'example.com'), 'blank ids trust nothing');
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted([$pass], ['other.test'], 'example.com'), 'untrusted authserv-id');
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['forged.test; dmarc=fail', $pass], ['mx.provider.test'], 'example.com'), 'only the topmost header');
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted([], ['mx.provider.test'], 'example.com'));
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.provider.test; dmarc=pass ' . str_repeat('x', AuthenticationResults::MAX_HEADER)], ['mx.provider.test'], 'example.com'));
    }

    public function testDmarc(): void
    {
        $trusted = ['mx.provider.test'];

        self::assertSame(SenderVerdict::Fail, AuthenticationResults::fromTrusted(['mx.provider.test; dmarc=fail (p=reject) header.from=example.com'], $trusted, 'example.com'));
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.provider.test; dmarc=pass header.from=evil.test'], $trusted, 'example.com'), 'a pass for another From domain');
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.provider.test; dmarc=pass'], $trusted, ''), 'no From domain');
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test; dmarc=pass'], $trusted, 'example.com'));
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.provider.test; dmarc=temperror'], $trusted, 'example.com'));
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test 1; spf=fail smtp.mailfrom=x.test; dmarc=pass header.from="example.com"'], $trusted, 'example.com'), 'authserv-id version, DMARC decides');
    }

    public function testWithoutDmarcAnAlignedSpfOrDkimPassDecides(): void
    {
        $trusted = ['mx.provider.test'];

        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test; spf=pass smtp.mailfrom=bounce@mail.example.com'], $trusted, 'example.com'));
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test (comment; dmarc=fail (nested)); dkim=pass header.d=example.com'], $trusted, 'example.com'), 'comments are ignored');
        self::assertSame(SenderVerdict::Fail, AuthenticationResults::fromTrusted(['mx.provider.test; dkim=pass header.d=evil.test'], $trusted, 'example.com'), 'a pass for a domain not aligned');
        self::assertSame(SenderVerdict::Fail, AuthenticationResults::fromTrusted(['mx.provider.test; spf=fail smtp.mailfrom=example.com'], $trusted, 'example.com'));
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.provider.test; spf=neutral'], $trusted, 'example.com'));
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.provider.test; spf=pass'], $trusted, 'example.com'), 'a pass without a domain');
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['"quoted (not a comment)" ; dkim=pass header.d=example.com'], ['"quoted'], 'example.com'));
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test (escaped \\) dmarc=fail); dkim=pass header.d=example.com'], $trusted, 'example.com'), 'a quoted-pair inside a comment');
    }

    public function testPassingDomainsAndAlignment(): void
    {
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromPassingDomains([], 'example.com'));
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromPassingDomains(['evil.test', 'mail.example.com'], 'example.com'));
        self::assertSame(SenderVerdict::Fail, AuthenticationResults::fromPassingDomains(['evil.test'], 'example.com'));
        self::assertFalse(AuthenticationResults::domainsAligned('example.com', 'com'), 'a bare TLD aligns with nothing');
        self::assertFalse(AuthenticationResults::domainsAligned('example.com', 'badexample.com'));
        self::assertFalse(AuthenticationResults::domainsAligned('', 'example.com'));
        self::assertTrue(AuthenticationResults::domainsAligned('sub.example.com', 'example.com'));
        self::assertTrue(AuthenticationResults::domainsAligned('example.com', 'Mail.Example.com.'));
    }
}
