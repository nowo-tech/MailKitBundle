<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap;

use DateTimeImmutable;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Mailbox\Engine\ChangeItem;
use Nowo\MailKitBundle\Mailbox\Engine\ChangePage;
use Nowo\MailKitBundle\Mailbox\Engine\CursorExpired;
use Nowo\MailKitBundle\Mailbox\Engine\DraftRef;
use Nowo\MailKitBundle\Mailbox\Engine\DraftState;
use Nowo\MailKitBundle\Mailbox\Engine\FetchedMessage;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSession;
use Nowo\MailKitBundle\Mailbox\Engine\RemoteSubscription;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Html\MailHtmlSanitizer;
use Nowo\MailKitBundle\Mailbox\Html\RemoteImages;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapConnectionInterface;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapConnectorInterface;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFailure;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFolderStatus;
use Nowo\MailKitBundle\Mailbox\Imap\ImapAccount;
use Nowo\MailKitBundle\Mailbox\Imap\ImapEncryption;
use Nowo\MailKitBundle\Mailbox\Imap\ImapHostGuard;
use Nowo\MailKitBundle\Mailbox\Imap\ImapMailboxGateway;
use Nowo\MailKitBundle\Mailbox\Imap\ImapMessageParser;
use Nowo\MailKitBundle\Mailbox\Imap\ImapProbeResult;
use Nowo\MailKitBundle\Mailbox\Value\BoundReason;
use Nowo\MailKitBundle\Mailbox\Value\FetchedAttachment;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxAccessToken;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MessageEnvelope;
use Nowo\MailKitBundle\Mailbox\Value\MessageOrigin;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingAttachment;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingKind;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingMailboxMail;
use Nowo\MailKitBundle\Mailbox\Value\ProviderAttachmentId;
use Nowo\MailKitBundle\Mailbox\Value\ProviderMessageId;
use Nowo\MailKitBundle\Sender\MailAddress;
use Nowo\MailKitBundle\Tests\Support\Imap\InMemoryImapServer;
use Nowo\MailKitBundle\Tests\Support\ImapMessages;
use Nowo\MailKitBundle\Tests\Support\MemoryImapAccounts;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookupInterface;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function intdiv;
use function json_encode;
use function range;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function stream_get_contents;

use const DNS_A;

/**
 * 2.12.0 IMAP gateway on the in-memory server: cursor by UID and UIDVALIDITY, size cap before download, raw MIME,
 * acknowledgement (\Seen then move) only when asked, host guard, the Test connection probe and the failure mapping.
 * Fake addresses and secrets only; no network.
 */
final class ImapMailboxGatewayTest extends TestCase
{
    private InMemoryImapServer $server;

    private MemoryImapAccounts $accounts;

    private MemoryMailboxPorts $ports;

    private RecordingLogger $log;

    private ImapMailboxGateway $gateway;

    protected function setUp(): void
    {
        $this->server   = new InMemoryImapServer('inbox@example.com', 'secret');
        $this->accounts = (new MemoryImapAccounts())->add('mbx-ana', MemoryImapAccounts::account());
        $this->ports    = new MemoryMailboxPorts();
        $this->log      = new RecordingLogger();
        $this->gateway  = $this->gateway();
    }

