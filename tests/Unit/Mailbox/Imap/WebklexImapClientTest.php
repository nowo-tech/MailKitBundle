<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap;

use DateTimeImmutable;
use Nowo\MailKitBundle\Mailbox\Imap\Client\GuardedImapProtocol;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapConnectionInterface;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapEndpoint;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFailure;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFolderStatus;
use Nowo\MailKitBundle\Mailbox\Imap\Client\WebklexImapConnection;
use Nowo\MailKitBundle\Mailbox\Imap\Client\WebklexImapConnector;
use Nowo\MailKitBundle\Mailbox\Imap\ImapAuthMode;
use Nowo\MailKitBundle\Mailbox\Imap\ImapEncryption;
use Nowo\MailKitBundle\Tests\Support\QuietImapProtocol;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Exceptions\AuthFailedException;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;
use Webklex\PHPIMAP\Exceptions\RuntimeException as WebklexRuntimeException;

use function fopen;
use function hrtime;

/**
 * 2.12.0 default IMAP client on webklex/php-imap's protocol layer, with the protocol mocked (no network): TLS options
 * (verification on, peer name = host, checked address), deadlines, login / XOAUTH2, fixed failures, read-only reads,
 * MOVE with the UID EXPUNGE fallback, modified UTF-7 folder names.
 */
final class WebklexImapClientTest extends TestCase
{
    public function testConnectPinsTheAddressAndVerifiesTheCertificate(): void
    {
        $protocol = $this->protocol();
        $protocol->expects(self::once())->method('setDeadline')->with(self::greaterThan((int) hrtime(true) + 59_000_000_000));
        $protocol->expects(self::once())->method('setReadLimits')->with(20, 1001, 2002 + ImapEndpoint::BUDGET_SLACK);
        $protocol->expects(self::once())->method('setConnectionTimeout')->with(7)->willReturnSelf();
        $protocol->expects(self::once())->method('setSslOptions')->with(self::callback(static fn (array $options): bool => $options['peer_name'] === 'imap.example.com' && $options['verify_peer'] === true && $options['verify_peer_name'] === true && $options['allow_self_signed'] === false))->willReturnSelf();
        $protocol->expects(self::once())->method('connect')->with('[2606:2800::1]', 993)->willReturn(true);
        $protocol->method('getStream')->willReturn(fopen('php://memory', 'r+'));
        $protocol->expects(self::once())->method('login')->with('inbox@example.com', 'secret')->willReturn(self::response(['OK']));
        $connector  = new WebklexImapConnector(static fn (ImapEncryption $encryption): GuardedImapProtocol => $protocol);
        $connection = $connector->connect(new ImapEndpoint('imap.example.com', '2606:2800::1', 993, ImapEncryption::Ssl, 7, 20, 60, 1001), 'inbox@example.com', 'secret', ImapAuthMode::Password);
        self::assertInstanceOf(WebklexImapConnection::class, $connection);

        $xoauth = $this->protocol(true);
        $xoauth->method('connect')->willReturn(true);
        $xoauth->method('getStream')->willReturn(false);
        $xoauth->expects(self::once())->method('authenticate')->with('inbox@example.com', 'token')->willReturn(self::response(['OK']));
        (new WebklexImapConnector(static fn (): GuardedImapProtocol => $xoauth))->connect(new ImapEndpoint('imap.example.com', '93.184.215.14', 143, ImapEncryption::StartTls), 'inbox@example.com', 'token', ImapAuthMode::XOAuth2);
    }

