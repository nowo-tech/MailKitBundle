<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\TestMail;

use Nowo\MailKitBundle\Concurrency\StorageConflicts;
use Nowo\MailKitBundle\Dsn\RuntimeDsn;
use Nowo\MailKitBundle\Log\ErrorScrubber;
use Nowo\MailKitBundle\Mailer\DeliveryFailedException;
use Nowo\MailKitBundle\Mailer\MailHeaders;
use Nowo\MailKitBundle\Mailer\RuntimeTransport;
use Nowo\MailKitBundle\NowoMailKitBundle;
use Nowo\MailKitBundle\Sender\SenderAddress;
use Nowo\MailKitBundle\Sender\SenderIdentityProviderInterface;
use Nowo\MailKitBundle\Sender\SenderPolicy;
use Nowo\MailKitBundle\Settings\MailSettings;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use function filter_var;
use function htmlspecialchars;
use function is_string;
use function method_exists;
use function nl2br;
use function trim;

use const ENT_HTML5;
use const ENT_QUOTES;
use const FILTER_VALIDATE_EMAIL;

/**
 * Sends the test e-mail of the settings actions and the CLI, synchronously (never queued: the operator wants the
 * transport answer now) through the {@see RuntimeTransport} — the current runtime DSN (or framework transport) for
 * the mailer test, the stored Resend key for the Resend test. Tagged `mail_kit_test` in the sent-mail log.
 *
 * Recipient: the explicit address, else `mailer.test_recipient`, else the e-mail of the user (a `getEmail()`
 * method, or an identifier that is an address).
 *
 * Sender of the mailer test: the host {@see SenderIdentityProviderInterface} when `mailer.sender_provider` is set (the same
 * sender as real mail, 1.6), else the `mailer` settings. Without Instance Settings `$settings` is null: no stored
 * test recipient and no Resend test.
 *
 * 2.19.0: with `mailer.test_composer` the host writes the content ({@see TestMailWriter}); the sender, recipient, tag and
 * transport stay MailKit's, and its own text goes out when the host's service fails.
 */
final readonly class TestMailSender
{
    /** Log tag of the test e-mails. */
    public const TAG = 'mail_kit_test';

    /**
     * @param MailSettings|null $settings the `mailer` settings; null without Instance Settings (host providers)
     * @param bool $requirePublicDomain `sender.require_public_domain`
     * @param SenderIdentityProviderInterface|null $senderProvider host sender port (`mailer.sender_provider`); wins over the settings
     * @param TestMailWriter|null $writer the host's content (`mailer.test_composer`, 2.19.0); null = MailKit's text
     */
    public function __construct(
        private RuntimeTransport $transport,
        private ?MailSettings $settings,
        private ?TranslatorInterface $translator = null,
        private bool $requirePublicDomain = true,
        private ?LoggerInterface $logger = null,
        private ?SenderIdentityProviderInterface $senderProvider = null,
        private ?TestMailWriter $writer = null,
    ) {
    }

    /**
     * Test of the current mailer configuration.
     *
     * @param string|null $locale locale of the page, for the host's composer (2.19.0)
     */
    public function sendMailer(?string $to = null, ?object $user = null, ?string $locale = null): TestMailResult
    {
        // The host sender port when one is wired (same sender as real mail), else the `mailer` settings.
        $from = $this->senderProvider instanceof SenderIdentityProviderInterface
            ? SenderPolicy::toMime($this->senderProvider, $this->senderProvider->defaultFrom(), 'from', $this->logger)
            : $this->settings?->from();

        return $this->send(TestMailComposerInterface::CHANNEL_MAILER, $from, $to, $user, $locale);
    }

    /**
     * Test of the stored Resend key (also while another provider is selected).
     *
     * @param string|null $locale locale of the page, for the host's composer (2.19.0)
     */
    public function sendResend(?string $to = null, ?object $user = null, ?string $locale = null): TestMailResult
    {
        if (!$this->settings instanceof MailSettings || $this->settings->resendApiKey() === null) {
            return new TestMailResult(TestMailOutcome::NotConfigured);
        }

        return $this->send(TestMailComposerInterface::CHANNEL_RESEND, $this->settings->resendFrom(), $to, $user, $locale);
    }

    /**
     * Recipient of a test e-mail, or null.
     */
    public function recipient(?string $to, ?object $user): ?string
    {
        foreach ([$to, $this->settings?->testRecipient(), $this->userEmail($user)] as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '') {
                return filter_var($candidate, FILTER_VALIDATE_EMAIL) === false ? null : $candidate;
            }
        }

        return null;
    }

    /**
     * @param TestMailComposerInterface::CHANNEL_* $channel
     */
    private function send(string $channel, ?Address $from, ?string $to, ?object $user, ?string $locale): TestMailResult
    {
        $recipient = $this->recipient($to, $user);
        if ($recipient === null) {
            return new TestMailResult(TestMailOutcome::NoRecipient);
        }
        if (!$from instanceof Address) {
            return new TestMailResult(TestMailOutcome::NoSender, $recipient);
        }
        if ($this->requirePublicDomain && !SenderAddress::isDeliverable($from->getAddress())) {
            return new TestMailResult(TestMailOutcome::InvalidSender, $recipient);
        }

        $resend = $channel === TestMailComposerInterface::CHANNEL_RESEND ? $this->settings?->resendDsn() : null;
        $label  = $resend instanceof RuntimeDsn ? $resend->label() : $this->transport->currentLabel();
        $email  = $this->writer?->write($channel, $label, $from, new Address($recipient), $locale) ?? $this->defaultEmail($label, $from, $recipient);
        MailHeaders::tag($email, self::TAG);

        try {
            $resend instanceof RuntimeDsn ? $this->transport->sendVia($resend, $email) : $this->transport->send($email);
        } catch (Throwable $exception) {
            // 1.13 (REQ-RUNTIME-003 rule 6): a storage lock conflict before the send is not a delivery failure; it
            // reaches MailKitConflictListener (409 + X-Conflict-Code on the admin action).
            if (StorageConflicts::isConflict($exception)) {
                throw $exception;
            }
            $this->logger?->warning('Test e-mail failed.', ['bundle' => 'NowoMailKitBundle', 'channel' => $channel, 'transport' => $label, 'error' => $exception::class]);

            return new TestMailResult(TestMailOutcome::Failed, $recipient, $exception instanceof DeliveryFailedException ? $exception->getMessage() : ErrorScrubber::scrub($exception->getMessage()));
        }

        $this->logger?->info('Test e-mail sent.', ['bundle' => 'NowoMailKitBundle', 'channel' => $channel, 'transport' => $label]);

        return new TestMailResult(TestMailOutcome::Sent, $recipient);
    }

    /**
     * MailKit's own test e-mail.
     */
    private function defaultEmail(string $label, Address $from, string $recipient): Email
    {
        $text = $this->trans('test_email.body', ['%transport%' => $label, '%from%' => $from->getAddress()]);

        return (new Email())
            ->from($from)
            ->to($recipient)
            ->subject($this->trans('test_email.subject'))
            ->text($text)
            ->html('<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_HTML5)) . '</p>');
    }

    private function userEmail(?object $user): ?string
    {
        if ($user !== null && method_exists($user, 'getEmail')) {
            $email = $user->getEmail();
            if (is_string($email)) {
                return $email;
            }
        }
        if ($user !== null && method_exists($user, 'getUserIdentifier')) {
            $identifier = $user->getUserIdentifier();
            if (is_string($identifier) && filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false) {
                return $identifier;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator?->trans($key, $parameters, NowoMailKitBundle::TRANSLATION_DOMAIN) ?? $key;
    }
}
