<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap;

use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFailure;
use Nowo\MailKitBundle\Mailbox\Imap\ImapHostGuard;
use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookupInterface;
use PHPUnit\Framework\TestCase;

use const DNS_A;
use const DNS_AAAA;

/**
 * 2.12.0 IMAP host guard: private / reserved / local / metadata refused unless allowed (metadata never), one lookup,
 * the checked address returned for the connection (DNS rebinding).
 */
final class ImapHostGuardTest extends TestCase
{
    /** @var array<string, array{a?: list<string>, aaaa?: list<string>, fallback?: list<mixed>}> */
    private array $records = [
        'imap.example.com'     => ['a' => ['93.184.215.14', 'not-an-ip'], 'aaaa' => ['2606:2800:21f:cb07:6820:80da:af6b:8b2c']],
        'v6.example.com'       => ['aaaa' => ['2606:2800:21f:cb07:6820:80da:af6b:8b2c']],
        'old.example.com'      => ['fallback' => ['93.184.215.14', 7]],
        'rebind.example.com'   => ['a' => ['93.184.215.14', '10.0.0.8']],
        'metadata.example.com' => ['a' => ['169.254.169.254']],
        'mail.corp.example'    => ['a' => ['10.1.2.3']],
    ];

    public function testPublicServersResolveOnceToTheCheckedAddress(): void
    {
        $guard = $this->guard();
        self::assertSame('93.184.215.14', $guard->resolve('IMAP.example.com.'));
        self::assertSame('2606:2800:21f:cb07:6820:80da:af6b:8b2c', $guard->resolve('v6.example.com'));
        self::assertSame('93.184.215.14', $guard->resolve('old.example.com'));
        self::assertSame('93.184.215.14', $guard->resolve('93.184.215.14'));
        self::assertSame('2606:2800:21f:cb07:6820:80da:af6b:8b2c', $guard->resolve('[2606:2800:21f:cb07:6820:80da:af6b:8b2c]'));
    }

    public function testRefusals(): void
    {
        $guard = $this->guard();
        $cases = [
            '10.0.0.5'                 => ImapFailure::HOST_NOT_ALLOWED,
            '127.0.0.1'                => ImapFailure::HOST_NOT_ALLOWED,
            '[::1]'                    => ImapFailure::HOST_NOT_ALLOWED,
            '169.254.169.254'          => ImapFailure::HOST_NOT_ALLOWED,
            'localhost'                => ImapFailure::HOST_NOT_ALLOWED,
            'mail.local'               => ImapFailure::HOST_NOT_ALLOWED,
            'mailserver'               => ImapFailure::HOST_NOT_ALLOWED,
            'metadata.google.internal' => ImapFailure::HOST_NOT_ALLOWED,
            'rebind.example.com'       => ImapFailure::HOST_NOT_ALLOWED,
            'metadata.example.com'     => ImapFailure::HOST_NOT_ALLOWED,
            'bad host!'                => ImapFailure::HOST_NOT_ALLOWED,
            ''                         => ImapFailure::HOST_NOT_ALLOWED,
            'nowhere.example.com'      => ImapFailure::HOST_UNRESOLVABLE,
        ];
        foreach ($cases as $host => $kind) {
            try {
                $guard->resolve($host);
                self::fail($host . ' must be refused');
            } catch (ImapFailure $failure) {
                self::assertSame($kind, $failure->kind, (string) $host);
            }
        }
    }

    public function testAllowedHostsAndPrivateMode(): void
    {
        $allowed = $this->guard(['Mail.Corp.Example', '10.9.9.9', 'mailserver']);
        self::assertSame('10.1.2.3', $allowed->resolve('mail.corp.example'));
        self::assertSame('10.9.9.9', $allowed->resolve('10.9.9.9'));
        $private = $this->guard([], true);
        self::assertSame('10.0.0.8', $this->guard([], true, ['mailserver' => ['a' => ['10.0.0.8']]])->resolve('mailserver'));
        self::assertSame('127.0.0.1', $private->resolve('127.0.0.1'));
        foreach (['169.254.169.254', 'metadata.example.com'] as $metadata) {
            try {
                $private->resolve($metadata);
                self::fail($metadata . ': cloud metadata is never allowed');
            } catch (ImapFailure $failure) {
                self::assertSame(ImapFailure::HOST_NOT_ALLOWED, $failure->kind);
            }
        }
    }

    /**
     * @param list<string> $allowed
     * @param array<string, array{a?: list<string>, aaaa?: list<string>, fallback?: list<mixed>}> $extra
     */
    private function guard(array $allowed = [], bool $private = false, array $extra = []): ImapHostGuard
    {
        $records = $extra + $this->records;
        $dns     = $this->createStub(HostnameDnsLookupInterface::class);
        $dns->method('dnsGetRecord')->willReturnCallback(static function (string $host, int $type) use ($records): array|false {
            $list = $records[$host][$type === DNS_A ? 'a' : 'aaaa'] ?? null;
            if ($list === null) {
                return false;
            }
            $out = ['junk'];
            foreach ($list as $ip) {
                $out[] = $type === DNS_AAAA ? ['ipv6' => $ip] : ['ip' => $ip];
            }

            return $out;
        });
        $dns->method('hostByNameL')->willReturnCallback(static fn (string $host): array|false => $records[$host]['fallback'] ?? false);

        return new ImapHostGuard($allowed, $private, $dns);
    }
}
