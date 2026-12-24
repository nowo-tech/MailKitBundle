<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Imap;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSender;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSendOptions;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncEngine;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncOptions;
use Nowo\MailKitBundle\Mailbox\Html\MailHtmlSanitizer;
use Nowo\MailKitBundle\Mailbox\Html\RemoteImages;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapConnectionInterface;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapEndpoint;
use Nowo\MailKitBundle\Mailbox\Imap\Client\WebklexImapConnector;
use Nowo\MailKitBundle\Mailbox\Imap\ImapAccount;
use Nowo\MailKitBundle\Mailbox\Imap\ImapAuthMode;
use Nowo\MailKitBundle\Mailbox\Imap\ImapEncryption;
use Nowo\MailKitBundle\Mailbox\Imap\ImapHostGuard;
use Nowo\MailKitBundle\Mailbox\Imap\ImapMailboxGateway;
use Nowo\MailKitBundle\Mailbox\Imap\ImapProbeResult;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\FetchMailboxMessage;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\MailboxMessageHandler;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\SyncMailboxFolder;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Mailbox\Mime\RawMimeReader;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\MailboxAccessToken;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxSettings;
use Nowo\MailKitBundle\Mailbox\Value\MailboxStatus;
use Nowo\MailKitBundle\Mailbox\Value\SyncedMessage;
use Nowo\MailKitBundle\Tests\Support\MemoryImapAccounts;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use Nowo\MailKitBundle\Tests\Support\RecordingBus;
use Nowo\MailKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookupInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;
use Throwable;

use function array_map;
use function array_shift;
use function array_values;
use function escapeshellarg;
use function fclose;
use function fgets;
use function file_get_contents;
use function fwrite;
use function getenv;
use function gethostbyname;
use function ini_get;
use function is_resource;
use function is_string;
use function json_encode;
use function shell_exec;
use function sort;
use function sprintf;
use function str_contains;
use function stream_context_create;
use function stream_socket_client;
use function usleep;

use const DNS_A;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * 2.14.0: the IMAP gateway against a real server — GreenMail with a test CA (`make test-imap`, docker compose profile
 * `imap`). Implicit TLS and STARTTLS with certificate verification, a wrong certificate name refused, password and
 * XOAUTH2 login, the readiness probe, and a full sweep: raw MIME to the sink, `\Seen` + `UID MOVE` to a processed
 * folder created on the fly, nothing read twice.
 *
 * Skipped unless `MAIL_KIT_TEST_IMAP_HOST` names the server and PHP trusts the test CA (`-d openssl.cafile=…`); CI
 * runs it in its `imap` job. The user and password are fake GreenMail test values.
 */
#[Group('imap')]
final class GreenMailImapTest extends TestCase
{
    private const USER = 'inbox@imap.test';

    private const PASSWORD = 'not-a-real-password';

    private string $host;

    private string $address;

    private MemoryMailboxPorts $ports;

    private MemoryImapAccounts $accounts;

    private RecordingBus $bus;

    private RecordingLogger $log;

    private MailboxSyncEngine $engine;

    private MailboxMessageHandler $handler;

    private ImapMailboxGateway $gateway;

    protected function setUp(): void
    {
        $host = getenv('MAIL_KIT_TEST_IMAP_HOST');
        if (!is_string($host) || $host === '' || (string) ini_get('openssl.cafile') === '') {
            self::markTestSkipped('Needs MAIL_KIT_TEST_IMAP_HOST and the test CA in openssl.cafile (make test-imap).');
        }
        $this->host    = $host;
        $this->address = gethostbyname($host);
        $this->reset();

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $registry   = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnection')->willReturn($connection);
        $clock     = new NativeClock();
        $this->log = new RecordingLogger();
        $store     = new MailboxStore($registry, null, '', $clock, $this->log);
        $store->execute($store->missingTablesSql());
        $this->ports    = (new MemoryMailboxPorts())->add(new MailboxSettings(new MailboxId('mbx-gm'), MailboxProvider::Imap, self::USER, [FolderRef::inbox()]));
        $this->accounts = (new MemoryImapAccounts())->add('mbx-gm', $this->account());
        $this->bus      = new RecordingBus();
        $address        = $this->address;
        $dns            = $this->createStub(HostnameDnsLookupInterface::class);
        $dns->method('dnsGetRecord')->willReturnCallback(static fn (string $name, int $type): array => $type === DNS_A ? [['ip' => $address]] : []);
        $this->gateway = new ImapMailboxGateway(
            new WebklexImapConnector(),
            $this->accounts,
            new ImapHostGuard([$host, 'wrong-name.test'], false, $dns),
            new GraphMessageNormalizer(new MailHtmlSanitizer(RemoteImages::Blocked)),
            logger: $this->log,
        );
        $this->engine = new MailboxSyncEngine(
            $store,
            $this->ports,
            $this->ports,
            $this->ports,
            $this->ports,
            $this->ports,
            ['imap' => $this->gateway],
            $this->bus,
            new MailboxSyncOptions(notificationUrl: 'https://app.example.com/hooks/mail-kit/v1/mailbox/graph'),
            new RecordingEventDispatcher(),
            $clock,
            $this->log,
        );
        $options       = new MailboxSendOptions();
        $sender        = new MailboxSender($this->engine, $store, $this->bus, $options, $clock, $this->log);
        $this->handler = new MailboxMessageHandler($this->engine, $this->bus, $this->log, $sender, $options->sentCopyAttempts, $options->sentCopyDelayMs, ($options->staleClaimSeconds + 1) * 1000);
    }

