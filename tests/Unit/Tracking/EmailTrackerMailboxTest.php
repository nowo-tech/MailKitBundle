<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Tracking;

use Closure;
use Doctrine\DBAL\Exception\DeadlockException;
use Nowo\MailKitBundle\Tests\Support\HostTrackingPolicy;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use Nowo\MailKitBundle\Tests\Support\ShortLinkRewriter;
use Nowo\MailKitBundle\Tests\Support\StorageFailures;
use Nowo\MailKitBundle\Tests\Support\TrackingStoreTrait;
use Nowo\MailKitBundle\Tracking\ConfiguredTrackableLinkFilter;
use Nowo\MailKitBundle\Tracking\CredentialLinkDetector;
use Nowo\MailKitBundle\Tracking\EmailLinkRewriterInterface;
use Nowo\MailKitBundle\Tracking\EmailTracker;
use Nowo\MailKitBundle\Tracking\HtmlLinkTracker;
use Nowo\MailKitBundle\Tracking\Store\TrackingStore;
use Nowo\MailKitBundle\Tracking\TrackedBody;
use Nowo\MailKitBundle\Tracking\TrackedLink;
use Nowo\MailKitBundle\Tracking\TrackingDecision;
use Nowo\MailKitBundle\Tracking\TrackingTokenSigner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function str_repeat;

/**
 * 2.11.0: {@see EmailTracker::trackHtml()} and {@see EmailTracker::trackedSendId()} for delegated-mailbox sends, the
 * derived send id of {@see TrackingTokenSigner::sendIdFor()} and the idempotent {@see TrackingStore::ensureSend()}.
 * Runtime-built tracking keys only.
 */
final class EmailTrackerMailboxTest extends TestCase
{
    use TrackingStoreTrait;

    private const HTML = '<p>Hi <a href="https://app.example.com/issues/1">Issue</a></p>';

    private TrackingStore $store;

