<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph\Inbound\InternalSender;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\MailKitBundle\Graph\Inbound\AuthenticationResults;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomains;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomainsUnavailable;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundHtmlSanitizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundSenderPolicy;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderEvaluator;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderOptions;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderReason;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderResult;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderVerdict;
use Nowo\MailKitBundle\Graph\Inbound\SenderVerdict;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\GraphInboundFixtures;
use Nowo\MailKitBundle\Tests\Support\MemoryAcceptedDomains;
use PHPUnit\Framework\TestCase;

use function array_map;
use function get_object_vars;
use function str_repeat;

/**
 * 2.15.0 spec 010: the internal-sender value objects, the stable enum values, the host policy truth table (S15) and the
 * Direct Send shape (S2).
 */
final class InternalSenderValueObjectsTest extends TestCase
{
    public function testStableEnumValues(): void
    {
        self::assertSame(['internal', 'none'], array_map(static fn (InternalSenderVerdict $case): string => $case->value, InternalSenderVerdict::cases()));
        self::assertSame([
            'not_evaluated', 'disabled', 'oversized', 'not_delivered', 'stamp_missing', 'stamp_ambiguous', 'stamp_not_internal', 'not_originating',
            'auth_source_untrusted', 'auth_mechanism_refused', 'resubmitted', 'from_invalid', 'from_domain_not_accepted', 'sender_domain_not_accepted',
            'domains_unavailable',
        ], array_map(static fn (InternalSenderReason $case): string => $case->value, InternalSenderReason::cases()));
        // SenderVerdict keeps its three cases: no Internal case was added (hosts' exhaustive match).
        self::assertSame(['pass', 'fail', 'none'], array_map(static fn (SenderVerdict $case): string => $case->value, SenderVerdict::cases()));
    }

