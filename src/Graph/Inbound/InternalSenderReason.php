<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound;

/**
 * Why the internal-sender verdict is {@see InternalSenderVerdict::None} (2.15.0). Stable string values for logs and
 * metrics; no message data ever goes in here.
 */
enum InternalSenderReason: string
{
    /** The message was not built by {@see GraphInboundProcessor} (raw MIME, IMAP, webhook, host-built). */
    case NotEvaluated = 'not_evaluated';

    /** `graph.inbound.internal_sender.enabled` is false. */
    case Disabled = 'disabled';

    /** The message was over the size limit: no headers were read. */
    case Oversized = 'oversized';

    /**
     * The item shows no evidence of transport delivery (2.15.0, audit ZPQ-1): `isDraft` not false, `sentDateTime` or
     * `receivedDateTime` missing, unreadable or not a real calendar date-time (2.15.1), sent more than 5 minutes after
     * it was received, or an `internetMessageId` that is not `<local@domain>`. A filter against drafts and
     * client-created items, not proof: anyone who can write to the mailbox can set these properties. It fails closed,
     * so real internal mail can land here too: a submitting client whose clock is more than 5 minutes fast, or a
     * device (an SMTP AUTH scanner, a printer) that writes a Message-ID without `<>` or with white space.
     */
    case NotDelivered = 'not_delivered';

    /** No `X-MS-Exchange-Organization-AuthAs` header. */
    case StampMissing = 'stamp_missing';

    /** `AuthAs`, `AuthSource` or `MessageDirectionality` appears more than once. */
    case StampAmbiguous = 'stamp_ambiguous';

    /** `AuthAs` is Anonymous, Partner, External or anything other than Internal. */
    case StampNotInternal = 'stamp_not_internal';

    /** `MessageDirectionality` is missing or not Originating (with `require_originating`). */
    case NotOriginating = 'not_originating';

    /**
     * `AuthSource` is missing, not a host name, or not under a configured suffix. A sanity check only, never proof:
     * external and cross-tenant mail carries a `.prod.outlook.com` AuthSource too (probes P-2, P-4).
     */
    case AuthSourceUntrusted = 'auth_source_untrusted';

    /** `AuthMechanism` is missing or not in `auth_mechanisms` (only when that list is set). */
    case AuthMechanismRefused = 'auth_mechanism_refused';

    /**
     * The message was resubmitted or flagged on the way (audit ZPQ-2): `X-MS-Exchange-Inbox-Rules-Loop`,
     * `X-MS-Exchange-Generated-Message-Source`, `Resent-From`, `Resent-Sender`, `Resent-Date` (2.15.1) or
     * `X-MS-Exchange-Organization-AutoForwarded` is present, or an `Authentication-Results` header holds `dmarc=fail`
     * or `compauth=fail`.
     */
    case Resubmitted = 'resubmitted';

    /** No From address, not exactly one `@`, or its domain is not an ASCII LDH name. */
    case FromInvalid = 'from_invalid';

    /** The From domain is not one of the tenant's accepted domains (exact match only). */
    case FromDomainNotAccepted = 'from_domain_not_accepted';

    /** The Sender differs from the From and its domain is not one of the tenant's accepted domains. */
    case SenderDomainNotAccepted = 'sender_domain_not_accepted';

    /** The accepted-domain list is missing or expired and could not be refreshed (fail closed). */
    case DomainsUnavailable = 'domains_unavailable';
}