    public function testConnectAndLoginFailuresAreFixed(): void
    {
        $endpoint = new ImapEndpoint('imap.example.com', '93.184.215.14', 993, ImapEncryption::Ssl);
        $down     = $this->protocol(true);
        $down->method('connect')->willThrowException(new ConnectionFailedException('connection failed'));
        $down->expects(self::once())->method('logout');
        $this->assertFailure(ImapFailure::CONNECT, static fn (): ImapConnectionInterface => (new WebklexImapConnector(static fn (): GuardedImapProtocol => $down))->connect($endpoint, 'u', 'p', ImapAuthMode::Password));

        $refused = $this->protocol(true);
        $refused->method('connect')->willReturn(true);
        $refused->method('login')->willThrowException(new ImapServerErrorException('NO [AUTHENTICATIONFAILED] Invalid credentials '));
        $this->assertFailure(ImapFailure::AUTH, static fn (): ImapConnectionInterface => (new WebklexImapConnector(static fn (): GuardedImapProtocol => $refused))->connect($endpoint, 'u', 'p', ImapAuthMode::Password));

        $token = $this->protocol(true);
        $token->method('connect')->willReturn(true);
        $token->method('authenticate')->willThrowException(new ImapServerErrorException('BAD invalid token'));
        $this->assertFailure(ImapFailure::AUTH, static fn (): ImapConnectionInterface => (new WebklexImapConnector(static fn (): GuardedImapProtocol => $token))->connect($endpoint, 'u', 't', ImapAuthMode::XOAuth2));

        // A credential response code (or an alert) is a refusal too.
        foreach (['NO [WEBALERT https://accounts.example.com/continue] Web login required ', 'NO [ALERT] Application-specific password required ', 'NO [EXPIRED] Password expired ', 'no [authorizationfailed] Not allowed '] as $status) {
            $denied = $this->protocol(true);
            $denied->method('connect')->willReturn(true);
            $denied->method('login')->willThrowException(new ImapServerErrorException($status));
            $this->assertFailure(ImapFailure::AUTH, static fn (): ImapConnectionInterface => (new WebklexImapConnector(static fn (): GuardedImapProtocol => $denied))->connect($endpoint, 'u', 'p', ImapAuthMode::Password));
        }

        // Audit ZLD-L-2 / ZLD-v-I-1: only NO / BAD is a refusal; BYE, [UNAVAILABLE], a timeout or a reset is retried.
        $transient = [
            new ImapServerErrorException('BYE server shutting down '),
            new ImapServerErrorException('NO [UNAVAILABLE] Try again later '),
            new ImapServerErrorException('NO [INUSE] Mailbox in use '),
            new ImapServerErrorException('NO [LIMIT] Too many connections '),
            new ImapServerErrorException('BAD [SERVERBUG] Internal error '),
            new ImapServerErrorException('NO [OVERQUOTA] Over quota '),
            new AuthFailedException('failed to authenticate', 0, new WebklexRuntimeException('empty response')),
            new WebklexRuntimeException('operation deadline exceeded'),
        ];
        foreach ($transient as $failure) {
            $flaky = $this->protocol(true);
            $flaky->method('connect')->willReturn(true);
            $flaky->method('login')->willThrowException($failure);
            $this->assertFailure(ImapFailure::CONNECT, static fn (): ImapConnectionInterface => (new WebklexImapConnector(static fn (): GuardedImapProtocol => $flaky))->connect($endpoint, 'u', 'p', ImapAuthMode::Password));
        }

        // The default protocol object, against a closed local port: refused, no exception leaks.
        $this->assertFailure(ImapFailure::CONNECT, static fn (): ImapConnectionInterface => (new WebklexImapConnector())->connect(new ImapEndpoint('localhost', '127.0.0.1', 1, ImapEncryption::StartTls, 1, 1), 'u', 'p', ImapAuthMode::Password));
    }

    public function testFoldersAreOpenedReadOnlyOrReadWrite(): void
    {
        $protocol = $this->protocol();
        $protocol->expects(self::once())->method('examineFolder')->with('INBOX')->willReturn(self::response(['uidvalidity' => 5, 'uidnext' => 9, 'exists' => 3]));
        $protocol->expects(self::once())->method('selectFolder')->with('Entrada &AOk-')->willReturn(self::response(['uidvalidity' => 5]));
        $connection = new WebklexImapConnection($protocol);
        $status     = $connection->examine('INBOX');
        self::assertSame([5, 9, 3], [$status->uidValidity, $status->uidNext, $status->exists]);
        $status = $connection->select('Entrada é');
        self::assertSame([5, 0, 0], [$status->uidValidity, $status->uidNext, $status->exists]);
    }

    public function testFolderFailures(): void
    {
        $cases = [
            ImapFailure::FOLDER_MISSING => [new ImapServerErrorException('NO'), null],
            ImapFailure::PROTOCOL       => [new RuntimeException('timeout'), null],
        ];
        foreach ($cases as $kind => [$exception]) {
            $protocol = $this->protocol();
            $protocol->method('examineFolder')->willThrowException($exception);
            $this->assertFailure($kind, static fn (): ImapFolderStatus => (new WebklexImapConnection($protocol))->examine('INBOX'));
        }
        $errors = $this->protocol();
        $errors->method('examineFolder')->willReturn(self::response(['uidvalidity' => 1])->addError('request failed'));
        $this->assertFailure(ImapFailure::FOLDER_MISSING, static fn (): ImapFolderStatus => (new WebklexImapConnection($errors))->examine('INBOX'));
        $noValidity = $this->protocol();
        $noValidity->method('examineFolder')->willReturn(self::response(['uidnext' => 4]));
        $this->assertFailure(ImapFailure::PROTOCOL, static fn (): ImapFolderStatus => (new WebklexImapConnection($noValidity))->examine('INBOX'));
    }