    public function testProviderAndReadOnlyRefusals(): void
    {
        $session = $this->session();
        self::assertSame(MailboxProvider::Imap, $this->gateway->provider());
        self::assertSame(DraftState::Unreadable, $this->gateway->draftState($session, new ProviderMessageId('x')));
        self::assertNull($this->gateway->renew($session, 'sub', 1));
        $this->gateway->unsubscribe($session, 'sub');
        self::assertFalse($this->gateway->stillExists($session, new ProviderMessageId('1-1')));
        $mail  = new OutgoingMailboxMail(OutgoingKind::New, null, [new MailAddress('pedro@example.org')], [], [], 'S', 'T', null, [], 'imap-refusal-key-0001');
        $draft = new DraftRef(new ProviderMessageId('d1'), 'd1@example.org', null);
        $calls = [
            fn (): RemoteSubscription => $this->gateway->subscribe($session, FolderRef::inbox(), 'https://app.example.com/x', 'state', 1),
            fn (): DraftRef => $this->gateway->createDraft($session, $mail, 'id@example.org'),
            fn () => $this->gateway->updateDraft($session, $draft, $mail),
            fn () => $this->gateway->addAttachment($session, $draft, OutgoingAttachment::fromString('a', 'a.txt', 'text/plain'), static function (): void {}),
            fn () => $this->gateway->sendDraft($session, new ProviderMessageId('d1')),
            fn () => $this->gateway->deleteDraft($session, new ProviderMessageId('d1')),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('A read-only IMAP mailbox must refuse.');
            } catch (MailboxProviderFailure $failure) {
                self::assertSame(MailboxProviderFailure::REFUSED, $failure->reason);
            }
        }
        self::assertSame([], $this->server->log, 'no connection for a refusal');
    }

    public function testAccountLogsInThroughTheGuardedAddress(): void
    {
        $account = $this->gateway->account($this->session());
        self::assertSame('imap:imap.example.com:993:inbox@example.com', $account->id);
        self::assertSame(['inbox@example.com'], $account->addresses);
        self::assertSame(['connect', 'login password', 'logout'], $this->server->log);
        self::assertSame('imap.example.com', $this->server->endpoints[0]->host);
        self::assertSame('93.184.215.14', $this->server->endpoints[0]->address, 'connected to the checked address');
        self::assertSame([10, 30, 993, ImapEncryption::Ssl], [$this->server->endpoints[0]->connectTimeout, $this->server->endpoints[0]->readTimeout, $this->server->endpoints[0]->port, $this->server->endpoints[0]->encryption]);
        self::assertSame(0, $this->server->open);
        self::assertSame('account', $this->ports->calls[0]->operation);
        self::assertSame(200, $this->ports->calls[0]->status);

        self::assertSame([], $this->gateway->account($this->session(null))->addresses);
    }

    public function testChangesPageTheWindowThenContinueFromTheCursor(): void
    {
        $old   = $this->server->deliver('INBOX', ImapMessages::text('old'), [], new DateTimeImmutable('2026-11-01'));
        $a     = $this->server->deliver('INBOX', ImapMessages::text('a'), [], new DateTimeImmutable('2026-12-14'));
        $b     = $this->server->deliver('INBOX', ImapMessages::text('b'), [], new DateTimeImmutable('2026-12-15'));
        $c     = $this->server->deliver('INBOX', ImapMessages::text('c'), [], new DateTimeImmutable('2026-12-15'));
        $since = (new DateTimeImmutable('2026-12-10 08:00:00 UTC'))->getTimestamp();

        $first = $this->gateway->changes($this->session(), FolderRef::inbox(), null, $since, 2);
        self::assertSame(['1-' . $a, '1-' . $b], array_map(static fn (ChangeItem $item): string => $item->id->value, $first->items));
        self::assertFalse($first->complete);
        self::assertSame('imap1:1:' . $b, $first->cursor);
        self::assertFalse($first->items[0]->removed);
        self::assertContains('examine INBOX', $this->server->log);
        self::assertContains('search since 2026-12-10', $this->server->log);

        $second = $this->gateway->changes($this->session(), FolderRef::inbox(), $first->cursor, $since, 2);
        self::assertSame(['1-' . $c], array_map(static fn (ChangeItem $item): string => $item->id->value, $second->items));
        self::assertTrue($second->complete);
        self::assertSame('imap1:1:' . $c, $second->cursor);

        $third = $this->gateway->changes($this->session(), FolderRef::inbox(), $second->cursor, $since, 2);
        self::assertSame([], $third->items);
        self::assertTrue($third->complete);
        self::assertSame('imap1:1:' . $c, $third->cursor);
        self::assertSame(1, $old);
        self::assertSame(0, $this->server->open);
    }

    public function testAFirstSweepWithNothingInTheWindowStartsAtUidNext(): void
    {
        $this->server->deliver('INBOX', ImapMessages::text('old'), [], new DateTimeImmutable('2026-01-01'));
        $this->server->deliver('INBOX', ImapMessages::text('old'), [], new DateTimeImmutable('2026-01-02'));
        $page = $this->gateway->changes($this->session(), FolderRef::inbox(), null, (new DateTimeImmutable('2026-12-01'))->getTimestamp(), 50);
        self::assertSame([], $page->items);
        self::assertSame('imap1:1:2', $page->cursor);
    }

    public function testAFirstSweepWithoutUidNextStartsAfterTheHighestUid(): void
    {
        foreach ([[9, 'imap1:7:9'], [0, 'imap1:7:0']] as [$highest, $cursor]) {
            $connection = $this->createStub(ImapConnectionInterface::class);
            $connection->method('examine')->willReturn(new ImapFolderStatus(7, 0, 2));
            $connection->method('searchSince')->willReturn([]);
            $connection->method('highestUid')->willReturn($highest);
            self::assertSame($cursor, $this->gateway($connection)->changes($this->session(), FolderRef::inbox(), null, 0, 50)->cursor);
        }
    }

    public function testAListingKeepsAtMostTheUidCapAndGoesOnFromTheCursor(): void
    {
        // Audit ZLD-v4-M-2: imap.max_uids_per_run; never fewer than one page and one more (to report more).
        $limits     = [];
        $connection = $this->createStub(ImapConnectionInterface::class);
        $connection->method('examine')->willReturn(new ImapFolderStatus(7, 9, 8));
        $connection->method('searchFrom')->willReturnCallback(static function (int $uid, int $limit) use (&$limits): array {
            $limits[] = $limit;

            return array_slice(range($uid, $uid + 7), 0, $limit);
        });
        $gateway = $this->gateway($connection, maxUidsPerRun: 3);
        $page    = $gateway->changes($this->session(), FolderRef::inbox(), 'imap1:7:0', 0, 2);
        self::assertCount(2, $page->items);
        self::assertSame('imap1:7:2', $page->cursor);
        self::assertFalse($page->complete);
        $gateway->changes($this->session(), FolderRef::inbox(), $page->cursor, 0, 50);
        self::assertSame([3, 51], $limits);
    }

    public function testAChangedUidValidityExpiresTheCursor(): void
    {
        $this->server->deliver('INBOX', ImapMessages::text('a'));
        $page = $this->gateway->changes($this->session(), FolderRef::inbox(), null, 0, 50);
        $this->server->renumber('INBOX', 2);

        try {
            $this->gateway->changes($this->session(), FolderRef::inbox(), $page->cursor, 0, 50);
            self::fail('A new UIDVALIDITY must reset the cursor.');
        } catch (CursorExpired) {
            self::assertSame(0, $this->server->open, 'the connection is closed');
        }
        $this->expectException(CursorExpired::class);
        $this->gateway->changes($this->session(), FolderRef::inbox(), 'delta-link-of-another-provider', 0, 50);
    }

    public function testOnlyTheInboxKeyIsFollowed(): void
    {
        foreach ([fn (): ChangePage => $this->gateway->changes($this->session(), new FolderRef('sentitems'), null, 0, 10), fn (): ?\Nowo\MailKitBundle\Mailbox\Engine\FetchedMessage => $this->gateway->fetch($this->session(), new FolderRef('archive'), new ProviderMessageId('1-1'))] as $call) {
            try {
                $call();
                self::fail('Only inbox is followed.');
            } catch (MailboxProviderFailure $failure) {
                self::assertSame('folder_not_followed', $failure->providerCode);
            }
        }
    }

    public function testFetchReadsTheSizeFirstAndNeverSetsSeen(): void
    {
        $uid     = $this->server->deliver('INBOX', ImapMessages::text('Plan', 'See you', 'Pedro <Pedro@Example.org>', 'p1@example.org', ['List-Id' => 'News <news.example.org>', 'Sender' => 'bot@example.org']));
        $fetched = $this->gateway->fetch($this->session(), FolderRef::inbox(), ImapMailboxGateway::messageId(1, $uid));
        self::assertInstanceOf(FetchedMessage::class, $fetched);
        self::assertFalse($fetched->oversized);
        self::assertSame(['examine INBOX', 'sizes 1', 'fetch 1'], array_slice_log($this->server->log));
        self::assertSame([], $this->server->messages('INBOX')[$uid]['flags'], 'EXAMINE: reading never sets \Seen');
        self::assertSame('pedro@example.org', $fetched->envelope->from?->email);
        self::assertSame('Pedro', $fetched->envelope->from->name);
        self::assertSame('bot@example.org', $fetched->envelope->sender?->email);
        self::assertSame('Plan', $fetched->envelope->subject);
        self::assertSame('news.example.org', $fetched->envelope->listId);
        self::assertTrue($fetched->envelope->complete);
        self::assertSame('2026-12-15', $fetched->envelope->receivedAt?->format('Y-m-d'));

        $synced = $this->gateway->normalize($this->session(), $fetched, [], MessageOrigin::Sync);
        self::assertSame(ImapMessages::text('Plan', 'See you', 'Pedro <Pedro@Example.org>', 'p1@example.org', ['List-Id' => 'News <news.example.org>', 'Sender' => 'bot@example.org']), $synced->rawMime);
        self::assertNull($synced->html);
        self::assertSame('See you', $synced->text);
        self::assertSame('msgid:p1@example.org', $synced->threadKey->value);
        self::assertNull($synced->boundReason, '2.15.0: read whole');
    }

    public function testAMessageOverTheCapIsNeverDownloaded(): void
    {
        $raw     = ImapMessages::text('Big', str_repeat('x', 500));
        $uid     = $this->server->deliver('INBOX', $raw);
        $gateway = $this->gateway(maxMessageBytes: 200);
        $fetched = $gateway->fetch($this->session(), FolderRef::inbox(), ImapMailboxGateway::messageId(1, $uid));
        self::assertInstanceOf(FetchedMessage::class, $fetched);
        self::assertTrue($fetched->oversized);
        self::assertNotContains('fetch ' . $uid, $this->server->log, 'the body is never downloaded');
        self::assertContains('header ' . $uid, $this->server->log);
        self::assertSame('Big', $fetched->envelope->subject);
        self::assertSame([], $gateway->attachments($this->session(), $fetched));
        $synced = $gateway->normalize($this->session(), $fetched, [], MessageOrigin::Sync);
        self::assertTrue($synced->oversized);
        self::assertNull($synced->rawMime);
        self::assertSame('', $synced->text);
        self::assertSame(BoundReason::SizeTooLarge, $synced->boundReason);

        // A header section over the bound is not parsed either.
        $huge    = $this->server->deliver('INBOX', ImapMessages::text('Huge', 'x', 'a@example.org', 'h@example.org', ['X-Pad' => str_repeat('p', ImapMailboxGateway::MAX_HEADER_BYTES)]));
        $fetched = $gateway->fetch($this->session(), FolderRef::inbox(), ImapMailboxGateway::messageId(1, $huge));
        self::assertNull($fetched?->envelope->from);
        self::assertSame('', $fetched?->envelope->subject);
        self::assertSame(BoundReason::SizeTooLarge, $gateway->normalize($this->session(), $fetched, [], MessageOrigin::Sync)->boundReason);
    }

    public function testAHeaderSectionOverTheParserBoundIsDeliveredLikeAnOversizedMessage(): void
    {
        $raw     = "From: a@example.org\r\nSubject: Padded\r\n" . str_repeat("X-a: b\r\n", intdiv(ImapMessageParser::MAX_MIME_HEADER_BYTES, 8) + 10) . "\r\nbody\r\n";
        $uid     = $this->server->deliver('INBOX', $raw);
        $fetched = $this->gateway->fetch($this->session(), FolderRef::inbox(), ImapMailboxGateway::messageId(1, $uid));
        self::assertInstanceOf(FetchedMessage::class, $fetched);
        self::assertTrue($fetched->oversized);
        self::assertSame('Padded', $fetched->envelope->subject);
        self::assertSame([], $this->gateway->attachments($this->session(), $fetched));
        $synced = $this->gateway->normalize($this->session(), $fetched, [], MessageOrigin::Sync);
        self::assertNull($synced->rawMime);
        self::assertSame(BoundReason::HeadersTooLarge, $synced->boundReason);
    }

    public function testAnUnderReportedSizeKeepsOnlyTheHeaders(): void
    {
        $connection = $this->createStub(ImapConnectionInterface::class);
        $connection->method('examine')->willReturn(new ImapFolderStatus(1, 5, 1));
        $connection->method('sizes')->willReturn([4 => 10]);
        $connection->method('fetchRaw')->willReturn(ImapMessages::text('Liar', str_repeat('y', 400)));
        $fetched = $this->gateway($connection, maxMessageBytes: 300)->fetch($this->session(), FolderRef::inbox(), new ProviderMessageId('1-4'));
        self::assertInstanceOf(FetchedMessage::class, $fetched);
        self::assertTrue($fetched->oversized);
        self::assertSame('Liar', $fetched->envelope->subject);
        self::assertGreaterThan(300, $fetched->data['size']);
        self::assertSame(BoundReason::SizeTooLarge, $fetched->data['boundReason']);
    }

    public function testAGoneOrStaleMessageIsNull(): void
    {
        $uid = $this->server->deliver('INBOX', ImapMessages::text());
        self::assertNull($this->gateway->fetch($this->session(), FolderRef::inbox(), new ProviderMessageId('graph-id')));
        self::assertNull($this->gateway->fetch($this->session(), FolderRef::inbox(), ImapMailboxGateway::messageId(9, $uid)), 'another UIDVALIDITY');
        self::assertNull($this->gateway->fetch($this->session(), FolderRef::inbox(), ImapMailboxGateway::messageId(1, 99)), 'no such UID');

        $connection = $this->createStub(ImapConnectionInterface::class);
        $connection->method('examine')->willReturn(new ImapFolderStatus(1, 5, 1));
        $connection->method('sizes')->willReturn([4 => 10, 5 => 10_000]);
        $connection->method('fetchRaw')->willReturn(null);
        $connection->method('fetchHeader')->willReturn(null);
        self::assertNull($this->gateway($connection)->fetch($this->session(), FolderRef::inbox(), new ProviderMessageId('1-4')), 'gone before the read');
        self::assertNull($this->gateway($connection, maxMessageBytes: 100)->fetch($this->session(), FolderRef::inbox(), new ProviderMessageId('1-5')), 'gone before the header read');
    }

    public function testARichMessageIsNormalisedWithItsRawSource(): void
    {
        $uid     = $this->server->deliver('INBOX', ImapMessages::rich());
        $id      = ImapMailboxGateway::messageId(1, $uid);
        $fetched = $this->gateway->fetch($this->session(), FolderRef::inbox(), $id);
        self::assertInstanceOf(FetchedMessage::class, $fetched);
        $attachments = $this->gateway->attachments($this->session(), $fetched);
        self::assertCount(2, $attachments);
        self::assertSame($id->value . '-0', $attachments[0]->id->value);
        self::assertSame('logo.png', $attachments[0]->filename);
        self::assertTrue($attachments[0]->inline);
        self::assertSame('logo@example.org', $attachments[0]->contentId);
        self::assertSame('image/png', $attachments[0]->contentType);
        self::assertSame('report.pdf', $attachments[1]->filename, 'path neutralised');
        self::assertFalse($attachments[1]->inline);
        self::assertNull($attachments[1]->contentId);
        self::assertTrue($attachments[1]->isDownloadable());

        $synced = $this->gateway->normalize($this->session(), $fetched, $attachments, MessageOrigin::Sync);
        self::assertSame(ImapMessages::rich(), $synced->rawMime);
        self::assertSame(MailboxProvider::Imap, $synced->provider);
        self::assertSame('jorg@example.org', $synced->from?->email);
        self::assertSame('Jörg Díaz', $synced->from->name);
        self::assertSame('robot@example.org', $synced->sender?->email);
        self::assertSame('Robot, The', $synced->sender->name);
        self::assertSame(['alpha@example.org', 'beta@example.org'], array_map(static fn (MailAddress $a): string => $a->email, $synced->replyTo));
        self::assertSame(['inbox@example.com', 'other@example.net'], array_map(static fn (MailAddress $a): string => $a->email, $synced->to));
        self::assertSame(['carol@example.org'], array_map(static fn (MailAddress $a): string => $a->email, $synced->cc));
        self::assertSame([], $synced->bcc);
        self::assertSame('Re: ñandú', $synced->subject);
        self::assertSame('rich@example.org', $synced->internetMessageId);
        self::assertSame('parent@example.org', $synced->inReplyTo);
        self::assertSame(['root@example.org', 'parent@example.org'], $synced->references);
        self::assertSame('msgid:root@example.org', $synced->threadKey->value);
        self::assertNull($synced->providerThreadId);
        self::assertSame('updates.example.org', $synced->listId);
        self::assertNotNull($synced->html);
        self::assertStringNotContainsString('script', $synced->html);
        self::assertStringNotContainsString('onclick', $synced->html);
        self::assertStringContainsString('rich', $synced->text);
        self::assertSame('2026-12-15 10:00', $synced->receivedAt?->format('Y-m-d H:i'));
        self::assertFalse($synced->fromMailbox);
        self::assertNull($synced->authentication->spf, 'Authentication-Results of an IMAP message are not trusted, even with an AuthAs header');
        self::assertNull($synced->authentication->dkim);
        self::assertNull($synced->authentication->dmarc);
        self::assertSame($attachments, $synced->attachments);
        self::assertSame(MessageOrigin::Sync, $synced->origin);
    }

    public function testTheMailboxOwnMessageAndAForwardedMessage(): void
    {
        $forward = "From: inbox@example.com\r\nTo: pedro@example.org\r\nSubject: Fwd: hi\r\nMessage-ID: <f@example.org>\r\nDate: nonsense\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b\"\r\n\r\n--b\r\nContent-Type: text/plain\r\n\r\nsee below\r\n--b\r\nContent-Type: message/rfc822\r\nContent-Disposition: attachment; filename=\"orig.eml\"\r\n\r\nSubject: orig\r\n\r\nbody\r\n--b--\r\n";
        $uid     = $this->server->deliver('INBOX', $forward);
        $fetched = $this->gateway->fetch($this->session(), FolderRef::inbox(), ImapMailboxGateway::messageId(1, $uid));
        self::assertInstanceOf(FetchedMessage::class, $fetched);
        self::assertNull($fetched->envelope->receivedAt);
        $synced = $this->gateway->normalize($this->session(), $fetched, [], MessageOrigin::Sync);
        self::assertTrue($synced->fromMailbox);
        self::assertSame('see below', $synced->text);

        // Without parsed data (another provider's resource): nothing but the ids.
        $bare = $this->gateway->normalize($this->session(), new FetchedMessage(new ProviderMessageId('1-1'), FolderRef::inbox(), new MessageEnvelope(new MailboxId('mbx-ana'), FolderRef::inbox(), new ProviderMessageId('1-1'), null, null, null, null, null, true), [], false), [], MessageOrigin::Sync);
        self::assertNull($bare->rawMime);
        self::assertNull($bare->from);
        self::assertSame([], $this->gateway->attachments($this->session(), new FetchedMessage(new ProviderMessageId('1-1'), FolderRef::inbox(), new MessageEnvelope(new MailboxId('mbx-ana'), FolderRef::inbox(), new ProviderMessageId('1-1'), null, null, null, null, null, true), [], false)));
    }

    public function testAMessageOverTheMimeBoundsIsHandledAsOversized(): void
    {
        // Audit ZLD-H-1: never handed to the MIME library; delivered (and so acknowledged) without body or raw source.
        $uid     = $this->server->deliver('INBOX', ImapMessages::crafted());
        $id      = ImapMailboxGateway::messageId(1, $uid);
        $fetched = $this->gateway->fetch($this->session(), FolderRef::inbox(), $id);
        self::assertInstanceOf(FetchedMessage::class, $fetched);
        self::assertTrue($fetched->oversized);
        self::assertSame('crafted', $fetched->envelope->subject);
        $synced = $this->gateway->normalize($this->session(), $fetched, $this->gateway->attachments($this->session(), $fetched), MessageOrigin::Sync);
        self::assertNull($synced->rawMime);
        self::assertTrue($synced->oversized);
        self::assertSame([], $synced->attachments);
        self::assertSame(BoundReason::PartHeadersTooLarge, $synced->boundReason, 'crafted: 5000 part header lines');

        try {
            $this->gateway->open($this->session(), $id, new ProviderAttachmentId($id->value . '-0'), 1000);
            self::fail('No attachment of an unparsed message.');
        } catch (MailboxProviderFailure $failure) {
            self::assertSame(MailboxProviderFailure::TOO_LARGE, $failure->reason);
        }
    }

    public function testOpenReadsOneAttachment(): void
    {
        $uid  = $this->server->deliver('INBOX', ImapMessages::rich());
        $id   = ImapMailboxGateway::messageId(1, $uid);
        $file = $this->gateway->open($this->session(), $id, new ProviderAttachmentId($id->value . '-1'), 1000);
        self::assertSame("%PDF-1.4\n% fake\n", stream_get_contents($file->stream));
        self::assertSame('application/pdf', $file->contentType);
        self::assertSame('report.pdf', $file->filename);
        self::assertSame(16, $file->size);
        $file->close();
        self::assertSame('get_attachment', $this->ports->calls[0]->operation);
    }

    public function testAttachmentsOfOneMessageAreParsedOnce(): void
    {
        // Audit ZLD-v2-H-1: the second attachment reuses the parse (the login and folder check still run).
        $uid = $this->server->deliver('INBOX', ImapMessages::rich());
        $id  = ImapMailboxGateway::messageId(1, $uid);
        $this->gateway->open($this->session(), $id, new ProviderAttachmentId($id->value . '-1'), 1000)->close();
        $this->gateway->open($this->session(), $id, new ProviderAttachmentId($id->value . '-0'), 100_000)->close();
        try {
            $this->gateway->open($this->session(), $id, new ProviderAttachmentId($id->value . '-9'), 1000);
            self::fail('No such part.');
        } catch (MailboxProviderFailure $failure) {
            self::assertSame(MailboxProviderFailure::NOT_FOUND, $failure->reason);
        }
        self::assertCount(1, array_filter($this->server->log, static fn (string $line): bool => $line === 'fetch ' . $uid));
        self::assertCount(3, array_filter($this->server->log, static fn (string $line): bool => $line === 'examine INBOX'));
    }

    public function testOpenFailures(): void
    {
        $uid   = $this->server->deliver('INBOX', ImapMessages::rich());
        $id    = ImapMailboxGateway::messageId(1, $uid);
        $cases = [
            'foreign id'      => [fn (): FetchedAttachment => $this->gateway->open($this->session(), $id, new ProviderAttachmentId('9-9-0'), 1000), MailboxProviderFailure::NOT_FOUND],
            'not imap'        => [fn (): FetchedAttachment => $this->gateway->open($this->session(), new ProviderMessageId('graph'), new ProviderAttachmentId('graph-0'), 1000), MailboxProviderFailure::NOT_FOUND],
            'no index'        => [fn (): FetchedAttachment => $this->gateway->open($this->session(), $id, new ProviderAttachmentId($id->value . '-x'), 1000), MailboxProviderFailure::NOT_FOUND],
            'no such part'    => [fn (): FetchedAttachment => $this->gateway->open($this->session(), $id, new ProviderAttachmentId($id->value . '-7'), 1000), MailboxProviderFailure::NOT_FOUND],
            'over max bytes'  => [fn (): FetchedAttachment => $this->gateway->open($this->session(), $id, new ProviderAttachmentId($id->value . '-1'), 3), MailboxProviderFailure::TOO_LARGE],
            'message too big' => [fn (): FetchedAttachment => $this->gateway(maxMessageBytes: 100)->open($this->session(), $id, new ProviderAttachmentId($id->value . '-1'), 1000), MailboxProviderFailure::TOO_LARGE],
            'other validity'  => [fn (): FetchedAttachment => $this->gateway->open($this->session(), ImapMailboxGateway::messageId(5, $uid), new ProviderAttachmentId('5-' . $uid . '-1'), 1000), MailboxProviderFailure::NOT_FOUND],
            'gone'            => [fn (): FetchedAttachment => $this->gateway->open($this->session(), ImapMailboxGateway::messageId(1, 77), new ProviderAttachmentId('1-77-1'), 1000), MailboxProviderFailure::NOT_FOUND],
        ];
        foreach ($cases as $name => [$call, $reason]) {
            try {
                $call();
                self::fail($name);
            } catch (MailboxProviderFailure $failure) {
                self::assertSame($reason, $failure->reason, $name);
            }
        }
        self::assertSame(0, $this->server->open);
    }

    public function testAcknowledgeFlagsSeenThenMovesOnce(): void
    {
        $uid = $this->server->deliver('INBOX', ImapMessages::text());
        $id  = ImapMailboxGateway::messageId(1, $uid);
        self::assertFalse($this->server->hasFolder('Processed'));
        $this->gateway->acknowledge($this->session(), FolderRef::inbox(), $id);
        self::assertSame(['select INBOX', 'sizes 1', 'exists Processed', 'create Processed', 'seen ' . $uid, 'move ' . $uid . ' Processed'], array_slice_log($this->server->log));
        self::assertSame([], $this->server->messages('INBOX'));
        self::assertSame(['\Seen'], $this->server->messages('Processed')[1]['flags']);
        self::assertSame('acknowledge', $this->ports->calls[0]->operation);

        // A second acknowledgement (a retry, another worker) changes nothing.
        $this->server->log = [];
        $this->gateway->acknowledge($this->session(), FolderRef::inbox(), $id);
        self::assertSame(['select INBOX', 'sizes 1'], array_slice_log($this->server->log));
        self::assertCount(1, $this->server->messages('Processed'));

        // An existing processed folder is not created again; a server without MOVE copies, flags and expunges.
        $this->server->supportsMove = false;
        $next                       = $this->server->deliver('INBOX', ImapMessages::text('b'));
        $this->server->log          = [];
        $this->gateway->acknowledge($this->session(), FolderRef::inbox(), ImapMailboxGateway::messageId(1, $next));
        self::assertNotContains('create Processed', $this->server->log);
        self::assertSame(['\Seen', '\Deleted'], $this->server->messages('Processed')[2]['flags']);
        self::assertSame(0, $this->server->open);
    }

    public function testAcknowledgeLeavesStaleOrForeignIdsAlone(): void
    {
        $uid = $this->server->deliver('INBOX', ImapMessages::text());
        $this->gateway->acknowledge($this->session(), FolderRef::inbox(), new ProviderMessageId('graph-id'));
        self::assertSame([], $this->server->log, 'no connection');
        $this->server->renumber('INBOX', 3);
        $this->gateway->acknowledge($this->session(), FolderRef::inbox(), ImapMailboxGateway::messageId(1, $uid));
        self::assertSame(['select INBOX'], array_slice_log($this->server->log));
        self::assertTrue($this->log->has('UIDVALIDITY changed'));
        self::assertCount(1, $this->server->messages('INBOX'));
    }

    public function testAcknowledgeSurvivesAConcurrentFolderCreation(): void
    {
        $connection = $this->createMock(ImapConnectionInterface::class);
        $connection->method('select')->willReturn(new ImapFolderStatus(1, 5, 1));
        $connection->method('sizes')->willReturn([4 => 10]);
        $connection->method('exists')->willReturnOnConsecutiveCalls(false, true);
        $connection->method('create')->willThrowException(new ImapFailure(ImapFailure::PROTOCOL, 'create'));
        $connection->expects(self::once())->method('addSeen')->with(4);
        $connection->expects(self::once())->method('move')->with(4, 'Processed');
        $this->gateway($connection)->acknowledge($this->session(), FolderRef::inbox(), new ProviderMessageId('1-4'));

        // A creation that really failed is retried later (transient).
        $uid = $this->server->deliver('INBOX', ImapMessages::text());
        $this->server->failNext('create');

        try {
            $this->gateway->acknowledge($this->session(), FolderRef::inbox(), ImapMailboxGateway::messageId(1, $uid));
            self::fail('The creation failure is reported.');
        } catch (MailboxProviderFailure $failure) {
            self::assertTrue($failure->isRetryable());
        }
        self::assertCount(1, $this->server->messages('INBOX'), 'nothing was flagged or moved');
        self::assertSame([], $this->server->messages('INBOX')[$uid]['flags']);
    }

    public function testProbeNeverReadsAMessage(): void
    {
        $this->server->deliver('INBOX', ImapMessages::text());
        $result = $this->gateway->probe(MemoryImapAccounts::account());
        self::assertTrue($result->isOk());
        self::assertNull($result->failure);
        self::assertFalse($result->processedFolderExists);
        self::assertGreaterThanOrEqual(0, $result->durationMs);
        self::assertSame(['connect', 'login password', 'examine INBOX', 'exists Processed', 'logout'], $this->server->log);
        self::assertFalse($this->server->hasFolder('Processed'), 'the probe creates nothing');

        $this->server->addFolder('Processed');
        self::assertTrue($this->gateway->probe(MemoryImapAccounts::account())->processedFolderExists);
        self::assertSame(0, $this->server->open);
    }

    public function testProbeFailures(): void
    {
        $xoauth = ImapAccount::withXOAuth2('imap.example.com', null, ImapEncryption::Ssl, 'inbox@example.com');
        self::assertSame(ImapProbeResult::AUTH_FAILED, $this->gateway->probe(MemoryImapAccounts::account(password: 'wrong'))->failure);
        self::assertSame(ImapProbeResult::HOST_NOT_ALLOWED, $this->gateway->probe(MemoryImapAccounts::account('10.0.0.5'))->failure);
        self::assertSame(ImapProbeResult::HOST_UNRESOLVABLE, $this->gateway->probe(MemoryImapAccounts::account('nowhere.example.org'))->failure);
        self::assertSame(ImapProbeResult::FOLDER_MISSING, $this->gateway->probe(ImapAccount::withPassword('imap.example.com', null, ImapEncryption::Ssl, 'inbox@example.com', 'secret', 'Missing'))->failure);
        self::assertSame(ImapProbeResult::TOKEN_MISSING, $this->gateway->probe($xoauth)->failure);
        $this->server->failNext('connect', ImapFailure::CONNECT);
        self::assertSame(ImapProbeResult::CONNECT_FAILED, $this->gateway->probe(MemoryImapAccounts::account())->failure);
        $this->server->failNext('exists');
        $failed = $this->gateway->probe(MemoryImapAccounts::account());
        self::assertSame(ImapProbeResult::PROTOCOL_ERROR, $failed->failure);
        self::assertFalse($failed->isOk());
        self::assertSame(0, $this->server->open);

        $tokenServer = new InMemoryImapServer('inbox@example.com', 'probe-token');
        $result      = $this->gateway(connector: $tokenServer)->probe($xoauth, new MailboxAccessToken('probe-token', new DateTimeImmutable('+1 hour')));
        self::assertTrue($result->isOk());
        self::assertContains('login xoauth2', $tokenServer->log);
    }

    public function testFailuresAreMappedAndNeverLeakSecrets(): void
    {
        $this->server->failNext('login');

        try {
            $this->gateway->changes($this->session(), FolderRef::inbox(), null, 0, 10);
            self::fail('Refused credentials pause the mailbox.');
        } catch (MailboxGrantFailure $failure) {
            self::assertSame(GrantFailureReason::Revoked, $failure->reason);
        }
        self::assertSame(401, $this->ports->calls[0]->status);

        $cases = [
            'connect' => [ImapFailure::CONNECT, MailboxProviderFailure::TRANSIENT, 0],
            'search'  => [ImapFailure::PROTOCOL, MailboxProviderFailure::TRANSIENT, 0],
            'examine' => [ImapFailure::FOLDER_MISSING, MailboxProviderFailure::REFUSED, 404],
        ];
        foreach ($cases as $operation => [$kind, $reason, $status]) {
            $this->server->failNext($operation, $kind);

            try {
                $this->gateway->changes($this->session(), FolderRef::inbox(), null, 0, 10);
                self::fail($operation);
            } catch (MailboxProviderFailure $failure) {
                self::assertSame($reason, $failure->reason, $operation);
                self::assertSame($status, $failure->status, $operation);
                self::assertSame($kind, $failure->providerCode, $operation);
                self::assertSame('list', $failure->operation);
            }
        }
        // Audit ZLD-v4-L-2: an isolated parse that could not run is retried, never acknowledged.
        $this->server->failNext('search', ImapFailure::PARSE_UNAVAILABLE);

        try {
            $this->gateway->changes($this->session(), FolderRef::inbox(), null, 0, 10);
            self::fail('parse_unavailable');
        } catch (MailboxProviderFailure $failure) {
            self::assertSame(MailboxProviderFailure::TRANSIENT, $failure->reason);
        }
        $this->accounts->add('mbx-ana', MemoryImapAccounts::account('192.168.1.10'));

        try {
            $this->gateway->changes($this->session(), FolderRef::inbox(), null, 0, 10);
            self::fail('A private server is refused.');
        } catch (MailboxProviderFailure $failure) {
            self::assertSame(MailboxProviderFailure::REFUSED, $failure->reason);
            self::assertSame(403, $failure->status);
            self::assertSame('host_not_allowed', $failure->providerCode);
        }
        self::assertSame(0, $this->server->open);
        $logged = (string) json_encode($this->log->records);
        foreach (['secret', 'inbox@example.com', 'pedro@example.org'] as $leak) {
            self::assertFalse(str_contains($logged, $leak), $leak . ' must never be logged');
        }
        self::assertTrue($this->log->has('IMAP operation failed.'));
    }

    public function testXOAuth2RetriesOnceWithAFreshToken(): void
    {
        $xoauth = ImapAccount::withXOAuth2('imap.example.com', 143, ImapEncryption::StartTls, 'inbox@example.com');
        $this->accounts->add('mbx-ana', $xoauth);
        $server  = new InMemoryImapServer('inbox@example.com', 'fake-mbx-ana-2');
        $gateway = $this->gateway(connector: $server);
        self::assertSame('imap:imap.example.com:143:inbox@example.com', $gateway->account($this->session())->id);
        self::assertSame(2, $this->ports->issued['mbx-ana']);
        self::assertCount(1, $this->ports->rejectedTokens);
        self::assertSame(['login xoauth2', 'login xoauth2'], array_values(array_filter($server->log, static fn (string $line): bool => str_contains($line, 'login'))));
        self::assertSame(ImapEncryption::StartTls, $server->endpoints[0]->encryption);

        $this->expectException(MailboxGrantFailure::class);
        $this->gateway(connector: new InMemoryImapServer('inbox@example.com', 'never'))->account($this->session());
    }

    private function session(?string $address = 'inbox@example.com'): MailboxSession
    {
        return new MailboxSession(new MailboxId('mbx-ana'), MailboxProvider::Imap, $address, null, $this->ports, $this->ports, $this->log);
    }

    private function gateway(?ImapConnectionInterface $connection = null, ?ImapConnectorInterface $connector = null, int $maxMessageBytes = 26_214_400, int $maxUidsPerRun = 100_000): ImapMailboxGateway
    {
        if ($connection instanceof ImapConnectionInterface) {
            $stub = $this->createStub(ImapConnectorInterface::class);
            $stub->method('connect')->willReturn($connection);
            $connector = $stub;
        }
        $dns = $this->createStub(HostnameDnsLookupInterface::class);
        $dns->method('dnsGetRecord')->willReturnCallback(static fn (string $host, int $type): array => $host === 'imap.example.com' && $type === DNS_A ? [['ip' => '93.184.215.14']] : []);
        $dns->method('hostByNameL')->willReturn(false);

        return new ImapMailboxGateway(
            $connector ?? $this->server,
            $this->accounts,
            new ImapHostGuard([], false, $dns),
            new GraphMessageNormalizer(new MailHtmlSanitizer(RemoteImages::Blocked)),
            maxMessageBytes: $maxMessageBytes,
            logger: $this->log,
            maxUidsPerRun: $maxUidsPerRun,
        );
    }
}

/**
 * The server log without the connect / login / logout lines.
 *
 * @param list<string> $log
 *
 * @return list<string>
 */
function array_slice_log(array $log): array
{
    return array_values(array_filter($log, static fn (string $line): bool => $line !== 'connect' && $line !== 'logout' && !str_starts_with($line, 'login ')));
}
