<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap;

use InvalidArgumentException;
use LogicException;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFailure;
use Nowo\MailKitBundle\Mailbox\Imap\ImapAccount;
use Nowo\MailKitBundle\Mailbox\Imap\ImapAuthMode;
use Nowo\MailKitBundle\Mailbox\Imap\ImapEncryption;
use Nowo\MailKitBundle\Mailbox\Imap\ImapProbeResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function print_r;
use function serialize;
use function str_repeat;
use function strlen;
use function unserialize;
use function var_export;

/**
 * 2.12.0 IMAP account: TLS mandatory (plain refused), validated fields, password never shown or serialised.
 */
final class ImapAccountTest extends TestCase
{
    public function testEncryptionIsMandatory(): void
    {
        self::assertSame(ImapEncryption::Ssl, ImapEncryption::fromConfig(' SSL '));
        self::assertSame(ImapEncryption::Ssl, ImapEncryption::fromConfig('tls'));
        self::assertSame(ImapEncryption::Ssl, ImapEncryption::fromConfig('imaps'));
        self::assertSame(ImapEncryption::StartTls, ImapEncryption::fromConfig('STARTTLS'));
        self::assertSame(993, ImapEncryption::Ssl->defaultPort());
        self::assertSame(143, ImapEncryption::StartTls->defaultPort());
        foreach (['none', 'plain', '', 'off'] as $plain) {
            try {
                ImapEncryption::fromConfig($plain);
                self::fail($plain . ' must be refused');
            } catch (InvalidArgumentException $failure) {
                self::assertStringContainsString('plain connections are refused', $failure->getMessage());
            }
        }
    }

    public function testAPasswordAccount(): void
    {
        $account = ImapAccount::withPassword(' [IMAP.Example.COM.] ', null, ImapEncryption::Ssl, 'inbox@example.com', 'p4ss');
        self::assertSame('imap.example.com', $account->host);
        self::assertSame(993, $account->port);
        self::assertSame(ImapAuthMode::Password, $account->authMode);
        self::assertSame('p4ss', $account->revealPassword());
        self::assertSame('INBOX', $account->folder);
        self::assertSame('Processed', $account->processedFolder);
        self::assertSame('imap:imap.example.com:993:inbox@example.com', $account->accountId());
        $dump = print_r($account, true) . var_export($account->__debugInfo(), true);
        self::assertStringNotContainsString('p4ss', $dump);
        self::assertStringNotContainsString('inbox@example.com', var_export($account->__debugInfo(), true));
    }

    public function testAnXOAuth2AccountHasNoPassword(): void
    {
        $account = ImapAccount::withXOAuth2('imap.example.com', 1143, ImapEncryption::StartTls, 'inbox@example.com', 'Archivo/Entrada', 'Hecho');
        self::assertSame(ImapAuthMode::XOAuth2, $account->authMode);
        self::assertSame(1143, $account->port);
        self::assertSame('Archivo/Entrada', $account->folder);
        $this->expectException(LogicException::class);
        $account->revealPassword();
    }

    public function testSerialisationIsRefused(): void
    {
        $account = ImapAccount::withPassword('imap.example.com', null, ImapEncryption::Ssl, 'u', 'p');
        try {
            serialize($account);
            self::fail('serialize');
        } catch (LogicException) {
        }
        $this->expectException(LogicException::class);
        unserialize('O:' . strlen(ImapAccount::class) . ':"' . ImapAccount::class . '":0:{}');
    }

    /**
     * @return iterable<string, array{0: callable(): ImapAccount}>
     */
    public static function invalid(): iterable
    {
        yield 'empty host' => [static fn (): ImapAccount => ImapAccount::withPassword(' ', null, ImapEncryption::Ssl, 'u', 'p')];
        yield 'url as host' => [static fn (): ImapAccount => ImapAccount::withPassword('imap.example.com/x', null, ImapEncryption::Ssl, 'u', 'p')];
        yield 'user info host' => [static fn (): ImapAccount => ImapAccount::withPassword('u@imap.example.com', null, ImapEncryption::Ssl, 'u', 'p')];
        yield 'port zero' => [static fn (): ImapAccount => ImapAccount::withPassword('imap.example.com', 0, ImapEncryption::Ssl, 'u', 'p')];
        yield 'port too high' => [static fn (): ImapAccount => ImapAccount::withPassword('imap.example.com', 70_000, ImapEncryption::Ssl, 'u', 'p')];
        yield 'blank user' => [static fn (): ImapAccount => ImapAccount::withPassword('imap.example.com', null, ImapEncryption::Ssl, '  ', 'p')];
        yield 'user with newline' => [static fn (): ImapAccount => ImapAccount::withPassword('imap.example.com', null, ImapEncryption::Ssl, "u\r\nA1 LOGOUT", 'p')];
        yield 'empty password' => [static fn (): ImapAccount => ImapAccount::withPassword('imap.example.com', null, ImapEncryption::Ssl, 'u', '')];
        yield 'password with newline' => [static fn (): ImapAccount => ImapAccount::withPassword('imap.example.com', null, ImapEncryption::Ssl, 'u', "p\n")];
        yield 'password too long' => [static fn (): ImapAccount => ImapAccount::withPassword('imap.example.com', null, ImapEncryption::Ssl, 'u', str_repeat('p', 1025))];
        yield 'wildcard folder' => [static fn (): ImapAccount => ImapAccount::withPassword('imap.example.com', null, ImapEncryption::Ssl, 'u', 'p', 'INBOX*')];
        yield 'spaced folder' => [static fn (): ImapAccount => ImapAccount::withXOAuth2('imap.example.com', null, ImapEncryption::Ssl, 'u', ' INBOX')];
        yield 'same folders' => [static fn (): ImapAccount => ImapAccount::withXOAuth2('imap.example.com', null, ImapEncryption::Ssl, 'u', 'INBOX', 'inbox')];
        yield 'control in folder' => [static fn (): ImapAccount => ImapAccount::withXOAuth2('imap.example.com', null, ImapEncryption::Ssl, 'u', 'INBOX', "Done\x07")];
    }

    /**
     * @param callable(): ImapAccount $build
     */
    #[DataProvider('invalid')]
    public function testInvalidValuesAreRefused(callable $build): void
    {
        $this->expectException(InvalidArgumentException::class);
        $build();
    }

    public function testProbeResultAndFailureMessages(): void
    {
        self::assertTrue((new ImapProbeResult(null, true, 3))->isOk());
        self::assertFalse((new ImapProbeResult(ImapProbeResult::AUTH_FAILED, false, 3))->isOk());
        $failure = new ImapFailure(ImapFailure::AUTH, 'login');
        self::assertSame('IMAP login failed (auth_failed).', $failure->getMessage());
        self::assertSame(ImapFailure::AUTH, $failure->kind);
    }
}