    private TrackingTokenSigner $signer;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        $this->store  = $this->trackingStore(logger: $this->logger);
        $this->signer = new TrackingTokenSigner(str_repeat('a', 40));
    }

    public function testTheSendIdDerivesFromTheContextAndTheKey(): void
    {
        $id = $this->signer->sendIdFor("mbx\nkey-1");
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        self::assertSame($id, $this->signer->sendIdFor("mbx\nkey-1"));
        self::assertNotSame($id, $this->signer->sendIdFor("mbx\nkey-2"));
        self::assertNotSame($id, (new TrackingTokenSigner(str_repeat('b', 40)))->sendIdFor("mbx\nkey-1"));
    }

    public function testARotatedSecretFindsAndReplacesTheEarlierRow(): void
    {
        $old     = $this->tracker()->trackHtml('ctx', null, $this->decide(), self::HTML, null);
        $rotated = new TrackingTokenSigner(str_repeat('n', 40), [str_repeat('a', 40)]);
        self::assertSame($old?->sendId, $this->tracker(signer: static fn (): TrackingTokenSigner => $rotated)->trackedSendId('ctx'), 'found under the previous secret');
        $new = $this->tracker(signer: static fn (): TrackingTokenSigner => $rotated)->trackHtml('ctx', null, $this->decide(), self::HTML, null);
        self::assertNotSame($old?->sendId, $new?->sendId);
        self::assertNull($this->store->find((string) $old?->sendId), 'the earlier row is removed');
        self::assertSame(1, (int) $this->trackingDb()->fetchOne('SELECT COUNT(*) FROM mail_kit_tracking_send'));
        $this->tracker(signer: static fn (): TrackingTokenSigner => $rotated)->forgetMailboxSend('ctx');
        self::assertSame(0, (int) $this->trackingDb()->fetchOne('SELECT COUNT(*) FROM mail_kit_tracking_send'));
    }

    public function testEnsureSendIsIdempotent(): void
    {
        self::assertTrue($this->store->ensureSend(str_repeat('c', 32), 'crm', 'contact-1', 'org'));
        self::assertTrue($this->store->ensureSend(str_repeat('c', 32), 'other', 'contact-2', null));
        self::assertSame(['contact-2', 'other', null], [$this->store->find(str_repeat('c', 32))?->recipientId, $this->store->find(str_repeat('c', 32))?->templateId, $this->store->find(str_repeat('c', 32))?->tenant], 'the attempt actually sent describes the row (ZFX-L2)');
        $this->trackingDb()->executeStatement('DROP TABLE mail_kit_tracking_send');
        self::assertFalse($this->store->ensureSend(str_repeat('d', 32), null, null, null));
    }

    public function testTracksLinksTextAndPixel(): void
    {
        $tracked = $this->tracker()->trackHtml('ctx', 'crm', $this->decide(), self::HTML, 'See https://app.example.com/issues/1');
        self::assertInstanceOf(TrackedBody::class, $tracked);
        self::assertSame($this->signer->sendIdFor('ctx'), $tracked->sendId);
        self::assertStringContainsString('https://app.example.com/s/', (string) $tracked->text);
        self::assertStringContainsString('<img src="https://app.example.com/e/o/', $tracked->html);
        self::assertSame($tracked->sendId, $this->tracker()->trackedSendId('ctx'));
        self::assertNull($this->tracker()->trackedSendId('other'));

        // Without a text, or without a rewritten link, the text is kept.
        self::assertNull($this->tracker()->trackHtml('ctx-2', null, $this->decide(), self::HTML, null)?->text);
        self::assertNull($this->tracker()->trackHtml('ctx-3', null, $this->decide(), '<p>No link</p>', 'text')?->text);
        $pixelOnly = $this->tracker()->trackHtml('ctx-4', null, $this->decide(TrackingDecision::track(null, null, true, false)), self::HTML, 'text');
        self::assertStringContainsString('href="https://app.example.com/issues/1"', (string) $pixelOnly?->html);
        $linksOnly = $this->tracker()->trackHtml('ctx-5', null, $this->decide(TrackingDecision::track(null, null, false, true)), self::HTML, null);
        self::assertStringNotContainsString('<img', (string) $linksOnly?->html);
    }

    public function testWhatIsNeverTracked(): void
    {
        $asked  = false;
        $decide = static function () use (&$asked): TrackingDecision {
            $asked = true;

            return TrackingDecision::track();
        };
        $tracker = $this->tracker();
        self::assertNull($tracker->trackHtml('a', 'password_reset', $decide, self::HTML, null));
        self::assertNull($tracker->trackHtml('b', null, $decide, '', null));
        self::assertNull($tracker->trackHtml('c', null, $decide, str_repeat('x', 2_097_153), null));
        self::assertNull($tracker->trackHtml('d', null, $decide, '<img src="https://app.example.com/e/o/x.gif">', null));
        self::assertFalse($asked);
        self::assertNull($tracker->trackHtml('e', null, $this->decide(TrackingDecision::none()), self::HTML, null));
        self::assertSame(0, (int) $this->trackingDb()->fetchOne('SELECT COUNT(*) FROM mail_kit_tracking_send'));
    }

    public function testFailuresSendUntrackedExceptLockConflicts(): void
    {
        $broken = $this->tracker(signer: static fn (): TrackingTokenSigner => throw new RuntimeException('bad secret'));
        self::assertNull($broken->trackHtml('a', null, $this->decide(), self::HTML, null));
        self::assertTrue($this->logger->has('Mail tracking signer unavailable'));
        self::assertNull($broken->trackedSendId('a'));
        $broken->forgetMailboxSend('a');
        self::assertTrue($this->logger->has('Mail tracking row of a failed mailbox send not removed'));

        $this->trackingDb()->executeStatement('ALTER TABLE mail_kit_tracking_send RENAME TO mail_kit_tracking_send_away');
        self::assertNull($this->tracker()->trackHtml('z', null, $this->decide(), self::HTML, null), 'a store failure sends untracked');
        $this->trackingDb()->executeStatement('ALTER TABLE mail_kit_tracking_send_away RENAME TO mail_kit_tracking_send');

        self::assertNull($this->tracker(base: 'javascript:x')->trackHtml('b', null, $this->decide(), self::HTML, null));
        self::assertTrue($this->logger->has('Mail tracking disabled'));

        // A policy that answers something else than a decision.
        $garbage = static fn (): string => 'yes';
        // @phpstan-ignore argument.type
        self::assertNull($this->tracker()->trackHtml('c', null, $garbage, self::HTML, null));
        self::assertTrue($this->logger->has('Mail tracking skipped'));

        try {
            $this->tracker()->trackHtml('d', null, static fn (): TrackingDecision => throw StorageFailures::deadlock(), self::HTML, null);
            self::fail('A lock conflict of the policy is rethrown.');
        } catch (DeadlockException) {
        }
        $rewriter = new class implements EmailLinkRewriterInterface {
            public function rewrite(TrackedLink $link): string
            {
                throw StorageFailures::deadlock();
            }
        };
        $this->expectException(DeadlockException::class);
        $this->tracker(rewriter: $rewriter)->trackHtml('e', null, $this->decide(), self::HTML, null);
    }

    /**
     * @return Closure(): TrackingDecision
     */
    private function decide(?TrackingDecision $decision = null): Closure
    {
        $decision ??= TrackingDecision::track('contact-1', 'org');

        return static fn (): TrackingDecision => $decision;
    }

    /**
     * @param (Closure(): TrackingTokenSigner)|null $signer
     */
    private function tracker(?Closure $signer = null, string $base = 'https://app.example.com', ?EmailLinkRewriterInterface $rewriter = null): EmailTracker
    {
        return new EmailTracker(
            new HostTrackingPolicy(),
            $rewriter ?? new ShortLinkRewriter(),
            new ConfiguredTrackableLinkFilter(['app.example.com']),
            new CredentialLinkDetector(),
            $signer ?? $this->signer,
            $this->store,
            new HtmlLinkTracker(),
            $base,
            logger: $this->logger,
            pathPrefix: '/e/o',
        );
    }
}
