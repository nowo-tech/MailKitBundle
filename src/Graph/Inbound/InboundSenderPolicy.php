<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound;

/**
 * The host-side combination of the DMARC verdict and the internal-sender verdict (2.15.0), stateless.
 *
 * - DMARC {@see SenderVerdict::Pass}: accepted.
 * - DMARC {@see SenderVerdict::Fail}: refused; an internal verdict never rescues a fail.
 * - DMARC {@see SenderVerdict::None}: accepted only when the host turned the internal route on (`$acceptInternal`) and
 *   the message is internal.
 *
 * Internal never upgrades to, nor counts as, a DMARC pass: log and count it as `internal`, never as `dmarc_pass`.
 * Intra-tenant mail carries `dmarc=none` (probe P-1): `requireDmarc` never gates the internal route, and internal
 * mail must never be expected to pass DMARC — that is why the internal route is separate.
 */
final class InboundSenderPolicy
{
    /**
     * Whether the sender is accepted.
     *
     * @param SenderVerdict $dmarc the DMARC verdict ({@see AuthenticationResults::fromTrusted()}, `requireDmarc` as the
     *                             host sets it)
     * @param InternalSenderResult $internal the internal-sender verdict ({@see GraphInboundMessage::$internalSender})
     * @param bool $acceptInternal the host accepts the internal route
     */
    public static function accepts(SenderVerdict $dmarc, InternalSenderResult $internal, bool $acceptInternal): bool
    {
        return match ($dmarc) {
            SenderVerdict::Pass => true,
            SenderVerdict::Fail => false,
            SenderVerdict::None => $acceptInternal && $internal->isInternal(),
        };
    }
}
