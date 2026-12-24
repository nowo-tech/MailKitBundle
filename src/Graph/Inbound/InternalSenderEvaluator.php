<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound;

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
 * 3. no `X-MS-Exchange-Organization-AuthAs`: `stamp_missing`;
 * 4. more than one `AuthAs`, `AuthSource` or `MessageDirectionality`: `stamp_ambiguous`;
 * 5. `AuthAs` other than `Internal`: `stamp_not_internal`;
 * 6. with `require_originating`, `MessageDirectionality` missing or not `Originating`: `not_originating`;
 * 7. `AuthSource` missing, not an LDH host name, or not under a configured suffix: `auth_source_untrusted`;
 * 8. with `auth_mechanisms`, `AuthMechanism` missing, repeated or not listed: `auth_mechanism_refused`;
 * 9. From missing, not exactly one `@`, or its domain not ASCII LDH: `from_invalid`;
 * 10. accepted domains unavailable: `domains_unavailable` (fail closed);
 * 11. From domain not in the list (exact match): `from_domain_not_accepted`;
 * 12. Sender present, different from the From, and its domain (row 9 applied) not in the list:
 *     `sender_domain_not_accepted`;
 * 13. otherwise: internal.
 *
 * The decision rests on `AuthAs: Internal` + `MessageDirectionality: Originating` and the exact accepted From / Sender
 * domains. The AuthSource suffix (row 7) is a sanity check only — external and cross-tenant mail carries a
 * `.prod.outlook.com` AuthSource too — and `AuthMechanism` is an optional pin (`04` was seen on internal mail of
 * Beacon's tenant, probe P-1). Internal mail carries `dmarc=none`: this verdict never depends on, nor yields, a DMARC
 * pass.
 *
 * Header names are compared case-insensitively and exactly (never by prefix); values are trimmed and compared case-insensitively as whole tokens.
 * `X-MS-Exchange-CrossTenant-*`, `Authentication-Results-Original` (the sender tenant's own results, `dmarc=none`
 * like internal mail) and `X-EOPTenantAttributedMessage` (it names the receiving tenant) are never read. The accepted domains are fetched only after rows 1 – 9 pass,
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

    /** The only headers read. */
    private const READ = [self::AUTH_AS, self::AUTH_SOURCE, self::AUTH_MECHANISM, self::DIRECTIONALITY];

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
     * @param array<mixed> $graphMessage the Graph message resource as fetched by the processor
     * @param bool $oversized the message was over the size limit (no headers were read)
     */
    public function evaluate(GraphMailbox $mailbox, array $graphMessage, bool $oversized): InternalSenderResult
    {
        $result = $this->decide($mailbox, $graphMessage, $oversized);
        if ($result->reason !== InternalSenderReason::Disabled) {
            $this->logger?->info('Microsoft Graph inbound internal-sender verdict.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'verdict' => $result->verdict->value, 'reason' => $result->reason?->value]);
        }

        return $result;
    }

    /**
     * @param array<mixed> $message
     */
    private function decide(GraphMailbox $mailbox, array $message, bool $oversized): InternalSenderResult
    {
        if (!$this->options->enabled) {
            return InternalSenderResult::none(InternalSenderReason::Disabled);
        }
        if ($oversized) {
            return InternalSenderResult::none(InternalSenderReason::Oversized);
        }
        $headers = self::stamps($message['internetMessageHeaders'] ?? null);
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
        $from       = self::address($message['from'] ?? null);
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
        if (($message['sender'] ?? null) !== null) {
            $sender = self::address($message['sender']);
            if ($sender === null || (strtolower($sender) !== strtolower($from) && !$accepted->contains(self::domainOf($sender) ?? ''))) {
                return InternalSenderResult::none(InternalSenderReason::SenderDomainNotAccepted);
            }
        }

        return InternalSenderResult::internal();
    }

    /**
     * Trimmed values of the four stamp headers by lower-cased name, in Graph's order. Any other header (the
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
     * The address of a Graph recipient (`{emailAddress: {address}}`), trimmed, or null.
     */
    private static function address(mixed $recipient): ?string
    {
        $email = is_array($recipient) && is_array($recipient['emailAddress'] ?? null) ? $recipient['emailAddress'] : null;
        $value = is_string($email['address'] ?? null) ? trim($email['address']) : '';

        return $value !== '' ? $value : null;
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
