<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Mime;

use Nowo\MailKitBundle\Mailbox\Address\MailboxParser;

use function explode;
use function in_array;
use function preg_replace;
use function rtrim;
use function str_ends_with;
use function str_replace;
use function strlen;
use function strtolower;
use function trim;

/**
 * Mail no person wrote (2.14.0, MK-RAW-MIME): never answer it, never turn it into a comment or a ticket.
 *
 * - an auto-reply (`Auto-Submitted` other than `no`, RFC 3834; `X-Autoreply`, `X-Autorespond`, `X-Autoresponder`);
 * - bulk or list mail (`Precedence: bulk | list | junk | auto_reply`, `List-Id`, `List-Unsubscribe`);
 * - a bounce (a null return path `<>`, from the envelope or a `Return-Path` field);
 * - the host's own mail coming back ({@see LoopMarker}): its marker header, a Message-ID at its domain, or a From
 *   address at that domain.
 *
 * Replies keep working: a person's reply names the notification in `In-Reply-To` / `References`, never in its own
 * Message-ID, and the mail client does not copy the notification's headers. Stateless.
 */
final class LoopDetector
{
    private const BULK_PRECEDENCE = ['bulk', 'list', 'junk', 'auto_reply'];

    /**
     * The first reason the message is automated, or null when a person may have written it.
     *
     * @param list<array{0: string, 1: string}> $headers name / value pairs (any case), e.g. {@see RawMimeMessage::$headers}
     * @param string|null $returnPath the envelope sender ('' or `<>` = the null path; null = unknown)
     * @param string $from the From mailbox ('' when unknown; see {@see MailboxParser::fromHeaders()})
     * @param LoopMarker|null $marker how your own mail is recognised (null = no own-mail rules)
     */
    public function detect(array $headers, ?string $returnPath = null, string $from = '', ?LoopMarker $marker = null): ?LoopReason
    {
        if ($returnPath !== null && trim($returnPath, " \t<>") === '') {
            return LoopReason::NullReturnPath;
        }
        $domain = $marker instanceof LoopMarker ? $marker->domain : '';
        $header = $marker instanceof LoopMarker ? $marker->header : '';
        if ($domain !== '' && $from !== '' && MailboxParser::domainOf($from) === $domain) {
            return LoopReason::OwnDomainSender;
        }
        foreach ($headers as [$name, $value]) {
            $name   = strtolower(trim($name));
            $value  = strtolower(trim($value));
            $token  = $name === 'auto-submitted' || $name === 'precedence' ? self::token($value) : $value;
            $reason = match (true) {
                $name === 'auto-submitted'                                                                      => $token !== '' && $token !== 'no' ? LoopReason::AutoSubmitted : null,
                in_array($name, ['x-autoreply', 'x-autorespond', 'x-autoresponder'], true)                      => LoopReason::AutoReplyHeader,
                $name === 'list-id' || $name === 'list-unsubscribe'                                             => LoopReason::ListHeader,
                $name === 'precedence'                                                                          => in_array($token, self::BULK_PRECEDENCE, true) ? LoopReason::BulkPrecedence : null,
                $name === 'return-path'                                                                         => str_replace([' ', "\t"], '', $value) === '<>' ? LoopReason::NullReturnPath : null,
                $header !== '' && $name === $header                                                             => LoopReason::OwnMarker,
                $domain !== '' && $name === 'message-id' && str_ends_with(rtrim($value, " \t>"), '@' . $domain) => LoopReason::OwnMessageId,
                default                                                                                         => null,
            };
            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * The first token of a structured value: RFC 5322 comments removed (nested included), parameters after `;` and
     * anything after white space dropped (`no (by a person)` is `no`, `bulk; x` is `bulk`).
     */
    private static function token(string $value): string
    {
        $out    = '';
        $depth  = 0;
        $length = strlen($value);
        for ($i = 0; $i < $length; ++$i) {
            $char = $value[$i];
            if ($char === '\\' && $depth > 0) {
                ++$i;
            } elseif ($char === '(') {
                ++$depth;
                $out .= ' ';
            } elseif ($char === ')' && $depth > 0) {
                --$depth;
            } elseif ($depth === 0) {
                $out .= $char;
            }
        }

        return (string) preg_replace('/[\s;].*$/sD', '', trim(explode(';', $out, 2)[0]));
    }

    /**
     * True when {@see self::detect()} finds a reason.
     *
     * @param list<array{0: string, 1: string}> $headers name / value pairs (any case)
     */
    public function isAutomated(array $headers, ?string $returnPath = null, string $from = '', ?LoopMarker $marker = null): bool
    {
        return $this->detect($headers, $returnPath, $from, $marker) instanceof LoopReason;
    }
}
