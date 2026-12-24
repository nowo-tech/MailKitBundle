<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph\Inbound\InternalSender;

use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphSecret;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundHtmlSanitizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundSenderPolicy;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderEvaluator;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderOptions;
use Nowo\MailKitBundle\Graph\Inbound\InternalSenderReason;
use Nowo\MailKitBundle\Graph\Inbound\SenderVerdict;
use Nowo\MailKitBundle\Mailbox\Imap\ImapMessageParser;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\MemoryAcceptedDomains;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function basename;
use function dirname;
use function file_get_contents;
use function glob;
use function json_decode;
use function preg_match_all;
use function str_ends_with;
use function strpos;
use function substr;

use const JSON_THROW_ON_ERROR;

/**
 * 2.15.0 spec 010, live probes P-1 … P-4: every `tests/Fixtures/internal-sender/*.json` (a sanitised header set as
 * Graph returned it on a real tenant) is evaluated and its expected verdict asserted. Drop a new probe in that
 * directory to assert it (format: specs/010-internal-sender-verdict/probes.md). P-3 was waived by the owner (residual
 * risk): its `.eml` is kept for hosts that want to run it themselves.
 */
final class LiveProbeFixturesTest extends TestCase
{
    /** Tenant id of every sanitised fixture. */
    public const TENANT = '00000000-0000-0000-0000-000000000000';

    private static function directory(): string
    {
        return dirname(__DIR__, 4) . '/Fixtures/internal-sender';
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function probes(): iterable
    {
        foreach (glob(self::directory() . '/*.json') ?: [] as $file) {
            $probe = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
            self::assertIsArray($probe);

            yield basename($file) => [$probe];
        }
    }

    /**
     * @param array<string, mixed> $probe
     */
    #[DataProvider('probes')]
    public function testProbe(array $probe): void
    {
        self::assertIsString($probe['mailbox'] ?? null);
        self::assertIsArray($probe['accepted_domains'] ?? null);
        self::assertIsArray($probe['message'] ?? null);
        self::assertIsArray($probe['expected'] ?? null);
        $mailbox = new GraphMailbox('probe', self::TENANT, GraphApiMock::CLIENT_A, new GraphSecret('REDACTED-TEST-probe'), $probe['mailbox']);
        /** @var list<string> $accepted */
        $accepted  = $probe['accepted_domains'];
        $domains   = new MemoryAcceptedDomains([self::TENANT => $accepted]);
        $evaluator = new InternalSenderEvaluator($domains, new InternalSenderOptions(true));
        $result    = $evaluator->evaluate(...InternalSenderEvaluatorTest::args($mailbox, $probe['message'], false));
        self::assertSame($probe['expected']['verdict'], $result->verdict->value);
        self::assertSame($probe['expected']['reason'], $result->reason?->value);

        // The DMARC verdict MailKit reads (fromExchange: the topmost Authentication-Results, Anonymous only); never
        // Authentication-Results-Original. Internal mail carries dmarc=none and is never expected to pass DMARC.
        $message = (new GraphMessageNormalizer(new InboundHtmlSanitizer()))->normalize('probe', $probe['mailbox'], ['id' => 'probe'] + $probe['message'], [], false);
        self::assertSame($probe['expected']['dmarc'], $message->authentication->dmarc);
        $dmarc = match ($message->authentication->dmarc) {
            'pass'  => SenderVerdict::Pass,
            'fail'  => SenderVerdict::Fail,
            default => SenderVerdict::None,
        };
        self::assertSame($result->isInternal() || $dmarc === SenderVerdict::Pass, InboundSenderPolicy::accepts($dmarc, $result, true));
    }

    /**
     * @param array<string, mixed> $probe
     */
    #[DataProvider('probes')]
    public function testFixturesAreSanitised(array $probe): void
    {
        $json = (string) file_get_contents(self::directory() . '/' . $probe['probe'] . '.json');
        preg_match_all('/[A-Za-z0-9._%+-]+@([A-Za-z0-9.-]+)/', $json, $addresses);
        foreach ($addresses[1] as $domain) {
            self::assertTrue(str_ends_with($domain, '.example'), 'example domains only: ' . $domain);
        }
        preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $json, $guids);
        foreach ($guids[0] as $guid) {
            self::assertSame(self::TENANT, $guid, 'zero tenant id only');
        }
        preg_match_all('/header\.from=([A-Za-z0-9.-]+)|smtp\.mailfrom=([A-Za-z0-9.-]+)|header\.d=([A-Za-z0-9.-]+)/', $json, $domains);
        foreach ([...$domains[1], ...$domains[2], ...$domains[3]] as $domain) {
            self::assertTrue($domain === '' || $domain === 'none' || str_ends_with($domain, '.example'), $domain);
        }
    }

