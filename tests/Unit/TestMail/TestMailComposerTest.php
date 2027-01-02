<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\TestMail;

use Closure;
use Doctrine\DBAL\Exception\DeadlockException;
use Nowo\MailKitBundle\Dsn\DsnHostGuard;
use Nowo\MailKitBundle\Dsn\MailerDsnValidator;
use Nowo\MailKitBundle\Mailer\RuntimeTransport;
use Nowo\MailKitBundle\Sender\SenderPolicy;
use Nowo\MailKitBundle\Settings\MailSettings;
use Nowo\MailKitBundle\TestMail\TestMailComposerInterface;
use Nowo\MailKitBundle\TestMail\TestMailOutcome;
use Nowo\MailKitBundle\TestMail\TestMailSender;
use Nowo\MailKitBundle\TestMail\TestMailWriter;
use Nowo\MailKitBundle\Tests\Support\FakeSettings;
use Nowo\MailKitBundle\Tests\Support\HostTestMailComposer;
use Nowo\MailKitBundle\Tests\Support\MemoryMailStore;
use Nowo\MailKitBundle\Tests\Support\MemoryTransport;
use Nowo\MailKitBundle\Tests\Support\MemoryTransportFactory;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use Nowo\MailKitBundle\Tests\Support\StaticDsnProvider;
use Nowo\MailKitBundle\Tests\Support\StorageFailures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\TextPart;
use Symfony\Component\Mime\RawMessage;

use function array_map;
use function count;
use function fclose;
use function fopen;
use function fwrite;
use function intdiv;
use function json_encode;
use function str_repeat;
use function stream_socket_pair;

use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;

/**
 * 2.19.0: the host writes the content of the test e-mail; the sender, the recipient, the tag and the transport stay
 * MailKit's, and MailKit's own text goes out when the host's service fails.
 */
final class TestMailComposerTest extends TestCase
{
    private MemoryMailStore $store;

    private RecordingLogger $logger;

    private HostTestMailComposer $composer;

    protected function setUp(): void
    {
        $this->store    = new MemoryMailStore();
        $this->logger   = new RecordingLogger();
        $this->composer = new HostTestMailComposer();
    }

    public function testTheHostsContentIsSentAndNothingElseOfItsMessage(): void
    {
        $this->composer->answer = static function (): Email {
            $email = (new Email())
                ->from('attacker@example.net')->sender('attacker@example.net')->returnPath('attacker@example.net')->replyTo('attacker@example.net')
                ->to('other@example.net')->cc('cc@example.net')->bcc('bcc@example.net')
                ->subject('Prueba de correo · ✓')
                ->text('Texto', 'iso-8859-1')
                ->html('<p>Texto <img src="cid:logo"></p>')
                ->addPart((new DataPart('png', 'logo', 'image/png'))->asInline())
                ->attach('adjunto', 'nota.txt', 'text/plain');
            $email->getHeaders()->addTextHeader('X-Transport', 'other')->addTextHeader('Resent-To', 'other@example.net');

            return $email;
        };

        self::assertSame(TestMailOutcome::Sent, $this->sender()->sendMailer('qa@example.com', null, 'es')->outcome);
        self::assertSame([['channel' => 'mailer', 'label' => 'default', 'from' => 'noreply@example.com', 'to' => 'qa@example.com', 'locale' => 'es']], $this->composer->calls);

        $sent  = $this->store->sentVia('fallback')[0];
        $email = $sent->getOriginalMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame(['Prueba de correo · ✓', 'Texto', 'iso-8859-1', '<p>Texto <img src="cid:logo"></p>', 'utf-8'], [$email->getSubject(), $email->getTextBody(), $email->getTextCharset(), $email->getHtmlBody(), $email->getHtmlCharset()]);
        self::assertSame(['logo', 'nota.txt'], array_map(static fn (DataPart $part): ?string => $part->getFilename(), $email->getAttachments()));
        self::assertSame(['qa@example.com'], array_map(static fn (Address $address): string => $address->getAddress(), $sent->getEnvelope()->getRecipients()));
        self::assertSame('noreply@example.com', $sent->getEnvelope()->getSender()->getAddress());
        self::assertStringNotContainsString('attacker@', $sent->toString());
        self::assertStringNotContainsString('other@', $sent->toString());
        self::assertFalse($email->getHeaders()->has('X-Transport'));
        self::assertSame([[], []], [$email->getCc(), $email->getBcc()]);
        self::assertFalse($this->logger->has('composer failed'));
    }

