<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound;

use DateTimeImmutable;
use Exception;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomains;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomainsProviderInterface;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomainsUnavailable;
use Psr\Log\LoggerInterface;
use Throwable;

use function count;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function str_ends_with;
use function strrpos;
use function strtolower;
use function substr;
use function substr_count;
use function trim;

/**
 * The internal-sender verdict of a Graph inbound message (2.15.0, spec 010). A private service: only
 * {@see GraphInboundProcessor} calls it, with the message resource it fetched itself from Graph with the profile's app
 * token, so no other path (raw MIME, IMAP, webhooks, host-built messages) can produce {@see InternalSenderVerdict::Internal}.
 *
 * Decision table, top to bottom, first matching row wins:
 *
 * 1. feature off: `disabled`; 2. oversized (no headers read): `oversized`;
 * 3. no delivery evidence (`isDraft` not false, `sentDateTime` / `receivedDateTime` missing, unreadable or not a real
 *    calendar date-time, sent more than 5 minutes after received, `internetMessageId` not `<local@domain>`):
 *    `not_delivered`;
 * 4. no `X-MS-Exchange-Organization-AuthAs`: `stamp_missing`;
 * 5. more than one `AuthAs`, `AuthSource` or `MessageDirectionality`: `stamp_ambiguous`;
 * 6. `AuthAs` other than `Internal`: `stamp_not_internal`;
 * 7. with `require_originating`, `MessageDirectionality` missing or not `Originating`: `not_originating`;
 * 8. `AuthSource` missing, not an LDH host name, or not under a configured suffix: `auth_source_untrusted`;
 * 9. with `auth_mechanisms`, `AuthMechanism` missing, repeated or not listed: `auth_mechanism_refused`;
 * 10. `X-MS-Exchange-Inbox-Rules-Loop`, `X-MS-Exchange-Generated-Message-Source`, `Resent-From`, `Resent-Sender`,
 *     `Resent-Date` or `X-MS-Exchange-Organization-AutoForwarded` present, or an `Authentication-Results` with
 *     `dmarc=fail` or `compauth=fail`: `resubmitted`;
 * 11. From missing, not exactly one `@`, or its domain not ASCII LDH: `from_invalid`;
 * 12. accepted domains unavailable: `domains_unavailable` (fail closed);
 * 13. From domain not in the list (exact match): `from_domain_not_accepted`;
 * 14. Sender present, different from the From, and its domain (row 11 applied) not in the list:
 *     `sender_domain_not_accepted`;
 * 15. otherwise: internal.
 *
 * From and Sender are the addresses already normalised into the {@see GraphInboundMessage} (`InboundAddress`), so
 * the checked address is the one the host reads (audit ZPQ-4). The delivery evidence (row 3) uses only properties a
 * move or a mark-read keeps (`isDraft`, `sentDateTime`, `receivedDateTime`, `internetMessageId`), never
 * `parentFolderId`, `lastModifiedDateTime`, `createdDateTime`, `isRead` or `changeKey`: a moved delivered message
 * stays internal, a moved created item stays `not_delivered`. It filters drafts and naive client-created items; it is
 * not proof, since whoever can write to the mailbox can set these properties (audit ZPQ-1: mailbox writers are inside
 * the trust boundary).
 *
 * The decision rests on `AuthAs: Internal` + `MessageDirectionality: Originating` and the exact accepted From / Sender
 * domains. The AuthSource suffix (row 7) is a sanity check only — external and cross-tenant mail carries a
 * `.prod.outlook.com` AuthSource too — and `AuthMechanism` is an optional pin (`04` was seen on internal mail of
 * Beacon's tenant, probe P-1). Internal mail carries `dmarc=none`: this verdict never depends on, nor yields, a DMARC
 * pass.
 *
 * Header names are compared case-insensitively with surrounding white space ignored, never by prefix (a copy with a
 * trailing space next to the real stamp is `stamp_ambiguous`); values are trimmed and compared case-insensitively as
 * whole tokens.
 * `X-MS-Exchange-CrossTenant-*`, `Authentication-Results-Original` (the sender tenant's own results, `dmarc=none`
 * like internal mail) and `X-EOPTenantAttributedMessage` (it names the receiving tenant) are never read. The accepted domains are fetched only after rows 1 – 11 pass,
 * so external mail never triggers a Graph call. Never throws: a failure of the provider is `domains_unavailable`.
 *
 * Stateless (FrankenPHP worker mode); logs carry the profile and the reason code only.
 *
 * @internal private service of the bundle; read the verdict from {@see GraphInboundMessage::$internalSender}
 */
final class InternalSenderEvaluator
{
    /** `X-MS-Exchange-Organization-AuthAs`, lower-cased. */
    public const AUTH_AS = 'x-ms-exchange-organization-authas';

    /** `X-MS-Exchange-Organization-AuthSource`, lower-cased. */
    public const AUTH_SOURCE = 'x-ms-exchange-organization-authsource';

