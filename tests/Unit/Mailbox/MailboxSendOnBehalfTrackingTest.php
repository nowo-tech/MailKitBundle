<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox;

use Closure;
use Doctrine\DBAL\Exception;
use InvalidArgumentException;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSender;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSendOptions;
use Nowo\MailKitBundle\Mailbox\Engine\OutgoingExtras;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxSendFailed;
use Nowo\MailKitBundle\Mailbox\Html\MailHtmlSanitizer;
use Nowo\MailKitBundle\Mailbox\Html\RemoteImages;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Command\MailboxPurgeCommand;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Tracking\LinkErasingTrackingPersonalData;
use Nowo\MailKitBundle\Mailbox\Port\MailboxSignatureProviderInterface;
use Nowo\MailKitBundle\Mailbox\Port\MailboxTrackingPolicyInterface;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxTrackingCandidate;
use Nowo\MailKitBundle\Mailbox\Value\MessageOrigin;
use Nowo\MailKitBundle\Mailbox\Value\OnBehalfOf;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingKind;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingMailboxMail;
use Nowo\MailKitBundle\Mailbox\Value\ProviderMessageId;
use Nowo\MailKitBundle\Mailbox\Value\SyncedMessage;
use Nowo\MailKitBundle\Sender\MailAddress;
use Nowo\MailKitBundle\Tests\Support\HostTrackingPolicy;
use Nowo\MailKitBundle\Tests\Support\MailboxGraphFake;
use Nowo\MailKitBundle\Tests\Support\MailboxHarness;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use Nowo\MailKitBundle\Tests\Support\ShortLinkRewriter;
use Nowo\MailKitBundle\Tests\Support\TrackingStoreTrait;
use Nowo\MailKitBundle\Tracking\ConfiguredTrackableLinkFilter;
use Nowo\MailKitBundle\Tracking\CredentialLinkDetector;
use Nowo\MailKitBundle\Tracking\EmailTracker;
use Nowo\MailKitBundle\Tracking\HtmlLinkTracker;
use Nowo\MailKitBundle\Tracking\Store\TrackingStore;
use Nowo\MailKitBundle\Tracking\TrackingDecision;
use Nowo\MailKitBundle\Tracking\TrackingTokenSigner;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Response\MockResponse;