    public function testSearchSizesAndFetches(): void
    {
        $protocol = $this->protocol();
        $searches = [];
        $protocol->method('uidSearch')->willReturnCallback(static function (string $criteria, int $limit, int $min) use (&$searches): array {
            $searches[] = $criteria . ' ' . $limit . ' ' . $min;

            return match ($criteria) {
                'SINCE 01-Dec-2026' => [3, 7],
                'UID *'             => [40],
                'UID 99:*'          => [],
                default             => [12],
            };
        });
        $protocol->method('fetch')->willReturnCallback(static fn (array $items, array $uids): Response => match ($items[0]) {
            'RFC822.SIZE' => self::response([3 => '120', 7 => 99, 'x' => 1, 8 => 'big']),
            default       => self::response([]),
        });
        $requested = [];
        $protocol->method('fetchSection')->willReturnCallback(static function (int $uid, string $item, int $max) use (&$requested): ?string {
            $requested[] = $item . ' ' . $max;

            return $uid === 3 ? ($item === 'BODY.PEEK[]<0.101>' ? "Subject: a\r\n\r\nb" : "Subject: a\r\n") : null;
        });
        $connection = new WebklexImapConnection($protocol);
        self::assertSame([3, 7], $connection->searchSince(new DateTimeImmutable('2026-12-01')));
        self::assertSame([12], $connection->searchFrom(12, 500));
        self::assertSame(40, $connection->highestUid());
        // Audit ZLD-v4-M-2: MailKit's streaming reader, with the cap and the cursor as the lowest UID kept.
        self::assertSame(['SINCE 01-Dec-2026 100000 1', 'UID 12:* 500 12', 'UID * 1 1'], $searches);
        $empty = $this->protocol();
        $empty->method('uidSearch')->willReturn([]);
        self::assertSame(0, (new WebklexImapConnection($empty))->highestUid());
        self::assertSame([], $connection->sizes([]));
        self::assertSame([3 => 120, 7 => 99], $connection->sizes([3, 7, 8]));
        self::assertSame("Subject: a\r\n\r\nb", $connection->fetchRaw(3, 101));
        self::assertNull($connection->fetchRaw(4, 101));
        self::assertSame("Subject: a\r\n", $connection->fetchHeader(3, 262_145));
        self::assertNull($connection->fetchHeader(4, 262_145));
        // Audit ZLD-L-1: partial fetches, never more than asked, never \Seen.
        self::assertContains('BODY.PEEK[]<0.101> 101', $requested);
        self::assertContains('BODY.PEEK[HEADER]<0.262145> 262145', $requested);

        $broken = $this->protocol();
        $broken->method('uidSearch')->willThrowException(new RuntimeException('x'));
        $broken->method('fetch')->willThrowException(new RuntimeException('x'));
        $broken->method('fetchSection')->willThrowException(new RuntimeException('x'));
        $this->assertFailure(ImapFailure::PROTOCOL, static fn (): array => (new WebklexImapConnection($broken))->searchFrom(1));
        $this->assertFailure(ImapFailure::PROTOCOL, static fn (): ?string => (new WebklexImapConnection($broken))->fetchRaw(1, 10));
        $this->assertFailure(ImapFailure::PROTOCOL, static fn (): array => (new WebklexImapConnection($broken))->sizes([1]));
        $odd = $this->protocol();
        $odd->method('fetch')->willReturn(self::response('no list'));
        self::assertSame([], (new WebklexImapConnection($odd))->sizes([1]));
    }