    /** `X-MS-Exchange-Organization-AuthMechanism`, lower-cased. */
    public const AUTH_MECHANISM = 'x-ms-exchange-organization-authmechanism';

    /** `X-MS-Exchange-Organization-MessageDirectionality`, lower-cased. */
    public const DIRECTIONALITY = 'x-ms-exchange-organization-messagedirectionality';

    /** Headers whose presence marks a resubmitted (redirected, forwarded, resent, generated) message, lower-cased. */
    public const RESUBMISSION_HEADERS = ['x-ms-exchange-inbox-rules-loop', 'x-ms-exchange-generated-message-source', 'resent-from', 'resent-sender', 'resent-date', 'x-ms-exchange-organization-autoforwarded'];

    /** `Authentication-Results`, lower-cased (every one is read, only for a `dmarc=fail` / `compauth=fail`). */
    public const AUTHENTICATION_RESULTS = 'authentication-results';

    /** Most seconds `sentDateTime` may follow `receivedDateTime` (clock skew between transport servers). */
    public const SENT_AFTER_RECEIVED_SKEW = 300;

    /** The only headers read. */
    private const READ = [self::AUTH_AS, self::AUTH_SOURCE, self::AUTH_MECHANISM, self::DIRECTIONALITY, self::AUTHENTICATION_RESULTS, ...self::RESUBMISSION_HEADERS];

    /** A Graph UTC date-time (`2026-12-24T10:00:00Z`, optional fraction). */
    private const DATE_TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?Z\z/';

    /** An `internetMessageId` as transport writes it: `<local@domain>`, no white space or nested brackets. */
    private const MESSAGE_ID = '/^<[^<>@\s]{1,900}@[^<>@\s]{1,255}>\z/';

    /**
     * A failing DMARC or composite-authentication result inside an `Authentication-Results` value. RFC 8601 comment
     * forms such as `dmarc=(x)fail` are deliberately not matched: Exchange Online never writes them, and a miss only
     * leaves a message that already passed rows 4 – 9 as `internal` (audit ZPQ-v2).
     */
    private const AUTH_FAIL = '/(?:^|[\s;])(?:dmarc|compauth)\s*=\s*fail(?![a-z0-9-])/i';