    public function testAStreamBodyAndATextOnlyOrHtmlOnlyMail(): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        fwrite($stream, 'From a stream');
        foreach ([(new Email())->subject('S')->text($stream), (new Email())->subject('S')->html('<p>Only</p>')] as $mail) {
            $this->composer->answer = static fn (): Email => $mail;
            self::assertTrue($this->sender()->sendMailer('qa@example.com')->isSent());
        }
        [$text, $html] = array_map(static fn (SentMessage $message): RawMessage => $message->getOriginalMessage(), $this->store->sentVia('fallback'));
        self::assertInstanceOf(Email::class, $text);
        self::assertInstanceOf(Email::class, $html);
        self::assertSame(['From a stream', null], [$text->getTextBody(), $text->getHtmlBody()]);
        self::assertSame([null, '<p>Only</p>'], [$html->getTextBody(), $html->getHtmlBody()]);
    }

    public function testATemplateIsRenderedOnACopy(): void
    {
        $renderer = new class implements BodyRendererInterface {
            public function render(Message $message): void
            {
                if ($message instanceof Email) {
                    $message->html('<p>rendered</p>');
                }
            }
        };
        $mail                   = (new Email())->subject('S');
        $this->composer->answer = static fn (): Email => $mail;

        self::assertTrue($this->sender($renderer)->sendMailer('qa@example.com')->isSent());
        $email = $this->store->sentVia('fallback')[0]->getOriginalMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('<p>rendered</p>', $email->getHtmlBody());
        self::assertNull($mail->getHtmlBody(), 'the message of the host is not changed');
    }

    /**
     * @return iterable<string, array{0: Closure(): Email, 1: string, 2: class-string|null}>
     */
    public static function refusedAnswers(): iterable
    {
        yield 'the service throws' => [static fn (): Email => throw new RuntimeException('qa@example.com detail'), 'exception', RuntimeException::class];
        yield 'no subject' => [static fn (): Email => (new Email())->text('x'), 'empty', null];
        yield 'a blank subject' => [static fn (): Email => (new Email())->subject('  ')->text('x'), 'empty', null];
        yield 'no body' => [static fn (): Email => (new Email())->subject('S'), 'empty', null];
        yield 'blank bodies' => [static fn (): Email => (new Email())->subject('S')->text(" \n")->html(' '), 'empty', null];
        yield 'a subject of two lines' => [static fn (): Email => (new Email())->subject("S\r\nBcc: x@example.net")->text('x'), 'invalid_subject', null];
        yield 'a Unicode line separator' => [static fn (): Email => (new Email())->subject("S\u{2028}T")->text('x'), 'invalid_subject', null];
        yield 'a subject that is not UTF-8' => [static fn (): Email => (new Email())->subject("S\xff")->text('x'), 'invalid_subject', null];
        yield 'a long subject' => [static fn (): Email => (new Email())->subject(str_repeat('ñ', TestMailComposerInterface::MAX_SUBJECT + 1))->text('x'), 'too_long', null];
        yield 'a long text' => [static fn (): Email => (new Email())->subject('S')->text(str_repeat('x', TestMailComposerInterface::MAX_BODY_BYTES + 1)), 'too_long', null];
        yield 'a long HTML body' => [static fn (): Email => (new Email())->subject('S')->html(str_repeat('x', TestMailComposerInterface::MAX_BODY_BYTES + 1)), 'too_long', null];
        yield 'a large attachment' => [static fn (): Email => (new Email())->subject('S')->text('x')->attach(str_repeat('x', TestMailComposerInterface::MAX_ATTACHMENT_BYTES), 'big.bin'), 'too_long', null];
        yield 'attachments that are too large together, one of them a stream' => [static function (): Email {
            $stream = fopen('php://memory', 'w+');
            self::assertIsResource($stream);
            fwrite($stream, str_repeat('x', intdiv(TestMailComposerInterface::MAX_ATTACHMENT_BYTES, 2)));

            return (new Email())->subject('S')->text('x')
                ->attach(str_repeat('x', intdiv(TestMailComposerInterface::MAX_ATTACHMENT_BYTES, 2)), 'one.bin')
                ->addPart((new DataPart($stream, 'two', 'image/png'))->asInline());
        }, 'too_long', null];
    }

    public function testAnAttachmentStreamThatCannotBeRewoundIsRefusedInsteadOfSentEmpty(): void
    {
        foreach (['base64', '8bit'] as $encoding) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            self::assertIsArray($pair);
            [$reader, $writer] = $pair;
            fwrite($writer, 'content');
            fclose($writer);
            $this->logger->records  = [];
            $this->composer->answer = static fn (): Email => (new Email())->subject('S')->text('x')->addPart(new DataPart($reader, 'a.txt', 'text/plain', $encoding));

            self::assertSame(TestMailOutcome::Sent, $this->sender()->sendMailer('qa@example.com')->outcome);
            if ((new ReflectionClass(TextPart::class))->hasMethod('rewindBody')) {
                // Newer symfony/mime (8.1) copies such a stream on its first read: nothing is lost, the host's e-mail goes out.
                $sent = $this->store->sentVia('fallback');
                self::assertCount($encoding === 'base64' ? 1 : 2, $sent);
                $email = $sent[count($sent) - 1]->getOriginalMessage();
                self::assertInstanceOf(Email::class, $email);
                self::assertSame(['S', 'x', 'content'], [$email->getSubject(), $email->getTextBody(), $email->getAttachments()[0]->getBody()]);
                self::assertFalse($this->logger->has('composer failed'));

                continue;
            }
            $this->assertDefaultText();
            self::assertSame(['not_rewindable', null], [$this->logger->records[0]['context']['reason'], $this->logger->records[0]['context']['error']]);
        }
    }

    /**
     * @param Closure(): Email $answer
     * @param class-string|null $error
     */
    #[DataProvider('refusedAnswers')]
    public function testMailKitsOwnTextGoesOutWhenTheAnswerCannotBeUsed(Closure $answer, string $reason, ?string $error): void
    {
        $this->composer->answer = $answer;

        self::assertSame(TestMailOutcome::Sent, $this->sender()->sendMailer('qa@example.com')->outcome);
        $this->assertDefaultText();
        self::assertSame([
            'level'   => 'warning',
            'message' => 'Test e-mail composer failed; the default text was sent.',
            'context' => ['bundle' => 'NowoMailKitBundle', 'channel' => 'mailer', 'reason' => $reason, 'error' => $error],
        ], $this->logger->records[0]);
        self::assertCount(1, $this->logger->records);
    }

    public function testAnAttachmentThatCannotBeReadIsFoundBeforeTheTransport(): void
    {
        $this->composer->answer = static fn (): Email => (new Email())->subject('S')->text('x')->attachFromPath('/nowhere/missing.png', 'missing.png', 'image/png');

        self::assertSame(TestMailOutcome::Sent, $this->sender()->sendMailer('qa@example.com')->outcome);
        $this->assertDefaultText();
        self::assertSame('not_renderable', $this->logger->records[0]['context']['reason']);
        self::assertStringNotContainsString('missing.png', (string) json_encode($this->logger->records));
    }

    public function testAttachmentsWithinTheLimitAreSentWhole(): void
    {
        // The check reads a stream first; the message must still have all of it. 8bit: one byte in the message per byte.
        $content = str_repeat('x', TestMailComposerInterface::MAX_ATTACHMENT_BYTES - 6);
        $stream  = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        fwrite($stream, $content);
        $this->composer->answer = static fn (): Email => (new Email())->subject('S')->text('x')->addPart(new DataPart($stream, 'a.bin', 'application/octet-stream', '8bit'))->addPart(new DataPart('second', 'b.bin', 'application/octet-stream', '8bit'));

        self::assertTrue($this->sender()->sendMailer('qa@example.com')->isSent());
        self::assertSame([], $this->logger->records);
        $email = $this->store->sentVia('fallback')[0]->getOriginalMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertTrue($email->getAttachments()[0]->getBody() === $content);
        self::assertSame('second', $email->getAttachments()[1]->getBody());
    }

    public function testTheLimitsAreInclusive(): void
    {
        $this->composer->answer = static fn (): Email => (new Email())->subject(str_repeat('ñ', TestMailComposerInterface::MAX_SUBJECT))->text(str_repeat('x', TestMailComposerInterface::MAX_BODY_BYTES));

        self::assertTrue($this->sender()->sendMailer('qa@example.com')->isSent());
        self::assertSame([], $this->logger->records);
    }

    public function testAStorageLockConflictOfTheHostIsPassedOn(): void
    {
        $this->composer->answer = static fn (): Email => throw StorageFailures::deadlock();

        try {
            $this->sender()->sendMailer('qa@example.com');
            self::fail('The conflict must reach the caller.');
        } catch (DeadlockException) {
            self::assertSame([], $this->store->sent);
        }
    }

    public function testTheHostIsNotAskedWhenNothingCanBeSent(): void
    {
        self::assertSame(TestMailOutcome::NoRecipient, $this->sender()->sendMailer()->outcome);
        self::assertSame(TestMailOutcome::NotConfigured, $this->sender()->sendResend('qa@example.com')->outcome);
        self::assertSame([], $this->composer->calls);
    }

    public function testTheResendTestAsksForItsOwnChannel(): void
    {
        $sender = $this->sender(settings: new FakeSettings(['mailer.from' => 'noreply@example.com'], ['mailer.resend_api_key' => 're_REDACTED-TEST']), resend: true);
        // The scheme is not allowed in this test: the send fails after the content was written.
        self::assertSame(TestMailOutcome::Failed, $sender->sendResend('qa@example.com', null, 'fr')->outcome);
        self::assertCount(1, $this->composer->calls);
        self::assertSame([TestMailComposerInterface::CHANNEL_RESEND, 'fr'], [$this->composer->calls[0]['channel'], $this->composer->calls[0]['locale']]);
        self::assertStringNotContainsString('REDACTED', $this->composer->calls[0]['label']);
    }

    private function assertDefaultText(): void
    {
        $email = $this->store->sentVia('fallback')[0]->getOriginalMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame(['test_email.subject', 'test_email.body'], [$email->getSubject(), $email->getTextBody()]);
    }

    private function sender(?BodyRendererInterface $renderer = null, ?FakeSettings $settings = null, bool $resend = false): TestMailSender
    {
        $mail      = new MailSettings($settings ?? new FakeSettings(['mailer.from' => 'noreply@example.com']), $resend);
        $factory   = new Transport([new MemoryTransportFactory($this->store)]);
        $transport = new RuntimeTransport(new MemoryTransport('fallback', $this->store), new StaticDsnProvider(), new MailerDsnValidator(['memory'], new DsnHostGuard([], resolveDns: false), $factory), $factory, new SenderPolicy($mail));

        return new TestMailSender($transport, $mail, writer: new TestMailWriter($this->composer, $renderer, $this->logger));
    }
}