    public function testFlagsMovesAndFolders(): void
    {
        $protocol = $this->protocol();
        $protocol->method('escapeString')->willReturnArgument(0);
        $protocol->expects(self::exactly(2))->method('store');
        $commands = [];
        $protocol->method('requestAndResponse')->willReturnCallback(static function (string $command, array $tokens) use (&$commands): Response {
            $commands[] = $command;
            if ($command === 'UID MOVE' && $tokens[0] === '5') {
                throw new ImapServerErrorException('NO MOVE');
            }
            if ($command === 'UID EXPUNGE') {
                throw new ImapServerErrorException('BAD');
            }

            return self::response(['OK']);
        });
        $protocol->method('folders')->willReturnCallback(static fn (string $reference, string $name): Response => self::response(['Processed' => [], 'inbox' => []]));
        $protocol->expects(self::once())->method('createFolder')->with('Hecho &AOk-');
        $connection = new WebklexImapConnection($protocol);
        $connection->addSeen(4);
        $connection->move(4, 'Processed');
        $connection->move(5, 'Processed');
        self::assertSame(['UID MOVE', 'UID MOVE', 'UID COPY', 'UID EXPUNGE'], $commands);
        self::assertTrue($connection->exists('Processed'));
        self::assertTrue($connection->exists('INBOX'));
        self::assertFalse($connection->exists('Other'));
        $connection->create('Hecho é');
    }

    public function testFolderNamesAreModifiedUtf7(): void
    {
        // Audit ZLD-I-5: "&" is the shift character of modified UTF-7 and is sent as "&-".
        $protocol = $this->protocol();
        $protocol->expects(self::once())->method('examineFolder')->with('R&-D')->willReturn(self::response(['uidvalidity' => 2]));
        $protocol->expects(self::once())->method('createFolder')->with('Hecho &AOk- &- D&-');
        $connection = new WebklexImapConnection($protocol);
        self::assertSame(2, $connection->examine('R&D')->uidValidity);
        $connection->create('Hecho é & D&');
    }

    public function testFlagMoveAndFolderFailures(): void
    {
        $protocol = $this->protocol();
        $protocol->method('escapeString')->willReturnArgument(0);
        $protocol->method('store')->willThrowException(new RuntimeException('x'));
        $protocol->method('requestAndResponse')->willReturnCallback(static function (string $command): Response {
            throw $command === 'UID MOVE' ? new RuntimeException('broken pipe') : new ImapServerErrorException('NO');
        });
        $protocol->method('folders')->willThrowException(new RuntimeException('x'));
        $protocol->method('createFolder')->willThrowException(new ImapServerErrorException('NO'));
        $connection = new WebklexImapConnection($protocol);
        $this->assertFailure(ImapFailure::PROTOCOL, static fn () => $connection->addSeen(1));
        $this->assertFailure(ImapFailure::PROTOCOL, static fn () => $connection->move(1, 'Processed'));
        $this->assertFailure(ImapFailure::PROTOCOL, static fn (): bool => $connection->exists('Processed'));
        $this->assertFailure(ImapFailure::PROTOCOL, static fn () => $connection->create('Processed'));

        $noMove = $this->protocol();
        $noMove->method('escapeString')->willReturnArgument(0);
        $noMove->method('requestAndResponse')->willThrowException(new ImapServerErrorException('NO'));
        $this->assertFailure(ImapFailure::PROTOCOL, static fn () => (new WebklexImapConnection($noMove))->move(1, 'Processed'));
    }

    public function testCloseLogsOutOnceAndNeverThrows(): void
    {
        $protocol = $this->protocol();
        $protocol->expects(self::once())->method('logout')->willThrowException(new AuthFailedException('x'));
        $connection = new WebklexImapConnection($protocol);
        $connection->close();
        $connection->close();
    }

    /**
     * A protocol double; with `$connector` its fluent setters return itself (PHPUnit cannot double the abstract
     * parent their declared return type names).
     *
     * @return MockObject&QuietImapProtocol
     */
    private function protocol(bool $connector = false): QuietImapProtocol
    {
        $protocol = $this->createMock(QuietImapProtocol::class);
        if ($connector) {
            $protocol->method('setConnectionTimeout')->willReturnSelf();
            $protocol->method('setSslOptions')->willReturnSelf();
        }

        return $protocol;
    }

    private static function response(mixed $result): Response
    {
        return (new Response(0))->setResult($result);
    }

    /**
     * @param callable(): mixed $call
     */
    private function assertFailure(string $kind, callable $call): void
    {
        try {
            $call();
            self::fail('Expected ' . $kind);
        } catch (ImapFailure $failure) {
            self::assertSame($kind, $failure->kind);
            self::assertStringNotContainsString('LOGIN', $failure->getMessage());
            self::assertNull($failure->getPrevious(), 'the library exception is never chained');
        }
    }
}