use function end;
use function hash;
use function iconv_mime_decode;
use function json_decode;
use function json_encode;
use function mb_strlen;
use function mb_substr;
use function preg_match;
use function quoted_printable_decode;
use function str_repeat;
use function substr;
use function trim;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 2.11.0 (D-20261129-15, Beacon spec 254 FR-022): a delegated-mailbox send written on the owner's behalf (writer
 * recorded, signature hook, writer header, the writer on the sent copy, GDPR export / erasure) and the opt-in open /
 * click tracking of mailbox sends (host policy, MailKit's tracker, one tracking row per key). SQLite with the fake Graph;
 * fake tokens and a runtime-built tracking key only.
 */
final class MailboxSendOnBehalfTrackingTest extends TestCase
{
    use MailboxHarness;
    use TrackingStoreTrait;

    private const KEY = 'team-reply-000001';

    private const HTML = '<html><body><p>Hello</p><a href="https://app.example.com/issues/7">Issue</a></body></html>';

    private MailboxId $ana;

    private TrackingStore $tracking;

    private TrackingTokenSigner $signer;

    private ShortLinkRewriter $rewriter;

    /** @var list<MailboxTrackingCandidate> */
    private array $asked = [];

    private ?TrackingDecision $decision = null;

    private ?string $signature = 'Ana Ruiz, Support team';

    protected function setUp(): void
    {
        $this->tracking = $this->trackingStore(logger: new RecordingLogger());
        $this->signer   = new TrackingTokenSigner(str_repeat('t', 40));
        $this->rewriter = new ShortLinkRewriter();
        $this->harness(sendOptions: new MailboxSendOptions(staleClaimSeconds: 120), tracker: $this->tracker(null));
        $this->ana = new MailboxId('mbx-ana');
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox', 'sentitems']));
        $this->mailboxStore->insertMailbox($this->ana, MailboxProvider::Graph);
        $this->graph->messages['orig-1'] = MailboxGraphFake::message('orig-1');
        $this->decision                  = TrackingDecision::track('contact-7', 'org-1');
        $this->sender                    = $this->sender();
    }

    public function testANewMessageOnBehalfIsSignedTrackedRecordedAndCarriesTheWriterOnItsSentCopy(): void
    {
        $mail = $this->mail(html: self::HTML, text: 'See https://app.example.com/issues/7');
        $sent = $this->sender->send($this->ana, $mail);

        self::assertSame(self::KEY, $sent->idempotencyKey);
        self::assertNotNull($sent->trackingSendId);
        self::assertSame($this->signer->sendIdFor("mbx-ana\n" . self::KEY), $sent->trackingSendId);
        $stats = $this->tracking->find($sent->trackingSendId);
        self::assertSame(['contact-7', 'org-1', 'crm_reply'], [$stats?->recipientId, $stats?->tenant, $stats?->templateId]);

        self::assertCount(1, $this->asked);
        self::assertSame(['mbx-ana', OutgoingKind::New, 'pedro@example.org', 'crm_reply', 'u-1'], [$this->asked[0]->mailbox->value, $this->asked[0]->kind, $this->asked[0]->recipient, $this->asked[0]->templateId, $this->asked[0]->onBehalfOf?->id]);

        $mime = quoted_printable_decode($this->graph->mime['DRAFT-1']);
        self::assertStringContainsString('From: ana@example.com', $mime, 'the From stays the mailbox');
        self::assertStringNotContainsString('Sender:', $mime);
        self::assertStringContainsString('X-Sent-On-Behalf-Of: Ana Ruiz', $mime);
        self::assertStringContainsString('See https://app.example.com/s/', $mime, 'the text gets the tracking URL');
        self::assertStringContainsString("\r\n\r\nAna Ruiz, Support team\r\n--", $mime, 'the text signature');
        self::assertStringContainsString('<p>Ana Ruiz, Support team</p>', $mime, 'the HTML signature');
        self::assertSame(1, preg_match('~<img src="https://app\.example\.com/e/o/([A-Za-z0-9_-]{48})\.gif"~', $mime, $m), 'the pixel survives (added after the sanitiser)');
        self::assertSame($sent->trackingSendId, $this->signer->verify($m[1]));
        self::assertStringNotContainsString('href="https://app.example.com/issues/7"', $mime, 'the link is rewritten');

        // The writer is recorded and travels on the sent copy.
        self::assertSame([], $this->drain());
        $copy = $this->ports->stored['mbx-ana' . "\n" . 'DRAFT-1'];
        self::assertSame(MessageOrigin::SentCopy, $copy->origin);
        self::assertEquals(new OnBehalfOf('u-1', 'Ana Ruiz'), $copy->onBehalfOf);

        // A replay answers the same receipt and stores no second tracking row.
        $again = $this->sender->send($this->ana, $mail);
        self::assertTrue($again->replayed);
        self::assertSame($sent->trackingSendId, $again->trackingSendId);
        self::assertSame(1, (int) $this->trackingDb()->fetchOne('SELECT COUNT(*) FROM mail_kit_tracking_send'));

        // GDPR: export, then erasure (idempotent); the copy delivered later no longer names the writer.
        $export = $this->mailboxStore->exportWriter('u-1');
        self::assertSame([['mailbox_id' => 'mbx-ana', 'idempotency_key' => self::KEY, 'name' => 'Ana Ruiz', 'recorded_at' => '2026-11-23T12:00:00+00:00', 'provider_message_id' => 'DRAFT-1']], $export);
        self::assertSame([], $this->mailboxStore->exportWriter('U-1'), 'exact match');
        self::assertSame(1, $this->mailboxStore->eraseWriter('u-1'));
        self::assertSame(0, $this->mailboxStore->eraseWriter('u-1'));
        self::assertNull($this->mailboxStore->writerOfSentMessage($this->ana, 'DRAFT-1'));
    }

    public function testAReplyOnBehalfSetsTheHeaderAtCreationAndTheTrackedBodyOnTheDraft(): void
    {
        $sent = $this->sender->send($this->ana, $this->mail(OutgoingKind::Reply, html: '<p>Thanks</p>', name: 'Zoë Núñez'));

        $create = $this->graph->matching('/createReply', 'POST')[0];
        $body   = json_decode($create['raw'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([['name' => 'X-Sent-On-Behalf-Of', 'value' => '=?utf-8?Q?Zo=C3=AB_N=C3=BA=C3=B1ez?=']], $body['message']['internetMessageHeaders']);
        $patch = $this->graph->patches['DRAFT-1'][0]['body'];
        self::assertSame('html', $patch['contentType']);
        self::assertStringContainsString('<p>Thanks</p><p>Ana Ruiz, Support team</p><img src="https://app.example.com/e/o/', $patch['content']);
        self::assertNotNull($sent->trackingSendId);
    }

    public function testALongNonAsciiWriterNameIsOneHeaderLineOnEveryReplyKind(): void
    {
        $name = str_repeat('María José Núñez Íñiguez ', 4) . 'Ñ';
        self::assertGreaterThanOrEqual(100, mb_strlen($name));
        foreach ([OutgoingKind::Reply, OutgoingKind::ReplyAll, OutgoingKind::Forward] as $i => $kind) {
            $this->sender->send($this->ana, $this->mail($kind, key: 'long-name-key-00' . $i, html: '<p>Hi</p>', name: mb_substr($name, 0, 120)));
        }
        foreach (['/createReply', '/createReplyAll', '/createForward'] as $action) {
            $raw = $this->graph->matching($action, 'POST');
            $raw = end($raw);
            self::assertIsArray($raw);
            self::assertStringNotContainsString('\r', $raw['raw']);
            self::assertStringNotContainsString('\n', $raw['raw']);
            $header = json_decode($raw['raw'], true, 512, JSON_THROW_ON_ERROR)['message']['internetMessageHeaders'][0];
            self::assertDoesNotMatchRegularExpression('/[\r\n]/', $header['value']);
            self::assertSame(trim(mb_substr($name, 0, 120)), iconv_mime_decode($header['value'], 0, 'UTF-8'));
        }

        // Off by default: a reply draft is created without the header; a new message still carries it in its MIME.
        $this->sender = $this->sender(replies: false);
        $this->sender->send($this->ana, $this->mail(OutgoingKind::Reply, key: 'no-reply-header-01', html: '<p>Hi</p>'));
        $create = $this->graph->matching('/createReply', 'POST');
        self::assertSame('{}', end($create)['raw'] ?? null);
        $this->sender->send($this->ana, $this->mail(key: 'no-reply-header-02', html: '<p>Hi</p>'));
        self::assertStringContainsString('X-Sent-On-Behalf-Of: Ana Ruiz', $this->graph->mime['DRAFT-5']);
    }

    public function testAFailedKeyForgetsItsTrackingRowAndTheSignatureIsAppendedAfterTheSanitiser(): void
    {
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && $path === '/v1.0/me/messages'
            ? MailboxGraphFake::json(['error' => ['code' => 'ErrorInvalidRecipients']], 400)
            : null;

        try {
            $this->sender->send($this->ana, $this->mail(html: self::HTML));
            self::fail('Refused.');
        } catch (MailboxSendFailed) {
        }
        self::assertSame(0, (int) $this->trackingDb()->fetchOne('SELECT COUNT(*) FROM mail_kit_tracking_send'), 'ZFX-L1');
        $this->graph->override = null;

        // ZFX-L4: unbalanced host markup cannot swallow the signature.
        $this->decision = TrackingDecision::none();
        $this->sender->send($this->ana, $this->mail(key: 'team-reply-000002', html: '<div><p>Hi <b>there', writer: true, template: null));
        self::assertMatchesRegularExpression('~</div><p>Ana Ruiz, Support team</p>~', quoted_printable_decode($this->graph->mime['DRAFT-1']));
    }

    public function testTrackingNeverPushesAMessageOverTheLimitsAndTheSignatureIsCounted(): void
    {
        $options      = new MailboxSendOptions(staleClaimSeconds: 120, maxHtmlBytes: 1100);
        $this->sender = $this->sender(options: $options);
        $html         = '<p>' . str_repeat('a', 900) . '</p><a href="https://app.example.com/issues/7">Issue</a>';
        $sent         = $this->sender->send($this->ana, $this->mail(html: $html, writer: false, template: 'crm_reply'));
        self::assertNull($sent->trackingSendId, 'the pixel would exceed max_html_bytes: sent untracked');
        self::assertSame(0, (int) $this->trackingDb()->fetchOne('SELECT COUNT(*) FROM mail_kit_tracking_send'));
        self::assertStringNotContainsString('/e/o/', quoted_printable_decode($this->graph->mime['DRAFT-1']));

        $this->expectException(InvalidArgumentException::class);
        $this->sender->send($this->ana, $this->mail(key: 'team-reply-000002', html: '<p>' . str_repeat('a', 1080) . '</p>'));
    }

    public function testTheSentCopyAndASentItemsSweepNeverKeepOurPixelOrTrackedLinks(): void
    {
        $sent                                     = $this->sender->send($this->ana, $this->mail(html: self::HTML));
        $tracked                                  = 'https://app.example.com/s/' . substr((string) $sent->trackingSendId, 0, 8) . '-1';
        $body                                     = '<p>Hello</p><a href="' . $tracked . '">Issue</a><img src="https://app.example.com/e/o/' . str_repeat('A', 48) . '.gif" width="1" height="1"><img src="https://cdn.example.net/logo.png">';
        $this->graph->messages['DRAFT-1']['body'] = ['contentType' => 'html', 'content' => $body];
        self::assertSame([], $this->drain());
        $copy = $this->ports->stored['mbx-ana' . "\n" . 'DRAFT-1'];
        self::assertStringNotContainsString('/e/o/', (string) $copy->html, 'our pixel is gone (request item 4)');
        self::assertStringNotContainsString($tracked, (string) $copy->html);
        self::assertStringContainsString('href="https://app.example.com/issues/7"', (string) $copy->html);
        self::assertStringContainsString('cdn.example.net', (string) $copy->html, 'other images are the sink\'s business');
        self::assertSame(1, $copy->remoteImagesBlocked);

        // The same message reached again by a Sent Items sweep.
        unset($this->ports->stored["mbx-ana\nDRAFT-1"]);
        $this->graph->delta['sentitems'] = [[['id' => 'DRAFT-1']]];
        $this->engine->start($this->ana);
        self::assertSame([], $this->drain());
        $swept = $this->ports->stored['mbx-ana' . "\n" . 'DRAFT-1'];
        self::assertSame('sentitems', $swept->folder->key);
        self::assertStringNotContainsString('/e/o/', (string) $swept->html);
        self::assertStringContainsString('href="https://app.example.com/issues/7"', (string) $swept->html);

        // ZFX-V-M1: after the send row is purged the links are still restored (kept for tracking.retention), also in a
        // reply of the recipient quoting the message in the inbox, which loses our pixel too.
        $this->mailboxStore->purgeSends($this->clock->now()->getTimestamp() + 1);
        self::assertSame(1, (int) $this->mailboxConnection->fetchOne('SELECT COUNT(*) FROM mail_kit_mailbox_send_link'));
        $this->graph->messages['reply-1'] = MailboxGraphFake::message('reply-1', ['body' => ['contentType' => 'html', 'content' => '<p>Thanks!</p><blockquote>' . $body . '</blockquote>']]);
        $this->graph->after['inbox']      = [['id' => 'reply-1']];
        $this->engine->sweep($this->ana);
        self::assertSame([], $this->drain());
        $reply = $this->ports->stored['mbx-ana' . "\n" . 'reply-1'];
        self::assertStringNotContainsString('/e/o/', (string) $reply->html);
        self::assertStringNotContainsString($tracked, (string) $reply->html);
        self::assertStringContainsString('href="https://app.example.com/issues/7"', (string) $reply->html);
        self::assertSame([], $this->mailboxStore->linksFor($this->ana, []));
        self::assertSame([], $this->mailboxStore->linksFor(new MailboxId('mbx-bob'), [$tracked]), 'scoped to the mailbox');

        // The tracking erasure of the recipient deletes the links (ZFX-V-L2); the retention purge too.
        $erasing = new LinkErasingTrackingPersonalData($this->tracking, $this->tracking, $this->mailboxStore);
        self::assertSame(1, $erasing->eraseRecipient('contact-7'));
        self::assertSame([], $erasing->exportRecipient('contact-7'));
        self::assertSame(0, (int) $this->mailboxConnection->fetchOne('SELECT COUNT(*) FROM mail_kit_mailbox_send_link'));
        self::assertSame(0, $this->mailboxStore->forgetTrackedLinks([]));
        $this->sender->send($this->ana, $this->mail(key: 'team-reply-000009', html: self::HTML));
        self::assertSame(0, $this->mailboxStore->purgeTrackedLinks($this->clock->now()->getTimestamp()));
        self::assertSame(1, $this->mailboxStore->purgeTrackedLinks($this->clock->now()->getTimestamp() + 1));

        // ZGM-I4: in batches of sends (here 2), one DELETE per send; newer rows are kept.
        foreach (['k-1' => 10, 'k-2' => 10, 'k-3' => 10, 'k-4' => 99] as $key => $recorded) {
            foreach ([1, 2] as $position) {
                $this->mailboxConnection->insert('mail_kit_mailbox_send_link', ['mailbox_id' => 'mbx-ana', 'idempotency_key' => $key, 'position' => $position, 'tracked_hash' => 'h', 'tracked_url' => 'u', 'original_url' => 'o', 'send_id' => 's-' . $key, 'recorded_at' => $recorded]);
            }
        }
        self::assertSame(6, $this->mailboxStore->purgeTrackedLinks(50, 2));
        self::assertSame(['k-4'], $this->mailboxConnection->fetchFirstColumn('SELECT DISTINCT idempotency_key FROM mail_kit_mailbox_send_link'));
        self::assertSame(0, $this->mailboxStore->purgeTrackedLinks(50, 2));
        // ZGQ-I2: a batch of 0 (or less) is one row at a time, never an endless loop; ZGQ-I3: oldest first.
        $this->mailboxConnection->insert('mail_kit_mailbox_send_link', ['mailbox_id' => 'mbx-ana', 'idempotency_key' => 'k-5', 'position' => 1, 'tracked_hash' => 'h', 'tracked_url' => 'u', 'original_url' => 'o', 'send_id' => 's-k-5', 'recorded_at' => 20]);
        self::assertSame(3, $this->mailboxStore->purgeTrackedLinks(100, 0));
        self::assertSame(0, (int) $this->mailboxConnection->fetchOne('SELECT COUNT(*) FROM mail_kit_mailbox_send_link'));
        // ZGR-I1: rows still read but no longer deletable (a concurrent purge under REPEATABLE READ, simulated by a
        // trigger that ignores the deletes) end the purge instead of looping forever.
        foreach (['k-6', 'k-7'] as $key) {
            $this->mailboxConnection->insert('mail_kit_mailbox_send_link', ['mailbox_id' => 'mbx-ana', 'idempotency_key' => $key, 'position' => 1, 'tracked_hash' => 'h', 'tracked_url' => 'u', 'original_url' => 'o', 'send_id' => 's-' . $key, 'recorded_at' => 30]);
        }
        $this->mailboxConnection->executeStatement('CREATE TRIGGER keep_links BEFORE DELETE ON mail_kit_mailbox_send_link BEGIN SELECT RAISE(IGNORE); END');
        self::assertSame(0, $this->mailboxStore->purgeTrackedLinks(100, 1));
        $this->mailboxConnection->executeStatement('DROP TRIGGER keep_links');
        self::assertSame(2, $this->mailboxStore->purgeTrackedLinks(100, 1));
    }

    public function testUntrackHandlesEveryRemoteImagesMode(): void
    {
        $tracker = $this->tracker(null);
        $links   = ['https://app.example.com/s/x-1' => 'https://app.example.com/a?b=1&c=2'];
        $html    = '<p><img src="https://APP.example.com/e/o/T.gif"><img data-mail-kit-remote-src=\'https://app.example.com/e/o/U.gif\'><img alt="x"><img src="https://app.example.com/other.gif"><a href=\'https://app.example.com/s/x-1\'>a</a><a href="https://elsewhere.example/">b</a></p>';
        $clean   = $tracker->untrack($html, 'see https://app.example.com/s/x-1', $links);
        self::assertSame('<p><img alt="x"><img src="https://app.example.com/other.gif"><a href="https://app.example.com/a?b=1&amp;c=2">a</a><a href="https://elsewhere.example/">b</a></p>', $clean['html']);
        self::assertSame('see https://app.example.com/a?b=1&c=2', $clean['text']);
        self::assertSame(['html' => null, 'text' => 't'], $tracker->untrack(null, 't', []));
        // ZGA-L1: unquoted, srcset, proxied pixels go too; an unquoted tracked href gets its original URL back.
        $html = '<p><IMG SRC=https://app.example.com/e/o/T.gif alt=x><picture><source srcset="https://app.example.com/e/o/T.gif 1x"><img src="https://cdn.example/a.png"></picture><img src="https://ci3.googleusercontent.com/meips/AB=s0#https://app.example.com/e/o/T.gif"><a href=https://app.example.com/s/x-1>a</a></p>';
        self::assertSame('<p><picture><img src="https://cdn.example/a.png"></picture><a href="https://app.example.com/a?b=1&amp;c=2">a</a></p>', $tracker->untrack($html, '', $links)['html']);
        // ZGA-I5: trailing punctuation of a text-body URL is also looked up without it.
        self::assertSame(['https://app.example.com/s/x-1.', 'https://app.example.com/s/x-1', 'https://app.example.com/s/y)', 'https://app.example.com/s/y'], $tracker->linkCandidates(null, 'see https://app.example.com/s/x-1. (or https://app.example.com/s/y)'));
        self::assertSame([], $tracker->linkCandidates('<p>none</p>', 'none'));
        self::assertSame('see https://app.example.com/a?b=1&c=2.', $tracker->untrack(null, 'see https://app.example.com/s/x-1.', $links)['text']);
        $broken = new EmailTracker(new HostTrackingPolicy(), $this->rewriter, new ConfiguredTrackableLinkFilter([]), new CredentialLinkDetector(), $this->signer, $this->tracking, new HtmlLinkTracker(), 'javascript:x');
        self::assertSame('<img src="https://app.example.com/e/o/T.gif">', $broken->untrack('<img src="https://app.example.com/e/o/T.gif">', '', [])['html'], 'no valid base: nothing is recognised');
    }

    public function testALinkTableFailureSendsUntracked(): void
    {
        $this->mailboxConnection->executeStatement('DROP TABLE mail_kit_mailbox_send_link');
        $sent = $this->sender->send($this->ana, $this->mail(html: self::HTML));
        self::assertNull($sent->trackingSendId);
        self::assertSame(0, (int) $this->trackingDb()->fetchOne('SELECT COUNT(*) FROM mail_kit_tracking_send'));
        self::assertTrue($this->log->has('the tracked links could not be recorded'));
        // Untracked sends need no table; the purge and disconnect skip it.
        $this->decision = TrackingDecision::none();
        self::assertNull($this->sender->send($this->ana, $this->mail(key: 'team-reply-000002', html: self::HTML))->trackingSendId);
        self::assertSame([], $this->mailboxStore->linksFor($this->ana, ['https://app.example.com/s/x-1']));
        self::assertSame(0, $this->mailboxStore->forgetTrackedLinks(['0123']));
        self::assertSame(0, $this->mailboxStore->purgeTrackedLinks(1));
        $this->mailboxStore->purgeSends($this->clock->now()->getTimestamp() + 1);
        self::assertGreaterThan(0, $this->mailboxStore->deleteMailbox($this->ana));
    }

    public function testWithoutAHeaderNameAReplyOnBehalfCreatesItsDraftAsBefore(): void
    {
        $this->sender = $this->sender(header: null, policy: false, signatures: false);
        $sent         = $this->sender->send($this->ana, $this->mail(OutgoingKind::Reply, html: '<p>Thanks</p>'));

        self::assertSame('{}', $this->graph->matching('/createReply', 'POST')[0]['raw']);
        self::assertSame('<p>Thanks</p>', $this->graph->patches['DRAFT-1'][0]['body']['content']);
        self::assertNull($sent->trackingSendId);
        self::assertSame(self::KEY, $sent->idempotencyKey);
        self::assertSame([], $this->asked);
        self::assertSame('mbx-ana', $this->mailboxStore->exportWriter('u-1')[0]['mailbox_id']);
    }

    public function testAMessageWithoutWriterIsNeitherSignedNorRecorded(): void
    {
        $this->decision = TrackingDecision::none();
        $sent           = $this->sender->send($this->ana, $this->mail(html: self::HTML, writer: false));

        $mime = quoted_printable_decode($this->graph->mime['DRAFT-1']);
        self::assertStringNotContainsString('X-Sent-On-Behalf-Of', $mime);
        self::assertStringNotContainsString('Support team', $mime);
        self::assertStringContainsString('href="https://app.example.com/issues/7"', $mime);
        self::assertNull($sent->trackingSendId);
        self::assertSame(0, (int) $this->mailboxConnection->fetchOne('SELECT COUNT(*) FROM mail_kit_mailbox_send_writer'));
        self::assertSame([], $this->drain());
        self::assertNull($this->ports->stored['mbx-ana' . "\n" . 'DRAFT-1']->onBehalfOf);
    }

    public function testOnlyOneRecipientWithAnHtmlBodyAndAnAllowedTemplateReachesThePolicy(): void
    {
        $two = $this->sender->send($this->ana, $this->mail(html: self::HTML, cc: [new MailAddress('boss@example.org')]));
        self::assertNull($two->trackingSendId);
        $text = $this->sender->send($this->ana, $this->mail(key: 'team-reply-000002'));
        self::assertNull($text->trackingSendId);
        $security = $this->sender->send($this->ana, $this->mail(key: 'team-reply-000003', html: self::HTML, template: 'password_reset'));
        self::assertNull($security->trackingSendId);
        self::assertSame([], $this->asked, 'the policy is never asked for these');
        self::assertSame(0, (int) $this->trackingDb()->fetchOne('SELECT COUNT(*) FROM mail_kit_tracking_send'));
    }

    public function testAFailingPolicyOrAMissingTrackerSendsUntracked(): void
    {
        $this->sender = $this->sender(policy: static fn (): TrackingDecision => throw new RuntimeException('policy down'));
        $sent         = $this->sender->send($this->ana, $this->mail(html: self::HTML));
        self::assertNull($sent->trackingSendId);
        self::assertStringContainsString('href="https://app.example.com/issues/7"', quoted_printable_decode($this->graph->mime['DRAFT-1']));
        self::assertTrue($this->log->has('Mail tracking policy failed'));

        $this->sender = new MailboxSender($this->engine, $this->mailboxStore, $this->bus, new MailboxSendOptions(), $this->clock, $this->log, null, $this->policy());
        self::assertNull($this->sender->send($this->ana, $this->mail(key: 'team-reply-000002', html: self::HTML))->trackingSendId);
    }

    public function testARetryOfAReleasedKeyReusesItsTrackingRowAndADecisionChangeRemovesIt(): void
    {
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && $path === '/v1.0/me/messages'
            ? MailboxGraphFake::json(['error' => ['code' => 'ErrorServerBusy']], 503)
            : null;

        try {
            $this->sender->send($this->ana, $this->mail(html: self::HTML));
            self::fail('Transient.');
        } catch (MailboxProviderFailure) {
        }
        $id = $this->signer->sendIdFor("mbx-ana\n" . self::KEY);
        self::assertNotNull($this->tracking->find($id), 'stored by the first attempt');
        $this->graph->override = null;

        $sent = $this->sender->send($this->ana, $this->mail(html: self::HTML));
        self::assertSame($id, $sent->trackingSendId);
        self::assertSame(1, (int) $this->trackingDb()->fetchOne('SELECT COUNT(*) FROM mail_kit_tracking_send'));
        self::assertCount(2, $this->asked);

        // Another key: tracked by its first attempt, then the policy says no on the retry: the row goes.
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && $path === '/v1.0/me/messages'
            ? MailboxGraphFake::json(['error' => ['code' => 'ErrorServerBusy']], 503)
            : null;

        try {
            $this->sender->send($this->ana, $this->mail(key: 'team-reply-000002', html: self::HTML));
            self::fail('Transient.');
        } catch (MailboxProviderFailure) {
        }
        $other = $this->signer->sendIdFor("mbx-ana\nteam-reply-000002");
        self::assertNotNull($this->tracking->find($other));
        $this->graph->override = null;
        $this->decision        = TrackingDecision::none();
        self::assertNull($this->sender->send($this->ana, $this->mail(key: 'team-reply-000002', html: self::HTML))->trackingSendId);
        self::assertNull($this->tracking->find($other));
    }

    public function testThePixelOnlyDecisionKeepsTheTextAndTheLinks(): void
    {
        $this->decision = TrackingDecision::track('contact-7', null, true, false);
        $sent           = $this->sender->send($this->ana, $this->mail(html: self::HTML, text: 'See https://app.example.com/issues/7'));
        $mime           = quoted_printable_decode($this->graph->mime['DRAFT-1']);
        self::assertNotNull($sent->trackingSendId);
        self::assertStringContainsString('See https://app.example.com/issues/7', $mime);
        self::assertStringContainsString('href="https://app.example.com/issues/7"', $mime);
        self::assertStringContainsString('<img src="https://app.example.com/e/o/', $mime);
    }

    public function testTheSignatureHookIsValidatedBeforeTheClaim(): void
    {
        $this->signature = "Ana\r\nSupport <team> & co";
        $this->sender->send($this->ana, $this->mail(html: '<p>Hi</p>', text: '', writer: true));
        $mime = quoted_printable_decode($this->graph->mime['DRAFT-1']);
        self::assertStringContainsString("Ana\r\nSupport <team> & co", $mime, 'the text is the signature alone');
        self::assertMatchesRegularExpression('~<p>Ana<br\s*/?>\s*Support &lt;team&gt; &amp; co</p>~', $mime);

        $this->signature = null;
        $this->sender->send($this->ana, $this->mail(key: 'team-reply-000002', html: '<p>Hi</p>'));
        self::assertStringNotContainsString('Support', quoted_printable_decode($this->graph->mime['DRAFT-2']));

        foreach (["bad\0signature", str_repeat('s', 1001), ''] as $bad) {
            $this->signature = $bad;

            try {
                $this->sender->send($this->ana, $this->mail(key: 'team-reply-000003', html: '<p>Hi</p>'));
                self::fail('Refused.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('signature provider', $e->getMessage());
            }
        }
        self::assertNull($this->mailboxStore->sendRow($this->ana, 'team-reply-000003'), 'nothing was claimed');
    }

    public function testWithoutTheWriterTableSendsOnBehalfFailBeforeTheProviderAndEverythingElseKeepsWorking(): void
    {
        $this->mailboxConnection->executeStatement('DROP TABLE mail_kit_mailbox_send_writer');
        $sent = $this->sender->send($this->ana, $this->mail(html: '<p>Hi</p>', writer: false));
        self::assertSame([], $this->drain());
        self::assertNull($this->ports->stored['mbx-ana' . "\n" . 'DRAFT-1']->onBehalfOf);
        self::assertFalse($sent->replayed);

        try {
            $this->sender->send($this->ana, $this->mail(key: 'team-reply-000002', html: '<p>Hi</p>'));
            self::fail('No table.');
        } catch (Exception $e) {
        }
        self::assertSame('released', $this->mailboxStore->sendRow($this->ana, 'team-reply-000002')['status']->value ?? null);
        self::assertSame(['DRAFT-1'], $this->graph->drafts, 'nothing reached the provider');

        self::assertSame(0, $this->mailboxStore->eraseWriter('u-1'));
        self::assertSame([], $this->mailboxStore->exportWriter('u-1'));
        self::assertSame(2, $this->mailboxStore->purgeSends($this->clock->now()->getTimestamp() + 1));
        self::assertGreaterThan(0, $this->mailboxStore->deleteMailbox($this->ana));
        self::assertStringContainsString('mail_kit_mailbox_send_writer', $this->mailboxStore->missingTablesSql()[0], 'the schema command creates it');
    }

    public function testTheWriterOfASentMessageOutlivesTheSendPurgeUntilTheMessageOrTheMailboxGoes(): void
    {
        $this->sender->send($this->ana, $this->mail(html: '<p>Hi</p>'));
        // A failed send never left: its writer goes with its row; an unknown one may have left: kept (ZFX-V-L1), unless it
        // has no provider id — nothing could ever match it again (ZGA-L4), like a sent one without an id.
        foreach (['failed-key-000001' => ['failed', null, 'u-2'], 'unknown-key-00001' => ['unknown', 'DRAFT-X', 'u-3'], 'unknown-key-00002' => ['unknown', null, 'u-4'], 'sent-key-00000001' => ['sent', null, 'u-5']] as $key => [$status, $id, $writer]) {
            $this->mailboxConnection->insert('mail_kit_mailbox_send', ['mailbox_id' => 'mbx-ana', 'idempotency_key' => $key, 'payload_hash' => 'h', 'status' => $status, 'claim_token' => 't', 'provider_message_id' => $id, 'attempts' => 1, 'row_version' => 0, 'claimed_at' => 0, 'updated_at' => 0]);
            $this->mailboxConnection->insert('mail_kit_mailbox_send_writer', ['mailbox_id' => 'mbx-ana', 'idempotency_key' => $key, 'writer_id' => $writer, 'writer_name' => 'Old', 'recorded_at' => 1]);
        }
        $later = $this->clock->now()->getTimestamp() + 1;
        self::assertSame(5, $this->mailboxStore->purgeSends($later));
        self::assertSame(0, $this->mailboxStore->purgeSends($later), 'idempotent: the kept writer is not counted');
        self::assertSame([['mailbox_id' => 'mbx-ana', 'idempotency_key' => self::KEY, 'name' => 'Ana Ruiz', 'recorded_at' => '2026-11-23T12:00:00+00:00', 'provider_message_id' => 'DRAFT-1']], $this->mailboxStore->exportWriter('u-1'), 'kept with the sent message id');
        self::assertSame([], $this->mailboxStore->exportWriter('u-2'));
        self::assertSame('DRAFT-X', $this->mailboxStore->exportWriter('u-3')[0]['provider_message_id']);
        self::assertSame([], $this->mailboxStore->exportWriter('u-4'), 'unknown without a provider id: deleted with its row (ZGA-L4)');
        self::assertSame([], $this->mailboxStore->exportWriter('u-5'), 'sent without a provider id: deleted with its row');

        self::assertSame(0, $this->mailboxStore->forgetWriterOfMessage($this->ana, 'DRAFT-9'));
        self::assertSame(0, $this->mailboxStore->forgetWriterOfMessage(new MailboxId('mbx-bob'), 'DRAFT-1'));
        self::assertSame(1, $this->mailboxStore->forgetWriterOfMessage($this->ana, 'DRAFT-1'), 'the message was deleted from the mailbox');

        // While the send row exists the message is found through it; the retention purge and disconnect delete too.
        $this->sender->send($this->ana, $this->mail(key: 'team-reply-000002', html: '<p>Hi</p>'));
        self::assertSame(1, $this->mailboxStore->forgetWriterOfMessage($this->ana, 'DRAFT-2'));
        $this->sender->send($this->ana, $this->mail(key: 'team-reply-000003', html: '<p>Hi</p>'));
        self::assertSame(1, $this->mailboxStore->purgeWriters($this->clock->now()->getTimestamp()), 'the unknown writer with a provider id recorded long ago');
        self::assertSame(1, $this->mailboxStore->purgeWriters($later));
        $this->sender->send($this->ana, $this->mail(key: 'team-reply-000004', html: '<p>Hi</p>'));
        $this->mailboxStore->deleteMailbox($this->ana);
        self::assertSame(0, (int) $this->mailboxConnection->fetchOne('SELECT COUNT(*) FROM mail_kit_mailbox_send_writer'));

        $this->mailboxConnection->executeStatement('DROP TABLE mail_kit_mailbox_send_writer');
        self::assertSame(0, $this->mailboxStore->purgeWriters($later));
        self::assertSame(0, $this->mailboxStore->forgetWriterOfMessage($this->ana, 'DRAFT-1'));
    }

    public function testThePurgeCommandDeletesWritersOnlyWithAWriterRetention(): void
    {
        $this->sender->send($this->ana, $this->mail(html: '<p>Hi</p>'));
        $this->clock->modify('+400 days');
        $kept = new CommandTester(new MailboxPurgeCommand($this->mailboxStore, 'P7D', $this->clock));
        $kept->execute([]);
        self::assertSame("1 send row(s) deleted.\n0 row(s) kept.\n", $kept->getDisplay());
        self::assertCount(1, $this->mailboxStore->exportWriter('u-1'));

        $purged = new CommandTester(new MailboxPurgeCommand($this->mailboxStore, 'P7D', $this->clock, null, 'P365D', 'P90D'));
        $purged->execute([]);
        self::assertSame("0 send row(s) deleted.\n1 writer row(s) deleted.\n0 tracked link row(s) deleted.\n0 row(s) kept.\n", $purged->getDisplay());
        self::assertSame([], $this->mailboxStore->exportWriter('u-1'));

        // ZGA-I3: the Gmail writer-retention warning is printed on every run, not only in the container-build log.
        $warned = new CommandTester(new MailboxPurgeCommand($this->mailboxStore, 'P7D', $this->clock, null, null, 'P90D', true));
        $warned->execute([]);
        self::assertSame(MailboxPurgeCommand::WRITER_RETENTION_WARNING . "\n0 send row(s) deleted.\n0 tracked link row(s) deleted.\n0 row(s) kept.\n", $warned->getDisplay());
    }

    public function testAnUnreadableStoredWriterIsIgnoredOnTheSentCopy(): void
    {
        $this->sender->send($this->ana, $this->mail(html: '<p>Hi</p>'));
        $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_send_writer SET writer_name = ' padded '");
        self::assertNull($this->mailboxStore->writerOfSentMessage($this->ana, 'DRAFT-1'));
        self::assertNull($this->mailboxStore->writerOfSentMessage($this->ana, 'DRAFT-9'));
        self::assertSame([], $this->drain());
        self::assertNull($this->ports->stored['mbx-ana' . "\n" . 'DRAFT-1']->onBehalfOf);
    }

    public function testValueObjectsAndTheUnchangedFingerprint(): void
    {
        foreach ([['', 'Ana'], [' u', 'Ana'], ['u', ''], ['u', "Ana\nRuiz"], [str_repeat('i', 129), 'Ana'], ['u', str_repeat('n', 121)], ["\xC3", 'Ana']] as [$id, $name]) {
            try {
                new OnBehalfOf($id, $name);
                self::fail('Refused: ' . $id . '/' . $name);
            } catch (InvalidArgumentException) {
            }
        }
        self::assertSame('u-1', OnBehalfOf::validId('u-1'));

        $plain = $this->mail(html: '<p>x</p>', writer: false);
        $old   = hash('sha256', json_encode([
            'new', null, [['pedro@example.org', 'Pedro']], [], [], 'Plan', hash('sha256', 'Hello'), hash('sha256', '<p>x</p>'), [],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        self::assertSame($old, $plain->fingerprint(), 'a message without writer or template keeps its 2.10 fingerprint');
        self::assertNotSame($plain->fingerprint(), $this->mail(html: '<p>x</p>', writer: false, template: 'a')->fingerprint());
        self::assertNotSame($this->mail(html: '<p>x</p>')->fingerprint(), $this->mail(html: '<p>x</p>', name: 'Other')->fingerprint());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('template id');
        $this->mail(template: "bad\ntemplate");
    }

    public function testExtrasHeaderAndSyncedMessageCopy(): void
    {
        self::assertNull((new OutgoingExtras('<p>x</p>'))->header());
        self::assertNull((new OutgoingExtras(null, 'Bad Header', 'Ana'))->header());
        self::assertSame(['name' => 'X-Writer', 'value' => 'Ana'], (new OutgoingExtras(null, 'X-Writer', 'Ana'))->header());

        $this->sender->send($this->ana, $this->mail(html: '<p>Hi</p>'));
        self::assertSame([], $this->drain());
        $copy = $this->ports->stored['mbx-ana' . "\n" . 'DRAFT-1'];
        self::assertInstanceOf(SyncedMessage::class, $copy);
        $plain = $copy->withOnBehalfOf(null);
        self::assertNull($plain->onBehalfOf);
        self::assertSame([$copy->id, $copy->subject, $copy->text, $copy->origin], [$plain->id, $plain->subject, $plain->text, $plain->origin]);
    }

    /**
     * @param (Closure(MailboxTrackingCandidate): TrackingDecision)|false|null $policy false = none
     */
    private function sender(?string $header = 'X-Sent-On-Behalf-Of', Closure|false|null $policy = null, bool $signatures = true, bool $replies = true, ?MailboxSendOptions $options = null): MailboxSender
    {
        return new MailboxSender(
            $this->engine,
            $this->mailboxStore,
            $this->bus,
            $options ?? new MailboxSendOptions(staleClaimSeconds: 120),
            $this->clock,
            $this->log,
            $this->tracker($this->log),
            $policy === false ? null : $this->policy($policy),
            new MailHtmlSanitizer(RemoteImages::Dropped),
            $signatures ? $this->signatures() : null,
            $header,
            $replies,
        );
    }

    private function tracker(?RecordingLogger $log): EmailTracker
    {
        return new EmailTracker(
            new HostTrackingPolicy(),
            $this->rewriter,
            new ConfiguredTrackableLinkFilter(['app.example.com']),
            new CredentialLinkDetector(),
            $this->signer,
            $this->tracking,
            new HtmlLinkTracker(),
            'https://app.example.com',
            logger: $log,
            pathPrefix: '/e/o',
        );
    }

    /**
     * @param (Closure(MailboxTrackingCandidate): TrackingDecision)|null $decide
     */
    private function policy(?Closure $decide = null): MailboxTrackingPolicyInterface
    {
        return new class($this, $decide) implements MailboxTrackingPolicyInterface {
            public function __construct(
                private MailboxSendOnBehalfTrackingTest $test,
                private ?Closure $decide,
            ) {
            }

            public function decide(MailboxTrackingCandidate $candidate): TrackingDecision
            {
                return $this->decide instanceof Closure ? ($this->decide)($candidate) : $this->test->decided($candidate);
            }
        };
    }

    /**
     * Records the candidate and answers the current decision (called by the anonymous policy).
     */
    public function decided(MailboxTrackingCandidate $candidate): TrackingDecision
    {
        $this->asked[] = $candidate;

        return $this->decision ?? TrackingDecision::none();
    }

    /**
     * The current signature (called by the anonymous provider).
     */
    public function signatureOf(MailboxId $mailbox, OnBehalfOf $writer): ?string
    {
        self::assertSame('mbx-ana', $mailbox->value);

        return $this->signature;
    }

    private function signatures(): MailboxSignatureProviderInterface
    {
        return new class($this) implements MailboxSignatureProviderInterface {
            public function __construct(
                private MailboxSendOnBehalfTrackingTest $test,
            ) {
            }

            public function signatureFor(MailboxId $mailbox, OnBehalfOf $writer): ?string
            {
                return $this->test->signatureOf($mailbox, $writer);
            }
        };
    }

    /**
     * @param list<MailAddress> $cc
     */
    private function mail(OutgoingKind $kind = OutgoingKind::New, string $key = self::KEY, ?string $html = null, string $text = 'Hello', array $cc = [], bool $writer = true, string $name = 'Ana Ruiz', ?string $template = 'crm_reply'): OutgoingMailboxMail
    {
        return new OutgoingMailboxMail(
            $kind,
            $kind === OutgoingKind::New ? null : new ProviderMessageId('orig-1'),
            [new MailAddress('Pedro@Example.org', 'Pedro')],
            $cc,
            [],
            $kind === OutgoingKind::New ? 'Plan' : null,
            $text,
            $html,
            [],
            $key,
            $writer ? new OnBehalfOf('u-1', $name) : null,
            $writer || $template !== 'crm_reply' ? $template : null,
        );
    }
}
