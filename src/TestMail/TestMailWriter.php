<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\TestMail;

use Nowo\MailKitBundle\Concurrency\StorageConflicts;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Throwable;

use function is_resource;
use function mb_check_encoding;
use function mb_strlen;
use function preg_match;
use function rewind;
use function stream_get_contents;
use function strlen;
use function trim;

/**
 * Asks the host's {@see TestMailComposerInterface} for the test e-mail and copies its content, and nothing else, onto a new
 * message (2.19.0): an allow-list, so no header of the host can add a recipient or change the route. Stateless.
 *
 * @internal
 */
final readonly class TestMailWriter
{
    /**
     * @param BodyRendererInterface|null $renderer renders a `TemplatedEmail` (null: no Twig mailer integration)
     */
    public function __construct(
        private TestMailComposerInterface $composer,
        private ?BodyRendererInterface $renderer = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * The host's content with MailKit's sender and recipient, or null when MailKit's own text must go out.
     *
     * @param TestMailComposerInterface::CHANNEL_* $channel
     *
     * @throws Throwable a storage lock conflict of the host's service
     */
    public function write(string $channel, string $transportLabel, Address $from, Address $to, ?string $locale): ?Email
    {
        $reason  = 'exception';
        $failure = null;

        try {
            $mail = clone $this->composer->compose($channel, $transportLabel, $from, $to, $locale);
            $this->renderer?->render($mail);
            $subject = (string) $mail->getSubject();
            $text    = $this->body($mail->getTextBody());
            $html    = $this->body($mail->getHtmlBody());
            $refusal = $this->refusal($subject, $text, $html);
            if ($refusal === null) {
                $reason  = 'not_renderable';
                $refusal = $this->attachmentRefusal($mail);
            }
            if ($refusal === null) {
                $email = (new Email())->from($from)->to($to)->subject($subject);
                if ($text !== '') {
                    $email->text($text, $mail->getTextCharset() ?? 'utf-8');
                }
                if ($html !== '') {
                    $email->html($html, $mail->getHtmlCharset() ?? 'utf-8');
                }
                foreach ($mail->getAttachments() as $part) {
                    $email->addPart($part);
                }
                // A missing file or a wrong charset only fails here; in the transport it would look like a failed delivery.
                (clone $email)->toString();

                return $email;
            }
            $reason = $refusal;
        } catch (Throwable $failure) {
            if (StorageConflicts::isConflict($failure)) {
                throw $failure;
            }
        }
        $this->logger?->warning('Test e-mail composer failed; the default text was sent.', ['bundle' => 'NowoMailKitBundle', 'channel' => $channel, 'reason' => $reason, 'error' => $failure instanceof Throwable ? $failure::class : null]);

        return null;
    }

    /**
     * Why the content cannot be sent, or null.
     */
    private function refusal(string $subject, string $text, string $html): ?string
    {
        if (!mb_check_encoding($subject, 'UTF-8') || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $subject) === 1) {
            return 'invalid_subject';
        }
        if (trim($subject) === '' || (trim($text) === '' && trim($html) === '')) {
            return 'empty';
        }
        if (mb_strlen($subject, 'UTF-8') > TestMailComposerInterface::MAX_SUBJECT || strlen($text) > TestMailComposerInterface::MAX_BODY_BYTES || strlen($html) > TestMailComposerInterface::MAX_BODY_BYTES) {
            return 'too_long';
        }

        return null;
    }

    /**
     * Why the attachments cannot be sent, or null. Each is read twice, as the check and the transport read it again: a stream
     * that cannot be rewound has nothing left the second time and would be sent empty.
     */
    private function attachmentRefusal(Email $mail): ?string
    {
        $left = TestMailComposerInterface::MAX_ATTACHMENT_BYTES;
        foreach ($mail->getAttachments() as $part) {
            $bytes = $this->encodedSize($part, $left);
            if ($bytes > $left) {
                return 'too_long';
            }
            if ($this->encodedSize($part, $left) !== $bytes) {
                return 'not_rewindable';
            }
            $left -= $bytes;
        }

        return null;
    }

    /**
     * Bytes of a part as encoded in the message, read in pieces and not beyond the limit, so a large file never fills the
     * memory. A part within the limit is read to its end: Symfony then takes its base64 filter off the stream.
     */
    private function encodedSize(DataPart $part, int $limit): int
    {
        $bytes = 0;
        foreach ($part->bodyToIterable() as $piece) {
            $bytes += strlen((string) $piece);
            if ($bytes > $limit) {
                break;
            }
        }

        return $bytes;
    }

    /**
     * A body as a string, read one byte past the limit at most when it is a stream.
     *
     * @param resource|string|null $body
     */
    private function body(mixed $body): string
    {
        if (!is_resource($body)) {
            return (string) $body;
        }
        rewind($body);

        return (string) stream_get_contents($body, TestMailComposerInterface::MAX_BODY_BYTES + 1);
    }
}
