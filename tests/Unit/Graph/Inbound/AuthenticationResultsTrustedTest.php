<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph\Inbound;

use Nowo\MailKitBundle\Graph\Inbound\AuthenticationResults;
use Nowo\MailKitBundle\Graph\Inbound\OrganizationalDomainInterface;
use Nowo\MailKitBundle\Graph\Inbound\SenderVerdict;
use PHPUnit\Framework\TestCase;

use function array_slice;
use function count;
use function explode;
use function implode;
use function str_repeat;
use function strtolower;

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
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.provider.test; dmarc=pass'], $trusted, 'example.com'), 'a DMARC pass needs its header.from');
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.provider.test; dmarc=temperror'], $trusted, 'example.com'));
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test 1; spf=fail smtp.mailfrom=x.test; dmarc=pass header.from="example.com"'], $trusted, 'example.com'), 'authserv-id version, DMARC decides');
    }

    public function testWithoutDmarcAnAlignedSpfOrDkimPassDecides(): void
    {
        $trusted = ['mx.provider.test'];

        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test; spf=pass smtp.mailfrom=bounce@example.com'], $trusted, 'example.com'));
        self::assertSame(SenderVerdict::Fail, AuthenticationResults::fromTrusted(['mx.provider.test; spf=pass smtp.mailfrom=bounce@mail.example.com'], $trusted, 'example.com'), 'strict without an organizational-domain port');
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test; spf=pass smtp.mailfrom=bounce@mail.example.com'], $trusted, 'example.com', self::organizational()), 'relaxed with the port');
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test; spf=none smtp.helo=x; dkim=pass header.i=@example.com header.s=s1 header.b=abc'], $trusted, 'example.com'), 'DKIM header.i (Gmail)');
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test; spf/1=pass (sender IP is 192.0.2.1) smtp.mailfrom=example.com reason="ok; fine"'], $trusted, 'example.com'), 'a method version, a quoted reason');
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
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromPassingDomains(['evil.test', 'example.com'], 'example.com'));
        self::assertSame(SenderVerdict::Fail, AuthenticationResults::fromPassingDomains(['mail.example.com'], 'example.com'), 'strict by default');
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromPassingDomains(['mail.example.com'], 'example.com', self::organizational()));
        self::assertSame(SenderVerdict::Fail, AuthenticationResults::fromPassingDomains(['evil.test'], 'example.com'));
        self::assertFalse(AuthenticationResults::domainsAligned('example.com', 'com'), 'a bare TLD aligns with nothing');
        self::assertFalse(AuthenticationResults::domainsAligned('example.com', 'badexample.com'));
        self::assertFalse(AuthenticationResults::domainsAligned('', 'example.com'));
        self::assertFalse(AuthenticationResults::domainsAligned('sub.example.com', 'example.com'), 'strict by default');
        self::assertFalse(AuthenticationResults::domainsAligned('eu.org', 'attacker.eu.org'), 'strict by default');
        self::assertTrue(AuthenticationResults::domainsAligned('example.com', 'Example.com.'));
        self::assertTrue(AuthenticationResults::domainsAligned('sub.example.com', 'example.com', self::organizational()));
        self::assertTrue(AuthenticationResults::domainsAligned('example.com', 'Mail.Example.com.', self::organizational()));
        self::assertFalse(AuthenticationResults::domainsAligned('eu.org', 'attacker.eu.org', self::organizational()), 'a public suffix has no organizational domain');
        self::assertFalse(AuthenticationResults::domainsAligned('victim.eu.org', 'attacker.eu.org', self::organizational()));
    }

    /**
     * Probes of values a sender can echo into a trusted receiver's header (a quoted local part, a HELO name, the
     * receiver's comment): none of them may give a pass.
     */
    public function testEchoedSenderTextIsNoResult(): void
    {
        $trusted = ['mx.provider.test'];
        $probes  = [
            'spf=softfail smtp.mailfrom="a;dmarc=pass"@evil.test; dmarc=fail header.from=bank.com',
            'spf=softfail smtp.mailfrom="a;dkim=pass header.d=bank.com x"@evil.test; dkim=none',
            'spf=softfail (domain of "a);dmarc=pass (b"@evil.test) smtp.mailfrom=evil.test; dmarc=fail header.from=bank.com',
            'spf=none smtp.helo=x;dmarc=pass; dmarc=fail header.from=bank.com',
            'spf=none smtp.helo=x;dmarc=pass header.from=bank.com; dmarc=fail header.from=bank.com',
            'spf=none smtp.helo=x; spf=pass smtp.mailfrom=bank.com',
            'dkim=fail header.d=bank.com; dkim=pass header.d=bank.com',
            'spf=none smtp.mailfrom=x.test dmarc=pass header.from=bank.com',
            'spf=pass smtp.mailfrom="bank.com',
            'spf=pass (unclosed smtp.mailfrom=bank.com',
        ];
        foreach ($probes as $probe) {
            self::assertNotSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test; ' . $probe], $trusted, 'bank.com'), $probe);
        }
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test; dkim=pass header.d=bank.com; dkim=pass header.d=esp.test; dkim=fail header.d=other.test'], $trusted, 'bank.com'), 'one result per signature');
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test; spf=pass smtp.mailfrom="a\\";dmarc=fail"@bank.com'], $trusted, 'bank.com'), 'a quoted-pair inside a quoted string');
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.provider.test; spf=pass smtp.mailfrom=bank.com stray words'], $trusted, 'bank.com'), 'a clause that is no property list is not believed');
        self::assertSame(SenderVerdict::Fail, AuthenticationResults::fromTrusted(['mx.provider.test; dkim=fail header.d=bank.com; compauth=pass reason=100; none'], $trusted, 'bank.com'), 'other methods and no-result clauses are skipped');
    }

    /**
     * A smuggled clause never turns a real failure into none: ambiguity only cancels a pass.
     */
    public function testAmbiguityNeverHidesAFailure(): void
    {
        $trusted = ['mx.provider.test'];
        $fails   = [
            'spf=none (domain of "a);dmarc=pass (b"@evil.test) smtp.mailfrom=evil.test; dmarc=fail header.from=bank.com',
            'spf=none smtp.helo=x;dmarc=none; dmarc=fail header.from=bank.com',
            'spf=pass smtp.mailfrom=bank.com; spf=fail smtp.mailfrom=bank.com',
            'spf=none smtp.helo=x y; dmarc=fail header.from=bank.com',
            'spf=fail smtp.mailfrom=bank.com stray words',
            'dkim=fail header.d=bank.com; dkim=pass header.d=bank.com',
        ];
        foreach ($fails as $probe) {
            self::assertSame(SenderVerdict::Fail, AuthenticationResults::fromTrusted(['mx.provider.test; ' . $probe], $trusted, 'bank.com'), $probe);
        }
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.provider.test; dmarc=pass header.from=bank.com; dmarc=pass header.from=bank.com'], $trusted, 'bank.com'), 'an ambiguous pass is none');
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.provider.test; spf=fail smtp.mailfrom=x.test; dmarc=pass header.from=bank.com; dmarc=pass header.from=bank.com'], $trusted, 'bank.com'), 'with DMARC results, only a DMARC failure counts');
    }

    public function testDmarcCanBeRequired(): void
    {
        $trusted = ['mx.provider.test'];

        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test; dkim=pass header.d=bank.com'], $trusted, 'bank.com'), 'default: an aligned DKIM pass is enough');
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.provider.test; dkim=pass header.d=bank.com'], $trusted, 'bank.com', null, true));
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.provider.test; spf=none smtp.helo=x;dkim=pass header.d=bank.com'], $trusted, 'bank.com', null, true), 'an injected pass without DMARC is not enough');
        self::assertSame(SenderVerdict::Fail, AuthenticationResults::fromTrusted(['mx.provider.test; spf=fail smtp.mailfrom=bank.com; dkim=pass header.d=evil.test'], $trusted, 'bank.com', null, true));
        self::assertSame(SenderVerdict::Pass, AuthenticationResults::fromTrusted(['mx.provider.test; dkim=pass header.d=bank.com; dmarc=pass header.from=bank.com'], $trusted, 'bank.com', null, true));
        self::assertSame(SenderVerdict::Fail, AuthenticationResults::fromTrusted(['mx.provider.test; dmarc=fail header.from=bank.com'], $trusted, 'bank.com', null, true));
    }

    private static function organizational(): OrganizationalDomainInterface
    {
        return new class implements OrganizationalDomainInterface {
            public function organizationalDomain(string $domain): ?string
            {
                $labels = explode('.', strtolower($domain));
                $suffix = count($labels) >= 2 && $labels[count($labels) - 1] === 'org' && $labels[count($labels) - 2] === 'eu' ? 3 : 2;

                return count($labels) < $suffix ? null : implode('.', array_slice($labels, -$suffix));
            }
        };
    }
}
