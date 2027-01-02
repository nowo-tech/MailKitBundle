<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\TestMail;

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Host port (2.19.0, option `nowo_mail_kit.mailer.test_composer`): writes the test e-mail of the settings actions and of
 * `nowo:mail-kit:send-test`. Without it MailKit sends its own text.
 *
 * MailKit takes only the content of the returned e-mail: the subject, the text and HTML bodies, and the inline images and
 * attachments. It sets the sender, the recipient, the log tag and the transport itself, so any other header (`To`, `Cc`,
 * `Bcc`, `Resent-*`, `Reply-To`, `X-Transport`…) has no effect. A `TemplatedEmail` is rendered.
 *
 * When it throws, or its content is not valid (empty, a subject of more than one line or {@see MAX_SUBJECT} characters, a
 * body over {@see MAX_BODY_BYTES}, attachments over {@see MAX_ATTACHMENT_BYTES}), MailKit's own text goes out with a warning
 * in the log. A storage lock conflict is passed on. The message is read more than once, so an attachment given as a stream
 * must be rewindable; one that is not (a pipe, a socket) is refused too. Keep no state between calls: the service lives as long as the worker.
 */
interface TestMailComposerInterface
{
    /** Test of the current mailer configuration. */
    public const CHANNEL_MAILER = 'mailer';

    /** Test of the stored Resend key. */
    public const CHANNEL_RESEND = 'resend';

    /** Longest subject, in characters. */
    public const MAX_SUBJECT = 998;

    /** Longest text or HTML body, in bytes. */
    public const MAX_BODY_BYTES = 262_144;

    /** All inline images and attachments together, in bytes as encoded in the message (base64: a third more than the files). */
    public const MAX_ATTACHMENT_BYTES = 5_242_880;

    /**
     * The test e-mail. The addresses are for the text only (the language of the recipient, for example).
     *
     * @param self::CHANNEL_* $channel
     * @param string $transportLabel `scheme://host[:port]`, or `default` for the framework transport; never a credential
     * @param string|null $locale locale of the page that sends it; null from the command
     */
    public function compose(string $channel, string $transportLabel, Address $from, Address $to, ?string $locale): Email;
}