    /**
     * @param AcceptedDomainsProviderInterface $domains the tenant's accepted domains (cached)
     */
    public function __construct(
        private readonly AcceptedDomainsProviderInterface $domains,
        private readonly InternalSenderOptions $options,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * The verdict of one message.
     *
     * @param GraphInboundMessage $message the message normalised from `$graphMessage` (its From, Sender and oversized flag are used)
     * @param array<mixed> $graphMessage the Graph message resource as fetched by the processor (headers and delivery properties)
     */
    public function evaluate(GraphMailbox $mailbox, GraphInboundMessage $message, array $graphMessage): InternalSenderResult
    {
        $result = $this->decide($mailbox, $message, $graphMessage);
        if ($result->reason !== InternalSenderReason::Disabled) {
            $this->logger?->info('Microsoft Graph inbound internal-sender verdict.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'verdict' => $result->verdict->value, 'reason' => $result->reason?->value]);
        }

        return $result;
    }

    /**
     * @param array<mixed> $data
     */
    private function decide(GraphMailbox $mailbox, GraphInboundMessage $message, array $data): InternalSenderResult
    {
        if (!$this->options->enabled) {
            return InternalSenderResult::none(InternalSenderReason::Disabled);
        }
        if ($message->oversized) {
            return InternalSenderResult::none(InternalSenderReason::Oversized);
        }
        if (!self::delivered($data)) {
            return InternalSenderResult::none(InternalSenderReason::NotDelivered);
        }
        $headers = self::stamps($data['internetMessageHeaders'] ?? null);
        if (!isset($headers[self::AUTH_AS])) {
            return InternalSenderResult::none(InternalSenderReason::StampMissing);
        }
        foreach ([self::AUTH_AS, self::AUTH_SOURCE, self::DIRECTIONALITY] as $name) {
            if (count($headers[$name] ?? []) > 1) {
                return InternalSenderResult::none(InternalSenderReason::StampAmbiguous);
            }
        }
        if (strtolower($headers[self::AUTH_AS][0]) !== 'internal') {
            return InternalSenderResult::none(InternalSenderReason::StampNotInternal);
        }
        if ($this->options->requireOriginating && strtolower($headers[self::DIRECTIONALITY][0] ?? '') !== 'originating') {
            return InternalSenderResult::none(InternalSenderReason::NotOriginating);
        }
        if (!$this->trustedSource($headers[self::AUTH_SOURCE][0] ?? '')) {
            return InternalSenderResult::none(InternalSenderReason::AuthSourceUntrusted);
        }
        $mechanisms = $headers[self::AUTH_MECHANISM] ?? [];
        if ($this->options->authMechanisms !== [] && (count($mechanisms) !== 1 || !in_array(strtolower($mechanisms[0]), $this->options->authMechanisms, true))) {
            return InternalSenderResult::none(InternalSenderReason::AuthMechanismRefused);
        }
        if (self::resubmitted($headers)) {
            return InternalSenderResult::none(InternalSenderReason::Resubmitted);
        }
        $from       = $message->from?->address;
        $fromDomain = $from === null ? null : self::domainOf($from);
        if ($fromDomain === null) {
            return InternalSenderResult::none(InternalSenderReason::FromInvalid);
        }

        try {
            $accepted = $this->domains->acceptedDomains($mailbox);
        } catch (Throwable $failure) {
            $this->logger?->warning('Microsoft Graph inbound internal-sender verdict failed closed: accepted domains unavailable.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'reason' => $failure instanceof AcceptedDomainsUnavailable ? $failure->reason : AcceptedDomainsUnavailable::GRAPH_ERROR, 'error' => $failure::class]);

            return InternalSenderResult::none(InternalSenderReason::DomainsUnavailable);
        }
        if (!$accepted->contains($fromDomain)) {
            return InternalSenderResult::none(InternalSenderReason::FromDomainNotAccepted);
        }
        if (($data['sender'] ?? null) !== null) {
            $sender = $message->sender?->address;
            if ($sender === null || ($sender !== $from && !$accepted->contains(self::domainOf($sender) ?? ''))) {
                return InternalSenderResult::none(InternalSenderReason::SenderDomainNotAccepted);
            }
        }

        return InternalSenderResult::internal();
    }

    /**
     * True when the item carries the delivery evidence of row 3. Only properties that a move or a mark-read leaves
     * unchanged are read.
     *
     * @param array<mixed> $data
     */
    private static function delivered(array $data): bool
    {
        if (($data['isDraft'] ?? null) !== false) {
            return false;
        }
        $id = $data['internetMessageId'] ?? null;
        if (!is_string($id) || preg_match(self::MESSAGE_ID, $id) !== 1) {
            return false;
        }
        $sent     = self::dateTime($data['sentDateTime'] ?? null);
        $received = self::dateTime($data['receivedDateTime'] ?? null);

        return $sent !== null && $received !== null && $sent <= $received + self::SENT_AFTER_RECEIVED_SKEW;
    }

    /**
     * The Unix time of a Graph UTC date-time, or null. Strict: a date or time that does not exist (`2026-02-30`,
     * `24:00:00`, a leap second) is null rather than rolled over, since the parsed value must format back to the
     * same calendar date and time (audit ZPQ-v1).
     */
    private static function dateTime(mixed $value): ?int
    {
        if (!is_string($value) || preg_match(self::DATE_TIME, $value) !== 1) {
            return null;
        }
        try {
            $parsed = new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }

        return $parsed->format('Y-m-d\TH:i:s') === substr($value, 0, 19) ? $parsed->getTimestamp() : null;
    }

    /**
     * True when a resubmission header is present or an `Authentication-Results` holds a DMARC / compauth failure.
     *
     * @param array<string, list<string>> $headers
     */
    private static function resubmitted(array $headers): bool
    {
        foreach (self::RESUBMISSION_HEADERS as $name) {
            if (isset($headers[$name])) {
                return true;
            }
        }
        foreach ($headers[self::AUTHENTICATION_RESULTS] ?? [] as $value) {
            if (preg_match(self::AUTH_FAIL, $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Trimmed values of the read headers by lower-cased name, in Graph's order. Any other header (the
     * `X-MS-Exchange-CrossTenant-*` ones included) is skipped unread; an entry without a string value counts as an
     * empty value (so a repeated name is still ambiguous).
     *
     * @return array<string, list<string>>
     */
    private static function stamps(mixed $list): array
    {
        $headers = [];
        foreach (is_array($list) ? $list : [] as $header) {
            $name = is_array($header) && is_string($header['name'] ?? null) ? strtolower(trim($header['name'])) : '';
            if (in_array($name, self::READ, true)) {
                $headers[$name][] = is_string($header['value'] ?? null) ? trim($header['value']) : '';
            }
        }

        return $headers;
    }

    /**
     * True when the AuthSource is an LDH host name under one of the configured suffixes (on a label boundary: the
     * suffixes carry their leading dot).
     */
    private function trustedSource(string $source): bool
    {
        $host = AcceptedDomains::normalize($source);
        if ($host === null) {
            return false;
        }
        foreach ($this->options->authSourceSuffixes as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The normalised domain of an address with exactly one `@` and a non-empty local part, when it is ASCII LDH; else
     * null.
     */
    private static function domainOf(string $address): ?string
    {
        if (substr_count($address, '@') !== 1) {
            return null;
        }
        $at = (int) strrpos($address, '@');

        return $at > 0 ? AcceptedDomains::normalize(substr($address, $at + 1)) : null;
    }
}