    public function testResultInvariant(): void
    {
        $internal = InternalSenderResult::internal();
        self::assertTrue($internal->isInternal());
        self::assertNull($internal->reason);
        $none = InternalSenderResult::none(InternalSenderReason::StampMissing);
        self::assertFalse($none->isInternal());
        self::assertSame([InternalSenderVerdict::None, InternalSenderReason::StampMissing], [$none->verdict, $none->reason]);

        foreach ([[InternalSenderVerdict::Internal, InternalSenderReason::Disabled], [InternalSenderVerdict::None, null]] as [$verdict, $reason]) {
            try {
                new InternalSenderResult($verdict, $reason);
                self::fail('The invariant must hold.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('if and only if', $exception->getMessage());
            }
        }
    }

    public function testS15PolicyTruthTable(): void
    {
        $internal = InternalSenderResult::internal();
        $none     = InternalSenderResult::none(InternalSenderReason::StampNotInternal);
        foreach ([true, false] as $accept) {
            self::assertTrue(InboundSenderPolicy::accepts(SenderVerdict::Pass, $internal, $accept));
            self::assertTrue(InboundSenderPolicy::accepts(SenderVerdict::Pass, $none, $accept));
            self::assertFalse(InboundSenderPolicy::accepts(SenderVerdict::Fail, $internal, $accept), 'internal never rescues a fail');
            self::assertFalse(InboundSenderPolicy::accepts(SenderVerdict::Fail, $none, $accept));
            self::assertFalse(InboundSenderPolicy::accepts(SenderVerdict::None, $none, $accept));
        }
        self::assertTrue(InboundSenderPolicy::accepts(SenderVerdict::None, $internal, true));
        self::assertFalse(InboundSenderPolicy::accepts(SenderVerdict::None, $internal, false));

        // fromTrusted(requireDmarc: true) / fromExchange never pass because a message is internal: an internal message
        // carries no DMARC pass of its own, and the 2.14 rules are unchanged.
        $internalHeaders = InternalSenderEvaluatorTest::stamps();
        self::assertSame(SenderVerdict::None, AuthenticationResults::fromTrusted(['mx.example.com; dkim=none; spf=none'], ['mx.example.com'], 'example.com', null, true));
        $message = (new GraphMessageNormalizer(new InboundHtmlSanitizer()))->normalize('acme', 'projects@example.com', GraphInboundFixtures::message('m1', ['internetMessageHeaders' => $internalHeaders]), [], false);
        self::assertSame([null, null, null], [$message->authentication->spf, $message->authentication->dkim, $message->authentication->dmarc], 'AuthAs Internal: fromExchange() reads nothing (2.14)');
        self::assertSame(InternalSenderReason::NotEvaluated, $message->internalSender->reason, 'the normalizer alone never evaluates');
    }

    public function testS2DirectSendShapeIsRefused(): void
    {
        // Direct Send with an accepted-domain From: Exchange stamps Anonymous, DMARC fails.
        $headers = InternalSenderEvaluatorTest::stamps(['x-ms-exchange-organization-authas' => 'Anonymous', 'x-ms-exchange-organization-messagedirectionality' => 'Incoming', 'authentication-results' => 'spf=fail (sender IP is 198.51.100.9) smtp.mailfrom=example.com; dkim=none (message not signed) header.d=none;dmarc=fail action=none header.from=example.com;compauth=fail reason=000']);
        $raw     = InternalSenderEvaluatorTest::internalMessage([], $headers);
        $domains = new MemoryAcceptedDomains([GraphApiMock::TENANT_A => ['example.com']]);
        $result  = (new InternalSenderEvaluator($domains, new InternalSenderOptions(true)))->evaluate(...InternalSenderEvaluatorTest::args(GraphApiMock::mailboxA(), $raw, false));
        self::assertSame(InternalSenderReason::StampNotInternal, $result->reason);
        self::assertSame([], $domains->calls);
        $message = (new GraphMessageNormalizer(new InboundHtmlSanitizer()))->normalize('acme', 'projects@example.com', GraphInboundFixtures::message('m1', ['internetMessageHeaders' => $headers]), [], false);
        self::assertSame('fail', $message->authentication->dmarc);
        self::assertFalse(InboundSenderPolicy::accepts(SenderVerdict::Fail, $result, true));
    }

    public function testOptions(): void
    {
        $defaults = new InternalSenderOptions();
        self::assertSame([false, true, ['.prod.outlook.com'], []], [$defaults->enabled, $defaults->requireOriginating, $defaults->authSourceSuffixes, $defaults->authMechanisms]);
        $custom = new InternalSenderOptions(true, false, [' .PROD.Outlook.com ', '.mail.example.us'], ['0A', ' 04 ']);
        self::assertSame(['.prod.outlook.com', '.mail.example.us'], $custom->authSourceSuffixes);
        self::assertSame(['0a', '04'], $custom->authMechanisms);

        foreach ([
            'empty suffix list' => [[], []],
            'no leading dot'    => [['prod.outlook.com'], []],
            'single label'      => [['.com'], []],
            'bad suffix'        => [['.prod..outlook.com'], []],
            'trailing dot'      => [['.prod.outlook.com.'], []],
            'non-string'        => [[42], []],
            'mechanism 3 hex'   => [['.prod.outlook.com'], ['004']],
            'mechanism letters' => [['.prod.outlook.com'], ['zz']],
            'mechanism int'     => [['.prod.outlook.com'], [4]],
        ] as $name => [$suffixes, $mechanisms]) {
            try {
                new InternalSenderOptions(true, true, $suffixes, $mechanisms); // @phpstan-ignore argument.type, argument.type (invalid on purpose)
                self::fail($name);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAcceptedDomains(): void
    {
        $at      = new DateTimeImmutable('2026-12-24T10:00:00Z');
        $domains = new AcceptedDomains(['Example.COM.', 'example.com', 'mail.example.net'], $at, $at->modify('+1 hour'));
        self::assertSame(['example.com', 'mail.example.net'], $domains->domains);
        self::assertSame([$at, '2026-12-24T11:00:00+00:00'], [$domains->fetchedAt, $domains->expiresAt->format('c')]);
        foreach (['example.com', 'EXAMPLE.com', 'example.com.', 'mail.example.net'] as $listed) {
            self::assertTrue($domains->contains($listed), $listed);
        }
        foreach (['mail.example.com', 'example.net', 'sub.mail.example.net', 'example.com..', '', 'example.com.evil.test', 'xn--exmple-cua.com', "ex\u{0430}mple.com"] as $other) {
            self::assertFalse($domains->contains($other), $other);
        }
        self::assertNull(AcceptedDomains::normalize(str_repeat('a', 60) . '.' . str_repeat('b', 60) . '.' . str_repeat('c', 60) . '.' . str_repeat('d', 60) . '.' . str_repeat('e', 60) . '.example'), 'over 253 characters');
        self::assertNull(AcceptedDomains::normalize(str_repeat('a', 64) . '.example'), 'a label over 63 characters');
        self::assertSame(str_repeat('a', 63) . '.example', AcceptedDomains::normalize(str_repeat('a', 63) . '.example'));
        self::assertSame('xn--exmple-cua.com', AcceptedDomains::normalize('XN--EXMPLE-CUA.COM'), 'an A-label is ASCII LDH');
        foreach (['bad domain' => ['exämple.com'], 'non-string' => [42]] as $name => $list) {
            try {
                new AcceptedDomains($list, $at, $at); // @phpstan-ignore argument.type (invalid on purpose)
                self::fail($name);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $failure = new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::BACKOFF);
        self::assertSame('backoff', $failure->reason);
        self::assertSame('The accepted domains of the Microsoft Graph tenant are unavailable (backoff).', $failure->getMessage());
    }

    public function testGraphInboundMessageCarriesTheVerdict(): void
    {
        $message = (new GraphMessageNormalizer(new InboundHtmlSanitizer()))->normalize('acme', 'projects@example.com', GraphInboundFixtures::message('m1'), [], false);
        self::assertSame([InternalSenderVerdict::None, InternalSenderReason::NotEvaluated], [$message->internalSender->verdict, $message->internalSender->reason], 'host-built / not by the processor');
        $internal = $message->withInternalSender(InternalSenderResult::internal());
        self::assertNotSame($message, $internal);
        self::assertTrue($internal->internalSender->isInternal());
        self::assertSame(InternalSenderReason::NotEvaluated, $message->internalSender->reason, 'immutable');
        $before = get_object_vars($message);
        $after  = get_object_vars($internal);
        unset($before['internalSender'], $after['internalSender']);
        self::assertSame($before, $after, 'every other field is kept');
    }
}