    public function testTheProbeOverImplicitTlsAndStartTls(): void
    {
        $result = $this->gateway->probe($this->account());
        self::assertNull($result->failure);
        self::assertFalse($result->processedFolderExists, 'the probe creates nothing');

        $startTls = ImapAccount::withPassword($this->host, 3143, ImapEncryption::StartTls, self::USER, self::PASSWORD, 'INBOX', 'Processed');
        self::assertNull($this->gateway->probe($startTls)->failure, 'STARTTLS upgrade with the certificate verified');
    }

    public function testAServerCertificateFromAnUnknownCaIsRefused(): void
    {
        // The same connection with PHP's default trust store only: verification is on, so the test CA is unknown.
        $child = sprintf(
            '%s -d openssl.cafile= -d display_errors=1 %s %s %s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../../Support/Imap/greenmail/untrusted-connect.php'),
            escapeshellarg($this->host),
            escapeshellarg($this->address),
            escapeshellarg(self::USER),
            escapeshellarg(self::PASSWORD),
        );

        $output = (string) shell_exec($child);

        self::assertStringContainsString('certificate verify failed', $output);
        self::assertStringEndsWith('connect_failed', $output);
    }

    public function testTheProbeFailsWithNeutralReasons(): void
    {
        self::assertSame(ImapProbeResult::AUTH_FAILED, $this->gateway->probe($this->account(password: 'wrong-test-password'))->failure);
        self::assertSame(ImapProbeResult::FOLDER_MISSING, $this->gateway->probe($this->account(folder: 'Nope'))->failure);
        // The certificate names imap.test only: the same server under another name is refused before any login.
        $wrongName = ImapAccount::withPassword('wrong-name.test', 3993, ImapEncryption::Ssl, self::USER, self::PASSWORD);
        self::assertSame(ImapProbeResult::CONNECT_FAILED, $this->gateway->probe($wrongName)->failure);
        // Implicit TLS against the plain port: no handshake, no fallback to plain text.
        $plainPort = ImapAccount::withPassword($this->host, 3143, ImapEncryption::Ssl, self::USER, self::PASSWORD);
        self::assertSame(ImapProbeResult::CONNECT_FAILED, $this->gateway->probe($plainPort)->failure);
        self::assertSame(ImapProbeResult::HOST_NOT_ALLOWED, $this->gateway->probe(ImapAccount::withPassword('other.test', 3993, ImapEncryption::Ssl, self::USER, self::PASSWORD))->failure);
        foreach ($this->log->records as $record) {
            self::assertStringNotContainsString(self::PASSWORD, json_encode($record, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('wrong-test-password', json_encode($record, JSON_THROW_ON_ERROR));
        }
    }

    public function testXoauth2Login(): void
    {
        // GreenMail accepts the user's password as its bearer token.
        $account = ImapAccount::withXOAuth2($this->host, 3993, ImapEncryption::Ssl, self::USER);

        self::assertNull($this->gateway->probe($account, new MailboxAccessToken(self::PASSWORD, new DateTimeImmutable('+1 hour'), []))->failure);
        self::assertSame(ImapProbeResult::AUTH_FAILED, $this->gateway->probe($account, new MailboxAccessToken('wrong-test-token', new DateTimeImmutable('+1 hour'), []))->failure);
        self::assertSame(ImapProbeResult::TOKEN_MISSING, $this->gateway->probe($account)->failure);
    }

    public function testASweepDeliversRawMimeThenFlagsAndMovesEachMessageOnce(): void
    {
        $this->send('First', 'hello one');
        $this->send('Zweite Nachricht', "caf\u{e9} two");
        $this->send('Third', 'hello three');

        $status = $this->engine->start(new MailboxId('mbx-gm'));
        self::assertSame(MailboxStatus::Active, $status->status);
        self::assertSame([], $this->drain());

        $stored = array_values($this->ports->stored);
        self::assertCount(3, $stored);
        $subjects = array_map(static fn (SyncedMessage $m): string => $m->subject, $stored);
        sort($subjects);
        self::assertSame(['First', 'Third', 'Zweite Nachricht'], $subjects);
        foreach ($stored as $message) {
            self::assertIsString($message->rawMime);
            $mime = (new RawMimeReader())->read($message->rawMime);
            self::assertSame($message->subject, $mime->decoded('Subject'), 'the raw source reads back with the kit reader');
        }
        self::assertStringContainsString("caf\u{e9} two", (new RawMimeReader())->read((string) $this->bySubject($stored, 'Zweite Nachricht')->rawMime)->text);

        $this->inspect(static function (ImapConnectionInterface $connection): void {
            self::assertSame(0, $connection->examine('INBOX')->exists, 'every message left the inbox');
            self::assertSame(3, $connection->examine('Processed')->exists, 'the processed folder was created and holds them');
        });

        // A second sweep and a redelivered fetch find nothing to read or move.
        $this->bus->messages[] = new SyncMailboxFolder('mbx-gm', 'inbox');
        $this->bus->messages[] = new FetchMailboxMessage('mbx-gm', 'inbox', $stored[0]->id->value);
        self::assertSame([], $this->drain());
        self::assertCount(3, $this->ports->stored);
        $this->inspect(static function (ImapConnectionInterface $connection): void {
            self::assertSame(3, $connection->examine('Processed')->exists, 'nothing moved twice');
        });
        foreach ($this->log->records as $record) {
            self::assertStringNotContainsString(self::PASSWORD, json_encode($record, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('hello one', json_encode($record, JSON_THROW_ON_ERROR));
        }
    }

    private function account(string $password = self::PASSWORD, string $folder = 'INBOX'): ImapAccount
    {
        return ImapAccount::withPassword($this->host, 3993, ImapEncryption::Ssl, self::USER, $password, $folder, 'Processed');
    }

    /**
     * @param list<SyncedMessage> $stored
     */
    private function bySubject(array $stored, string $subject): SyncedMessage
    {
        foreach ($stored as $message) {
            if ($message->subject === $subject) {
                return $message;
            }
        }
        self::fail('No message ' . $subject);
    }

    /**
     * @param callable(ImapConnectionInterface): void $check
     */
    private function inspect(callable $check): void
    {
        $connection = (new WebklexImapConnector())->connect(new ImapEndpoint($this->host, $this->address, 3993, ImapEncryption::Ssl), self::USER, self::PASSWORD, ImapAuthMode::Password);

        try {
            $check($connection);
        } finally {
            $connection->close();
        }
    }

    /**
     * Delivers one message through GreenMail's SMTP port (a plain dialog, test server only).
     */
    private function send(string $subject, string $body): void
    {
        $smtp = stream_socket_client(sprintf('tcp://%s:3025', $this->address), $errno, $error, 5);
        self::assertTrue(is_resource($smtp), (string) $error);
        $lines = [
            'EHLO tests.example',
            'MAIL FROM:<pedro@example.org>',
            'RCPT TO:<' . self::USER . '>',
            'DATA',
            "From: Pedro <pedro@example.org>\r\nTo: " . self::USER . "\r\nSubject: {$subject}\r\nMIME-Version: 1.0\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n{$body}\r\n.",
            'QUIT',
        ];
        fgets($smtp);
        foreach ($lines as $line) {
            fwrite($smtp, $line . "\r\n");
            do {
                $answer = (string) fgets($smtp);
            } while (isset($answer[3]) && $answer[3] === '-');
            self::assertMatchesRegularExpression('/^[23]\d\d/', $answer, 'SMTP answer to ' . $line);
        }
        fclose($smtp);
    }

    /**
     * Empties GreenMail (its REST API resets the mailboxes and the folders) and waits until it serves again.
     */
    private function reset(): void
    {
        $post = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 10, 'ignore_errors' => true]]);
        file_get_contents(sprintf('http://%s:8080/api/service/reset', $this->address), false, $post);
        for ($i = 0; $i < 50; ++$i) {
            $ready = @file_get_contents(sprintf('http://%s:8080/api/service/readiness', $this->address), false, stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]]));
            if (is_string($ready) && str_contains($ready, 'running')) {
                return;
            }
            usleep(200_000); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (a CLI test waiting for its server)
        }
        self::fail('GreenMail did not come back after its reset.');
    }

    /**
     * Runs the queued Messenger messages through the handler.
     *
     * @return list<Throwable>
     */
    private function drain(): array
    {
        $failures = [];
        for ($i = 0; $i < 100 && $this->bus->messages !== []; ++$i) {
            $message = array_shift($this->bus->messages);
            array_shift($this->bus->stamps);

            try {
                match (true) {
                    $message instanceof SyncMailboxFolder   => $this->handler->sync($message),
                    $message instanceof FetchMailboxMessage => $this->handler->fetch($message),
                    default                                 => null,
                };
            } catch (Throwable $failure) {
                $failures[] = $failure;
            }
        }

        return $failures;
    }
}