    public function testTheProbesOfTheContractArePresent(): void
    {
        $names = [];
        foreach (self::probes() as [$probe]) {
            $names[] = $probe['probe'];
        }
        foreach (['P-1', 'P-2', 'P-4'] as $required) {
            self::assertContains($required, $names);
        }
    }

    /**
     * P-3 (waived, residual risk): what the evaluator would answer if Exchange's header firewall let the forged
     * organization headers of the probe `.eml` through untouched.
     */
    public function testP3ForgedHeadersIfTheFirewallFailed(): void
    {
        $raw     = (string) file_get_contents(self::directory() . '/P-3-forged-org-headers.eml');
        $parsed  = ImapMessageParser::headers(substr($raw, 0, (int) strpos($raw, "\n\n")));
        $headers = [];
        foreach ($parsed as $name => $values) {
            foreach ($values as $value) {
                $headers[] = ['name' => $name, 'value' => $value];
            }
        }
        $from = ImapMessageParser::addresses($parsed['from'][0] ?? null)[0]['address'] ?? '';
        self::assertSame('p3-probe@fabrikam.example', $from);
        $mailbox   = new GraphMailbox('probe', self::TENANT, GraphApiMock::CLIENT_A, new GraphSecret('REDACTED-TEST-probe'), 'shared@contoso.example');
        $evaluator = new InternalSenderEvaluator(new MemoryAcceptedDomains([self::TENANT => ['contoso.example']]), new InternalSenderOptions(true));

        // The probe as sent: an outside From domain is never accepted, whatever the stamps say.
        $message = ['from' => ['emailAddress' => ['address' => $from]], 'internetMessageHeaders' => $headers] + InternalSenderEvaluatorTest::DELIVERY;
        self::assertSame(InternalSenderReason::FromDomainNotAccepted, $evaluator->evaluate(...InternalSenderEvaluatorTest::args($mailbox, $message, false))->reason);

        // Residual risk: forged stamps that survived with a spoofed accepted-domain From would be internal. Only
        // Exchange's header firewall (it strips and re-stamps them: P-2 and P-4 show Anonymous / Incoming on mail
        // from outside) stands between them; such a From from outside normally fails DMARC and is quarantined.
        $spoofed = ['from' => ['emailAddress' => ['address' => 'alice@contoso.example']], 'internetMessageHeaders' => $headers] + InternalSenderEvaluatorTest::DELIVERY;
        self::assertTrue($evaluator->evaluate(...InternalSenderEvaluatorTest::args($mailbox, $spoofed, false))->isInternal());

        // What Exchange delivers instead (the firewall re-stamps): never internal.
        $restamped = ['from' => ['emailAddress' => ['address' => 'alice@contoso.example']], 'internetMessageHeaders' => InternalSenderEvaluatorTest::stamps(['x-ms-exchange-organization-authas' => 'Anonymous', 'x-ms-exchange-organization-messagedirectionality' => 'Incoming'])] + InternalSenderEvaluatorTest::DELIVERY;
        self::assertSame(InternalSenderReason::StampNotInternal, $evaluator->evaluate(...InternalSenderEvaluatorTest::args($mailbox, $restamped, false))->reason);
    }
}
