<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph\Inbound\InternalSender;

use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomainsUnavailable;
use Nowo\MailKitBundle\Graph\Inbound\GraphInboundMessage;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundHtmlSanitizer;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderEvaluator;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderOptions;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderReason;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderVerdict;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\MemoryAcceptedDomains;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_values;
use function in_array;
use function print_r;
use function strtolower;

/**
 * 2.15.0 spec 010: the internal-sender decision table (one case per row, in order) and the spoofing probes S1 – S12 of
 * the contract, against an in-memory accepted-domain list. The domain list is asked only after rows 1 – 11 pass.
 */
final class InternalSenderEvaluatorTest extends TestCase
{
    /** Tenant A's accepted domains. */
    private const DOMAINS = ['example.com', 'acmecorp.onmicrosoft.com', 'mail.sub.example.net'];

    /** Delivery properties of a transport-delivered item (row 3), as Graph returns them. */
    public const DELIVERY = [
        'isDraft'           => false,
        'internetMessageId' => '<AM0PR01MB1234A1B2C3D4E5F6@AM0PR01MB1234.eurprd01.prod.outlook.com>',
        'sentDateTime'      => '2026-12-24T09:59:58Z',
        'receivedDateTime'  => '2026-12-24T10:00:00Z',
    ];

    private MemoryAcceptedDomains $domains;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->domains = new MemoryAcceptedDomains([GraphApiMock::TENANT_A => self::DOMAINS, GraphApiMock::TENANT_B => ['example.org', 'globex.onmicrosoft.com']]);
        $this->logger  = new RecordingLogger();
    }

    /**
     * An intra-tenant Outlook reply, as Graph returns it (fixture values).
     *
     * @param array<string, mixed> $overrides
     * @param list<array{name: string, value: mixed}>|null $headers
     *
     * @return array<string, mixed>
     */
    public static function internalMessage(array $overrides = [], ?array $headers = null): array
    {
        return $overrides + [
            'id'                     => 'm1',
            'from'                   => ['emailAddress' => ['name' => 'Alice', 'address' => 'Alice@Example.com']],
            'sender'                 => ['emailAddress' => ['name' => 'Alice', 'address' => 'alice@example.com']],
            'internetMessageHeaders' => $headers ?? self::stamps(),
        ] + self::DELIVERY;
    }

    /**
     * The arguments of {@see InternalSenderEvaluator::evaluate()} for a raw Graph message: the mailbox, the message
     * normalised as the processor does, and the raw resource.
     *
     * @param array<mixed> $raw
     *
     * @return array{0: GraphMailbox, 1: GraphInboundMessage, 2: array<mixed>}
     */
    public static function args(GraphMailbox $mailbox, array $raw, bool $oversized = false): array
    {
        return [$mailbox, (new GraphMessageNormalizer(new InboundHtmlSanitizer()))->normalize($mailbox->profile, $mailbox->address, $raw, [], false, $oversized), $raw];
    }

    /**
     * The four stamps of an internal message, with replacements (null value = header left out).
     *
     * @param array<string, string|null> $replace lower-cased header name => value
     * @param list<array{name: string, value: mixed}> $extra
     *
     * @return list<array{name: string, value: mixed}>
     */
    public static function stamps(array $replace = [], array $extra = []): array
    {
        $headers = [
            ['name' => 'X-MS-Exchange-Organization-AuthAs', 'value' => 'Internal'],
            ['name' => 'X-MS-Exchange-Organization-AuthSource', 'value' => 'AM0PR01MB1234.eurprd01.prod.outlook.com'],
            ['name' => 'X-MS-Exchange-Organization-AuthMechanism', 'value' => '04'],
            ['name' => 'X-MS-Exchange-Organization-MessageDirectionality', 'value' => 'Originating'],
            ['name' => 'Authentication-Results', 'value' => 'dkim=none (message not signed) header.d=none;dmarc=none action=none header.from=example.com;'],
        ];
        foreach ($headers as $index => $header) {
            $name = strtolower($header['name']);
            if (array_key_exists($name, $replace)) {
                $headers[$index]['value'] = $replace[$name];
            }
        }

        return [...array_values(array_filter($headers, static fn (array $header): bool => $header['value'] !== null)), ...$extra];
    }

    private function evaluator(?InternalSenderOptions $options = null): InternalSenderEvaluator
    {
        return new InternalSenderEvaluator($this->domains, $options ?? new InternalSenderOptions(true), $this->logger);
    }

    /**
     * @param array<mixed> $message
     */
    private function reason(array $message, ?InternalSenderOptions $options = null, bool $oversized = false): ?InternalSenderReason
    {
        return $this->evaluator($options)->evaluate(...self::args(GraphApiMock::mailboxA(), $message, $oversized))->reason;
    }

    public function testRow15AnIntraTenantReplyIsInternal(): void
    {
        $result = $this->evaluator()->evaluate(...self::args(GraphApiMock::mailboxA(), self::internalMessage(), false));
        self::assertTrue($result->isInternal());
        self::assertSame(InternalSenderVerdict::Internal, $result->verdict);
        self::assertNull($result->reason);
        self::assertSame([GraphApiMock::TENANT_A], $this->domains->calls);
        self::assertTrue($this->logger->has('internal-sender verdict'));
        self::assertSame(['bundle' => 'NowoMailKitBundle', 'profile' => 'acme', 'verdict' => 'internal', 'reason' => null], $this->logger->records[0]['context']);
        // Without a Sender, and with Sender = From in another case: internal.
        self::assertNull($this->reason(self::internalMessage(['sender' => null])));
        self::assertNull($this->reason(self::internalMessage(['sender' => ['emailAddress' => ['address' => 'ALICE@example.COM']]])));
        // Names case-insensitive, values trimmed and case-insensitive.
        self::assertNull($this->reason(self::internalMessage([], [
            ['name' => ' x-ms-exchange-organization-authas ', 'value' => ' internal '],
            ['name' => 'X-MS-EXCHANGE-ORGANIZATION-AUTHSOURCE', 'value' => 'AM0PR01MB1234.EURPRD01.PROD.OUTLOOK.COM.'],
            ['name' => 'x-ms-exchange-organization-messagedirectionality', 'value' => 'ORIGINATING'],
        ])));
    }

    /**
     * @return iterable<string, array{0: InternalSenderReason, 1: array<mixed>, 2?: InternalSenderOptions, 3?: bool}>
     */
    public static function rows(): iterable
    {
        $internal = self::internalMessage();
        yield 'row 1 disabled' => [InternalSenderReason::Disabled, $internal, new InternalSenderOptions(false)];
        yield 'row 2 oversized' => [InternalSenderReason::Oversized, $internal, new InternalSenderOptions(true), true];
        foreach ([
            'draft'                    => ['isDraft' => true],
            'isDraft missing'          => ['isDraft' => null],
            'isDraft not a boolean'    => ['isDraft' => 'false'],
            'never sent'               => ['sentDateTime' => null],
            'never received'           => ['receivedDateTime' => null],
            'sent unreadable'          => ['sentDateTime' => '24/12/2026 09:59'],
            'received not UTC'         => ['receivedDateTime' => '2026-12-24T10:00:00+01:00'],
            'received impossible date' => ['receivedDateTime' => '2026-13-45T10:00:00Z'],
            'sent after received'      => ['sentDateTime' => '2026-12-24T10:05:01Z'],
            // 2.15.1 (audit ZPQ-v1): dates that do not exist are refused, never rolled over to a real one.
            'sent February 30'              => ['sentDateTime' => '2026-02-30T10:00:00Z'],
            'received February 29 no leap'  => ['sentDateTime' => '2026-02-28T23:59:00Z', 'receivedDateTime' => '2026-02-29T00:00:00Z'],
            'received April 31'             => ['sentDateTime' => '2026-04-30T10:00:00Z', 'receivedDateTime' => '2026-04-31T10:00:00Z'],
            'received hour 24'              => ['receivedDateTime' => '2026-12-24T24:00:00Z'],
            'received minute 60'            => ['receivedDateTime' => '2026-12-24T10:60:00Z'],
            'received leap second'          => ['receivedDateTime' => '2026-12-24T10:00:60Z'],
            'received day zero'             => ['sentDateTime' => '2026-11-30T10:00:00Z', 'receivedDateTime' => '2026-12-00T10:00:00Z'],
            'no internetMessageId'          => ['internetMessageId' => null],
            'internetMessageId bare'        => ['internetMessageId' => 'abc@example.com'],
            'internetMessageId without at'  => ['internetMessageId' => '<abc>'],
            'internetMessageId with spaces' => ['internetMessageId' => '<a b@example.com>'],
            'internetMessageId two at'      => ['internetMessageId' => '<a@b@example.com>'],
        ] as $name => $delivery) {
            yield 'row 3 ' . $name => [InternalSenderReason::NotDelivered, self::internalMessage($delivery + self::DELIVERY)];
        }
        yield 'row 4 no AuthAs' => [InternalSenderReason::StampMissing, self::internalMessage([], self::stamps(['x-ms-exchange-organization-authas' => null]))];
        yield 'row 4 no headers at all' => [InternalSenderReason::StampMissing, self::internalMessage(['internetMessageHeaders' => null])];
        yield 'row 4 garbage headers' => [InternalSenderReason::StampMissing, self::internalMessage(['internetMessageHeaders' => ['x', ['name' => 5, 'value' => 'Internal'], ['value' => 'Internal']]])];
        yield 'row 5 AuthAs twice' => [InternalSenderReason::StampAmbiguous, self::internalMessage([], self::stamps([], [['name' => 'X-MS-Exchange-Organization-AuthAs', 'value' => 'Internal']]))];
        yield 'row 5 AuthSource twice' => [InternalSenderReason::StampAmbiguous, self::internalMessage([], self::stamps([], [['name' => 'X-MS-Exchange-Organization-AuthSource', 'value' => 'AM0PR01MB1234.eurprd01.prod.outlook.com']]))];
        yield 'row 5 Directionality twice' => [InternalSenderReason::StampAmbiguous, self::internalMessage([], self::stamps([], [['name' => 'x-ms-exchange-organization-messagedirectionality', 'value' => 'Originating']]))];
        yield 'row 5 a repeated name without a string value' => [InternalSenderReason::StampAmbiguous, self::internalMessage([], self::stamps([], [['name' => 'X-MS-Exchange-Organization-AuthAs', 'value' => null]]))];
        foreach (['Anonymous', 'Partner', 'External', '', 'Internal, Anonymous', 'NotInternal', 'Internalx'] as $value) {
            yield 'row 6 AuthAs ' . ($value === '' ? 'empty' : $value) => [InternalSenderReason::StampNotInternal, self::internalMessage([], self::stamps(['x-ms-exchange-organization-authas' => $value]))];
        }
        yield 'row 7 Incoming' => [InternalSenderReason::NotOriginating, self::internalMessage([], self::stamps(['x-ms-exchange-organization-messagedirectionality' => 'Incoming']))];
        yield 'row 7 missing' => [InternalSenderReason::NotOriginating, self::internalMessage([], self::stamps(['x-ms-exchange-organization-messagedirectionality' => null]))];
        yield 'row 8 missing' => [InternalSenderReason::AuthSourceUntrusted, self::internalMessage([], self::stamps(['x-ms-exchange-organization-authsource' => null]))];
        foreach (['x.prod.outlook.com.evil.test', 'evilprod.outlook.com', 'prod.outlook.com', 'exch01.corp.contoso.local', 'exch01.corp.example.com', 'not a host', '1.2.3.4', 'host_name.prod.outlook.com', 'ümlaut.prod.outlook.com'] as $source) {
            yield 'row 8 ' . $source => [InternalSenderReason::AuthSourceUntrusted, self::internalMessage([], self::stamps(['x-ms-exchange-organization-authsource' => $source]))];
        }
        $pinned = new InternalSenderOptions(true, true, ['.prod.outlook.com'], ['04']);
        yield 'row 9 not listed' => [InternalSenderReason::AuthMechanismRefused, self::internalMessage([], self::stamps(['x-ms-exchange-organization-authmechanism' => '06'])), $pinned];
        yield 'row 9 missing' => [InternalSenderReason::AuthMechanismRefused, self::internalMessage([], self::stamps(['x-ms-exchange-organization-authmechanism' => null])), $pinned];
        yield 'row 9 repeated' => [InternalSenderReason::AuthMechanismRefused, self::internalMessage([], self::stamps([], [['name' => 'X-MS-Exchange-Organization-AuthMechanism', 'value' => '04']])), $pinned];
        foreach ([
            'inbox rules loop'      => ['name' => 'X-MS-Exchange-Inbox-Rules-Loop', 'value' => 'bob@example.com'],
            'generated message'     => ['name' => 'X-MS-Exchange-Generated-Message-Source', 'value' => 'Mailbox Rules Agent'],
            'resent from'           => ['name' => 'Resent-From', 'value' => '<bob@example.com>'],
            'resent sender'         => ['name' => 'Resent-Sender', 'value' => '<bob@example.com>'],
            'resent date'           => ['name' => 'Resent-Date', 'value' => 'Thu, 24 Dec 2026 10:00:00 +0000'],
            'resent sender spaced'  => ['name' => ' RESENT-sender ', 'value' => ''],
            'resent date lower'     => ['name' => 'resent-date', 'value' => ''],
            'auto forwarded'        => ['name' => 'X-MS-Exchange-Organization-AutoForwarded', 'value' => 'true'],
            'rules loop lower case' => ['name' => ' x-ms-exchange-inbox-rules-loop ', 'value' => ''],
            'dmarc fail'            => ['name' => 'Authentication-Results', 'value' => 'spf=fail smtp.mailfrom=example.com; dkim=none; dmarc=fail action=none header.from=example.com;'],
            'compauth fail'         => ['name' => 'Authentication-Results', 'value' => 'spf=none; dmarc=none action=none header.from=example.com;compauth=fail reason=601'],
            'DMARC = FAIL spaced'   => ['name' => 'authentication-results', 'value' => 'mx.example.com; DMARC = FAIL header.from=example.com'],
        ] as $name => $header) {
            yield 'row 10 ' . $name => [InternalSenderReason::Resubmitted, self::internalMessage([], self::stamps([], [$header]))];
        }
        foreach ([
            'no from'              => null,
            'from without address' => ['emailAddress' => ['name' => 'Alice']],
            'from not an array'    => 'alice@example.com',
            'from empty'           => ['emailAddress' => ['address' => '  ']],
            'no at'                => ['emailAddress' => ['address' => 'alice.example.com']],
            'two at'               => ['emailAddress' => ['address' => 'alice@evil@example.com']],
            'no local part'        => ['emailAddress' => ['address' => '@example.com']],
            'empty label'          => ['emailAddress' => ['address' => 'alice@example..com']],
            'single label'         => ['emailAddress' => ['address' => 'alice@localhost']],
            'cyrillic o'           => ['emailAddress' => ['address' => "alice@ex\u{0430}mple.com"]],
            'unicode idn'          => ['emailAddress' => ['address' => 'alice@exämple.com']],
            'leading hyphen'       => ['emailAddress' => ['address' => 'alice@-example.com']],
            'two trailing dots'    => ['emailAddress' => ['address' => 'alice@example.com..']],
            'underscore'           => ['emailAddress' => ['address' => 'alice@ex_ample.com']],
        ] as $name => $from) {
            yield 'row 11 ' . $name => [InternalSenderReason::FromInvalid, self::internalMessage(['from' => $from])];
        }
        foreach ([
            'look-alike suffix'   => 'alice@example.com.evil.test',
            'look-alike prefix'   => 'alice@evil-example.com',
            'look-alike hyphen'   => 'alice@example-com.test',
            'digit for letter'    => 'alice@examp1e.com',
            'punycode not listed' => 'alice@xn--exmple-cua.com',
            'subdomain of listed' => 'alice@mail.example.com',
            'parent of listed'    => 'alice@sub.example.net',
            'other tenant domain' => 'bob@example.org',
        ] as $name => $address) {
            yield 'row 13 ' . $name => [InternalSenderReason::FromDomainNotAccepted, self::internalMessage(['from' => ['emailAddress' => ['address' => $address]], 'sender' => null])];
        }
        yield 'row 14 sender outside' => [InternalSenderReason::SenderDomainNotAccepted, self::internalMessage(['sender' => ['emailAddress' => ['address' => 'mallory@evil.test']]])];
        yield 'row 14 sender subdomain' => [InternalSenderReason::SenderDomainNotAccepted, self::internalMessage(['sender' => ['emailAddress' => ['address' => 'alice@mail.example.com']]])];
        yield 'row 14 sender invalid' => [InternalSenderReason::SenderDomainNotAccepted, self::internalMessage(['sender' => ['emailAddress' => ['address' => "alice@ex\u{0430}mple.com"]]])];
        yield 'row 14 sender unreadable' => [InternalSenderReason::SenderDomainNotAccepted, self::internalMessage(['sender' => ['emailAddress' => []]])];
    }

    /**
     * @param array<mixed> $message
     */
    #[DataProvider('rows')]
    public function testDecisionTable(InternalSenderReason $expected, array $message, ?InternalSenderOptions $options = null, bool $oversized = false): void
    {
        $result = $this->evaluator($options)->evaluate(...self::args(GraphApiMock::mailboxA(), $message, $oversized));
        self::assertSame(InternalSenderVerdict::None, $result->verdict);
        self::assertSame($expected, $result->reason);
        self::assertFalse($result->isInternal());
        // Rows 1 – 11 never ask for the domains (no Graph call for external mail).
        $asked = !in_array($expected, [InternalSenderReason::Disabled, InternalSenderReason::Oversized, InternalSenderReason::NotDelivered, InternalSenderReason::StampMissing, InternalSenderReason::StampAmbiguous, InternalSenderReason::StampNotInternal, InternalSenderReason::NotOriginating, InternalSenderReason::AuthSourceUntrusted, InternalSenderReason::AuthMechanismRefused, InternalSenderReason::Resubmitted, InternalSenderReason::FromInvalid], true);
        self::assertSame($asked ? [GraphApiMock::TENANT_A] : [], $this->domains->calls);
        // Disabled is never logged; every other verdict is logged with the profile and the reason code only.
        self::assertSame($expected === InternalSenderReason::Disabled ? [] : [['bundle' => 'NowoMailKitBundle', 'profile' => 'acme', 'verdict' => 'none', 'reason' => $expected->value]], array_values(array_map(static fn (array $record): array => $record['context'], array_filter($this->logger->records, static fn (array $record): bool => $record['level'] === 'info'))));
    }

    public function testRow10KeepsOtherResultsAndNearMisses(): void
    {
        // Results that are not a failure, look-alike names and -Original never count as resubmitted.
        foreach ([
            ['name' => 'Authentication-Results', 'value' => 'dkim=none; dmarc=none action=none header.from=example.com; compauth=softfail reason=201'],
            ['name' => 'Authentication-Results', 'value' => 'dmarc=pass; compauth=pass reason=100; comment (dmarc=failure-like text)'],
            ['name' => 'Authentication-Results-Original', 'value' => 'dmarc=fail; compauth=fail'],
            ['name' => 'X-Resent-From', 'value' => 'bob@example.com'],
            ['name' => 'X-Resent-Sender', 'value' => 'bob@example.com'],
            ['name' => 'Resent-Sender-Original', 'value' => 'bob@example.com'],
            ['name' => 'Resent-Dates', 'value' => 'Thu, 24 Dec 2026 10:00:00 +0000'],
            ['name' => 'X-MS-Exchange-Inbox-Rules-Loop-Original', 'value' => 'bob@example.com'],
        ] as $header) {
            self::assertNull($this->reason(self::internalMessage([], self::stamps([], [$header]))), $header['name'] . ': ' . $header['value']);
        }
    }

    public function testRow3StrictDatesKeepEveryRealDate(): void
    {
        // 2.15.1 (audit ZPQ-v1): the strict check refuses only dates that do not exist.
        foreach ([
            'leap day'             => ['sentDateTime' => '2028-02-29T09:59:58Z', 'receivedDateTime' => '2028-02-29T10:00:00Z'],
            'end of year'          => ['sentDateTime' => '2026-12-31T23:59:59Z', 'receivedDateTime' => '2027-01-01T00:00:00Z'],
            'midnight'             => ['sentDateTime' => '2026-12-24T00:00:00Z', 'receivedDateTime' => '2026-12-24T00:00:00Z'],
            'seven-digit fraction' => ['sentDateTime' => '2026-04-30T23:59:59.9999999Z', 'receivedDateTime' => '2026-05-01T00:00:00.1234567Z'],
        ] as $name => $dates) {
            self::assertNull($this->reason(self::internalMessage($dates)), $name);
        }
    }

    public function testRow3DeliveryEvidenceSurvivesMovesAndMarkRead(): void
    {
        // A delivered message after POST /messages/{id}/move and PATCH isRead (Beacon's delegated token): only
        // parentFolderId, id, changeKey, isRead, lastModifiedDateTime (and possibly createdDateTime) change. None is read.
        $moved = self::internalMessage([
            'id'                   => 'AAMkMovedId',
            'parentFolderId'       => 'AAMkArchiveFolder',
            'changeKey'            => 'CQAAABYAAAB2',
            'isRead'               => true,
            'createdDateTime'      => '2026-12-27T08:00:00Z',
            'lastModifiedDateTime' => '2026-12-27T08:00:01Z',
        ]);
        self::assertNull($this->reason($moved), 'a moved, read delivered message stays internal');
        self::assertNull($this->reason(['parentFolderId' => 'AAMkInbox', 'isRead' => false] + $moved), 'whatever the folder');
        // A created item (Graph POST /messages, isDraft false forced but never sent) gains nothing from a move.
        $created = self::internalMessage(['sentDateTime' => null, 'parentFolderId' => 'AAMkInbox', 'createdDateTime' => '2026-12-24T10:00:00Z']);
        self::assertSame(InternalSenderReason::NotDelivered, $this->reason($created));
        self::assertSame(InternalSenderReason::NotDelivered, $this->reason(['id' => 'AAMkMovedId', 'parentFolderId' => 'AAMkArchiveFolder', 'isRead' => true, 'lastModifiedDateTime' => '2026-12-27T08:00:01Z'] + $created));
        // A draft moved into the folder stays a draft.
        self::assertSame(InternalSenderReason::NotDelivered, $this->reason(self::internalMessage(['isDraft' => true, 'parentFolderId' => 'AAMkInbox'])));
        self::assertSame([GraphApiMock::TENANT_A, GraphApiMock::TENANT_A], $this->domains->calls, 'not_delivered never reads the domains');
    }

    public function testRow3ShapesOfClientCreatedItems(): void
    {
        // Draft as Graph creates it by default (POST /users/{id}/messages): isDraft true, no sentDateTime.
        self::assertSame(InternalSenderReason::NotDelivered, $this->reason(self::internalMessage(['isDraft' => true, 'sentDateTime' => null])));
        // Created and marked non-draft through PR_MESSAGE_FLAGS, never sent or received.
        self::assertSame(InternalSenderReason::NotDelivered, $this->reason(self::internalMessage(['sentDateTime' => null, 'receivedDateTime' => null])));
        // An imported .eml without a Message-ID line.
        self::assertSame(InternalSenderReason::NotDelivered, $this->reason(self::internalMessage(['internetMessageId' => null])));
        // An imported .eml (or a crafted item) carrying complete delivery evidence and the stamps: internal. Mailbox
        // writers are inside the trust boundary (SECURITY exclusion (e)); the check is a filter, not proof.
        $imported = self::internalMessage(['internetMessageId' => '<CAF0imported@mail.example.com>', 'sentDateTime' => '2025-01-02T03:04:05Z', 'receivedDateTime' => '2026-12-24T10:00:00Z', 'createdDateTime' => '2026-12-24T10:00:00Z']);
        self::assertNull($this->reason($imported));
    }

    public function testFromAndSenderAreTheNormalisedAddresses(): void
    {
        // ZPQ-4: the verdict is computed on the address the host reads (InboundAddress: lower case, no spaces, quotes or brackets).
        [$mailbox, $message, $raw] = self::args(GraphApiMock::mailboxA(), self::internalMessage(['from' => ['emailAddress' => ['address' => ' <Alice@Example.COM> ']], 'sender' => ['emailAddress' => ['address' => '"alice"@example.com']]]));
        self::assertSame('alice@example.com', $message->from?->address);
        self::assertSame('alice@example.com', $message->sender?->address);
        self::assertTrue($this->evaluator()->evaluate($mailbox, $message, $raw)->isInternal());
        // A quoted local part holding an @ becomes two @ once normalised: invalid, as the host would see it.
        self::assertSame(InternalSenderReason::FromInvalid, $this->reason(self::internalMessage(['from' => ['emailAddress' => ['address' => '"ceo@example.com"@evil.test']]])));
    }

    public function testSendOnBehalfIsInternalAndTheSenderIsTheAuthor(): void
    {
        // ZPQ-3: Sender ≠ From, both accepted (Send on Behalf). Internal; the host credits the Sender (documented).
        [$mailbox, $message, $raw] = self::args(GraphApiMock::mailboxA(), self::internalMessage(['from' => ['emailAddress' => ['address' => 'ceo@example.com']], 'sender' => ['emailAddress' => ['address' => 'bob@acmecorp.onmicrosoft.com']]]));
        self::assertTrue($this->evaluator()->evaluate($mailbox, $message, $raw)->isInternal());
        self::assertNotSame($message->from?->address, $message->sender?->address);
    }

    public function testRowsApplyInOrder(): void
    {
        // Every later row would also match: the first one wins.
        $everythingWrong = self::internalMessage(['from' => null], self::stamps(['x-ms-exchange-organization-authas' => 'Anonymous', 'x-ms-exchange-organization-messagedirectionality' => 'Incoming', 'x-ms-exchange-organization-authsource' => 'evil.test']));
        self::assertSame(InternalSenderReason::Disabled, $this->reason($everythingWrong, new InternalSenderOptions(false), true));
        self::assertSame(InternalSenderReason::Oversized, $this->reason($everythingWrong, null, true));
        self::assertSame(InternalSenderReason::NotDelivered, $this->reason(['isDraft' => true] + $everythingWrong), 'row 3 before row 4');
        self::assertSame(InternalSenderReason::StampNotInternal, $this->reason($everythingWrong));
        self::assertSame(InternalSenderReason::StampMissing, $this->reason(self::internalMessage([], self::stamps(['x-ms-exchange-organization-authas' => null], [['name' => 'X-MS-Exchange-Organization-AuthSource', 'value' => 'x.prod.outlook.com']]))), 'row 4 before row 4');
        self::assertSame(InternalSenderReason::StampAmbiguous, $this->reason(self::internalMessage([], self::stamps(['x-ms-exchange-organization-authas' => 'Anonymous'], [['name' => 'X-MS-Exchange-Organization-AuthAs', 'value' => 'Internal']]))), 'row 5 before row 5');
        self::assertSame(InternalSenderReason::NotOriginating, $this->reason(self::internalMessage(['from' => null], self::stamps(['x-ms-exchange-organization-messagedirectionality' => 'Incoming', 'x-ms-exchange-organization-authsource' => 'evil.test']))));
        self::assertSame(InternalSenderReason::AuthSourceUntrusted, $this->reason(self::internalMessage(['from' => null], self::stamps(['x-ms-exchange-organization-authsource' => 'evil.test']))));
        self::assertSame(InternalSenderReason::Resubmitted, $this->reason(self::internalMessage(['from' => null], self::stamps([], [['name' => 'Resent-From', 'value' => 'x']]))), 'row 10 before row 11');
        self::assertSame(InternalSenderReason::FromInvalid, $this->reason(self::internalMessage(['from' => null])));
        $this->domains->failure = new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::GRAPH_ERROR);
        self::assertSame(InternalSenderReason::DomainsUnavailable, $this->reason(self::internalMessage(['from' => ['emailAddress' => ['address' => 'a@evil.test']]])), 'row 12 before row 11');
        $this->domains->failure = null;
        self::assertSame(InternalSenderReason::FromDomainNotAccepted, $this->reason(self::internalMessage(['from' => ['emailAddress' => ['address' => 'a@evil.test']], 'sender' => ['emailAddress' => ['address' => 'b@evil.test']]])), 'row 13 before row 12');
    }

    public function testOptionalChecksCanBeRelaxed(): void
    {
        // require_originating off: a missing / Incoming directionality passes row 7.
        $relaxed = new InternalSenderOptions(true, false);
        self::assertNull($this->reason(self::internalMessage([], self::stamps(['x-ms-exchange-organization-messagedirectionality' => null])), $relaxed));
        self::assertNull($this->reason(self::internalMessage([], self::stamps(['x-ms-exchange-organization-messagedirectionality' => 'Incoming'])), $relaxed));
        // A repeated directionality is still ambiguous (row 5 does not depend on row 6).
        self::assertSame(InternalSenderReason::StampAmbiguous, $this->reason(self::internalMessage([], self::stamps([], [['name' => 'X-MS-Exchange-Organization-MessageDirectionality', 'value' => 'Incoming']])), $relaxed));
        // auth_mechanisms empty: any or no mechanism; pinned: the listed value, case-insensitively.
        self::assertNull($this->reason(self::internalMessage([], self::stamps(['x-ms-exchange-organization-authmechanism' => null]))));
        self::assertNull($this->reason(self::internalMessage([], self::stamps(['x-ms-exchange-organization-authmechanism' => '0A'])), new InternalSenderOptions(true, true, ['.prod.outlook.com'], ['0a', '04'])));
        // An extra suffix (sovereign cloud, or a hybrid on-premises suffix added knowingly).
        $hybrid = new InternalSenderOptions(true, true, ['.prod.outlook.com', '.corp.example.com']);
        self::assertNull($this->reason(self::internalMessage([], self::stamps(['x-ms-exchange-organization-authsource' => 'exch01.corp.example.com'])), $hybrid));
        self::assertSame(InternalSenderReason::AuthSourceUntrusted, $this->reason(self::internalMessage([], self::stamps(['x-ms-exchange-organization-authsource' => 'corp.example.com'])), $hybrid), 'label boundary');
    }

    public function testS1ForgedAuthAsFromOutside(): void
    {
        // A forged AuthAs Internal that survived next to Exchange's own Anonymous stamp: ambiguous.
        $forged = self::stamps(['x-ms-exchange-organization-authas' => 'Anonymous'], [['name' => 'X-MS-Exchange-Organization-AuthAs', 'value' => 'Internal']]);
        self::assertSame(InternalSenderReason::StampAmbiguous, $this->reason(self::internalMessage([], $forged)));
        // Exchange's single Anonymous stamp with an accepted From: not internal.
        self::assertSame(InternalSenderReason::StampNotInternal, $this->reason(self::internalMessage([], self::stamps(['x-ms-exchange-organization-authas' => 'Anonymous']))));
        self::assertSame([], $this->domains->calls);
    }

    public function testS3AnotherTenantAndCrossTenantHeadersAreNeverRead(): void
    {
        $crossTenant = [
            ['name' => 'X-MS-Exchange-CrossTenant-Id', 'value' => GraphApiMock::TENANT_A],
            ['name' => 'X-MS-Exchange-CrossTenant-AuthAs', 'value' => 'Internal'],
            ['name' => 'X-MS-Exchange-CrossTenant-AuthSource', 'value' => 'AM0PR01MB1234.eurprd01.prod.outlook.com'],
            ['name' => 'X-MS-Exchange-CrossTenant-AuthAs', 'value' => 'Internal'],
        ];
        foreach (['Anonymous', 'Partner'] as $authAs) {
            self::assertSame(InternalSenderReason::StampNotInternal, $this->reason(self::internalMessage(['from' => ['emailAddress' => ['address' => 'bob@example.com']]], self::stamps(['x-ms-exchange-organization-authas' => $authAs], $crossTenant))), $authAs);
        }
        // Only CrossTenant stamps: the organization stamp is missing.
        self::assertSame(InternalSenderReason::StampMissing, $this->reason(self::internalMessage([], $crossTenant)));
        // A valid internal message is not affected by CrossTenant headers in any shape (repeated, contradicting).
        self::assertNull($this->reason(self::internalMessage([], self::stamps([], [...$crossTenant, ['name' => 'X-MS-Exchange-CrossTenant-AuthAs', 'value' => 'Anonymous']]))));
        // Tenant B's domains are not internal for tenant A (rows 12 – 14 use the mailbox's own tenant).
        self::assertSame(InternalSenderReason::FromDomainNotAccepted, $this->reason(self::internalMessage(['from' => ['emailAddress' => ['address' => 'bob@example.org']], 'sender' => null])));
        $result = $this->evaluator()->evaluate(...self::args(GraphApiMock::mailboxB(), self::internalMessage(['from' => ['emailAddress' => ['address' => 'bob@example.org']], 'sender' => null]), false));
        self::assertTrue($result->isInternal());
        self::assertSame(GraphApiMock::TENANT_B, $this->domains->calls[2]);
    }

    public function testCrossTenantAuthenticationResultsOriginalIsNeverRead(): void
    {
        // Probe P-4 shape, with a From in our own accepted domain (worst case): -Original says dmarc=none like an
        // internal message, AuthAs is Anonymous. Never internal; -Original and X-EOPTenantAttributedMessage unread.
        $headers = self::stamps(['x-ms-exchange-organization-authas' => 'Anonymous', 'x-ms-exchange-organization-messagedirectionality' => 'Incoming', 'x-ms-exchange-organization-authmechanism' => null, 'authentication-results' => 'spf=pass smtp.mailfrom=example.com; dkim=pass header.d=example.com;dmarc=pass action=none header.from=example.com'], [
            ['name' => 'Authentication-Results-Original', 'value' => 'dkim=none header.d=none; dmarc=none header.from=example.com;'],
            ['name' => 'X-EOPTenantAttributedMessage', 'value' => GraphApiMock::TENANT_A . ':0'],
            ['name' => 'X-MS-Exchange-Transport-CrossTenantHeadersStripped', 'value' => 'MA3PEPF00000407.eurprd04.prod.outlook.com'],
        ]);
        self::assertSame(InternalSenderReason::StampNotInternal, $this->reason(self::internalMessage([], $headers)));
        self::assertSame([], $this->domains->calls);
        // The -Original header alone never stands in for the organization stamp.
        $original = [['name' => 'Authentication-Results-Original', 'value' => 'dkim=none; dmarc=none header.from=example.com'], ['name' => 'X-MS-Exchange-Organization-AuthAs-Original', 'value' => 'Internal']];
        self::assertSame(InternalSenderReason::StampMissing, $this->reason(self::internalMessage([], $original)));
    }

    public function testS4AcceptedDomainSpellings(): void
    {
        // Upper case and one trailing dot of a listed domain are the listed domain.
        foreach (['alice@EXAMPLE.COM', 'alice@example.com.', 'alice@Mail.Sub.Example.Net'] as $address) {
            self::assertNull($this->reason(self::internalMessage(['from' => ['emailAddress' => ['address' => $address]], 'sender' => null])), $address);
        }
        self::assertSame(InternalSenderReason::FromInvalid, $this->reason(self::internalMessage(['from' => ['emailAddress' => ['address' => 'alice@contoso..com']], 'sender' => null])));
    }

    public function testS10SenderOutsideWhileFromInside(): void
    {
        self::assertSame(InternalSenderReason::SenderDomainNotAccepted, $this->reason(self::internalMessage(['sender' => ['emailAddress' => ['address' => 'relay@evil.test']]])));
        // A Sender in another accepted domain of the same tenant is fine.
        self::assertNull($this->reason(self::internalMessage(['sender' => ['emailAddress' => ['address' => 'shared@acmecorp.onmicrosoft.com']]])));
    }

    public function testRow12EveryProviderFailureFailsClosedWithoutThrowing(): void
    {
        foreach ([new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::FORBIDDEN), new RuntimeException('host provider bug with alice@example.com')] as $failure) {
            $this->logger->records  = [];
            $this->domains->failure = $failure;
            self::assertSame(InternalSenderReason::DomainsUnavailable, $this->reason(self::internalMessage()));
            $warning = $this->warning();
            self::assertSame($failure instanceof AcceptedDomainsUnavailable ? 'forbidden' : 'graph_error', $warning['context']['reason']);
            self::assertStringNotContainsString('alice', print_r($this->logger->records, true));
        }
        // Unknown tenant in the memory provider (403 shape).
        $this->domains->failure = null;
        $this->domains->domains = [];
        self::assertSame(InternalSenderReason::DomainsUnavailable, $this->reason(self::internalMessage()));
    }

    /**
     * The first warning logged.
     *
     * @return array{level: mixed, message: string, context: array<mixed>}
     */
    private function warning(): array
    {
        foreach ($this->logger->records as $record) {
            if ($record['level'] === 'warning') {
                return $record;
            }
        }
        self::fail('A warning was expected.');
    }

    public function testNoMessageDataInTheLogs(): void
    {
        $this->evaluator()->evaluate(...self::args(GraphApiMock::mailboxA(), self::internalMessage(['sender' => ['emailAddress' => ['address' => 'relay@evil.test']]]), false));
        $this->evaluator()->evaluate(...self::args(GraphApiMock::mailboxA(), self::internalMessage(), false));
        $logs = print_r($this->logger->records, true);
        foreach (['alice', 'Alice', 'example.com', 'evil.test', 'outlook.com', 'Internal', 'Originating'] as $needle) {
            self::assertStringNotContainsString($needle, $logs);
        }
    }

    public function testTheEvaluatorIsStateless(): void
    {
        // S14 (unit half): no property can change after construction.
        $reflection = new ReflectionClass(InternalSenderEvaluator::class);
        foreach ($reflection->getProperties() as $property) {
            self::assertTrue($property->isReadOnly(), $property->getName());
        }
        self::assertSame([], $reflection->getStaticProperties());
        $evaluator = $this->evaluator();
        $first     = $evaluator->evaluate(...self::args(GraphApiMock::mailboxA(), self::internalMessage(), false));
        $evaluator->evaluate(...self::args(GraphApiMock::mailboxA(), self::internalMessage(['sender' => ['emailAddress' => ['address' => 'x@evil.test']]]), false));
        self::assertEquals($first, $evaluator->evaluate(...self::args(GraphApiMock::mailboxA(), self::internalMessage(), false)));
    }
}
