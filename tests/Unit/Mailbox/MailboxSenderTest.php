<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox;

use ArrayObject;
use InvalidArgumentException;
use LogicException;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSendOptions;
use Nowo\MailKitBundle\Mailbox\Event\MailboxGrantFailedEvent;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxNotActive;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxSendFailed;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxSendInProgress;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxSendKeyConflict;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxSendOutcomeUnknown;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxTokenUnavailable;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Command\MailboxPurgeCommand;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\DeliverSentCopy;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\ReconcileMailboxSend;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxPurgeRun;
use Nowo\MailKitBundle\Mailbox\Value\ExclusionDecision;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxAccessToken;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxStatus;
use Nowo\MailKitBundle\Mailbox\Value\MessageOrigin;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingAttachment;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingKind;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingMailboxMail;
use Nowo\MailKitBundle\Mailbox\Value\ProviderCall;
use Nowo\MailKitBundle\Mailbox\Value\ProviderMessageId;
use Nowo\MailKitBundle\Mailbox\Value\SentMessage;
use Nowo\MailKitBundle\Sender\MailAddress;
use Nowo\MailKitBundle\Tests\Support\FullTemporaryDisk;
use Nowo\MailKitBundle\Tests\Support\MailboxGraphFake;
use Nowo\MailKitBundle\Tests\Support\MailboxHarness;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use Nowo\MailKitBundle\Tests\Support\RecordingPurgeHold;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function base64_encode;
use function count;
use function explode;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;

/**
 * 2.5.0 part 2: sending from a delegated mailbox end to end on SQLite with the fake Graph (draft + send, Q-MB-1), the
 * idempotency state machine (claim, takeover, ambiguous submit reconciled by the draft state, never resent blindly),
 * the account check before every send, limits, the sent copy and the background reconcile. Fake tokens only.
 */
final class MailboxSenderTest extends TestCase
{
    use MailboxHarness;

    private const KEY = 'beacon-draft-0001';

    private MailboxId $ana;

    protected function setUp(): void
    {
        $this->harness(sendOptions: new MailboxSendOptions(staleClaimSeconds: 120, maxAttempts: 3));
        $this->ana = new MailboxId('mbx-ana');
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox']));
        $this->mailboxStore->insertMailbox($this->ana, MailboxProvider::Graph);
        $this->graph->messages['orig-1'] = MailboxGraphFake::message('orig-1');
    }

    public function testANewMessageIsSentOnceWithItsSentCopy(): void
    {
        $small = OutgoingAttachment::fromString('hello', 'note.txt', 'text/plain');
        $large = OutgoingAttachment::fromString(str_repeat('x', 4_000_000), 'big.bin', 'application/octet-stream');
        $mail  = $this->mail(attachments: [$small, $large], bcc: [new MailAddress('boss@example.org')], html: '<p onclick="x()">Hi <img src="https://tracker.example.net/p.gif"></p><script>alert(1)</script>');

        $sent = $this->sender->send($this->ana, $mail);
        self::assertSame('DRAFT-1', $sent->id->value);
        self::assertSame('DRAFT-1@ana.example.com', $sent->internetMessageId);
        self::assertSame('conv-DRAFT-1', $sent->providerThreadId);
        self::assertSame('provider:graph:conv-DRAFT-1', $sent->threadKey->value);
        self::assertFalse($sent->replayed);
        self::assertSame(['DRAFT-1'], $this->graph->delivered);

        $mime = $this->graph->mime['DRAFT-1'];
        self::assertStringContainsString('From: ana@example.com', $mime);
        self::assertStringContainsString('To: Pedro <pedro@example.org>', $mime);
        self::assertStringNotContainsString('boss@example.org', $mime, 'Bcc never in the MIME');
        self::assertStringNotContainsString('<script', $mime);
        self::assertStringNotContainsString('onclick', $mime);
        self::assertStringNotContainsString('tracker.example.net', $mime, 'remote images are not sent');
        self::assertMatchesRegularExpression('/Message-ID: <[0-9a-f]{32}\.mailkit@example\.com>/', $mime);
        self::assertSame([['bccRecipients' => [['emailAddress' => ['address' => 'boss@example.org']]]]], $this->graph->patches['DRAFT-1']);
        self::assertCount(2, $this->graph->added['DRAFT-1']);
        self::assertSame('aGVsbG8=', $this->graph->added['DRAFT-1'][0]['contentBytes']);
        self::assertSame(4_000_000, $this->graph->added['DRAFT-1'][1]['AttachmentItem']['size']);
        foreach ($this->graph->matching('outlook.office.com/upload/') as $chunk) {
            self::assertSame('', $chunk['authorization'], 'the upload host never gets the token');
        }
        self::assertCount(2, $this->graph->matching('outlook.office.com/upload/', 'PUT'));
        self::assertContains('upload', array_values(array_map(static fn (ProviderCall $c): string => $c->operation, $this->ports->calls)));

        // The sent copy reaches the sink although Sent Items is not followed, without the exclusion policy.
        $this->ports->policy = static fn (): ExclusionDecision => ExclusionDecision::exclude('all');
        self::assertInstanceOf(DeliverSentCopy::class, $this->bus->messages[0]);
        self::assertEquals([new DelayStamp(5000)], $this->bus->stamps[0]);
        self::assertSame([], $this->drain());
        $copy = $this->ports->stored['mbx-ana' . "\n" . 'DRAFT-1'];
        self::assertSame(MessageOrigin::SentCopy, $copy->origin);
        self::assertSame('sentitems', $copy->folder->key);
        self::assertTrue($copy->fromMailbox);
        self::assertSame([], $this->ports->envelopes);

        // A retry with the same key sends nothing and answers the same ids.
        $again = $this->sender->send($this->ana, $mail);
        self::assertTrue($again->replayed);
        self::assertSame('DRAFT-1', $again->id->value);
        self::assertSame($sent->sentAt->getTimestamp(), $again->sentAt->getTimestamp());
        self::assertSame(['DRAFT-1'], $this->graph->drafts);
        self::assertSame(['DRAFT-1'], $this->graph->sendCalls);

        // The same key for another message is refused.
        try {
            $this->sender->send($this->ana, $this->mail(subject: 'Another'));
            self::fail('The key names another message.');
        } catch (MailboxSendKeyConflict) {
        }
        self::assertSame(['DRAFT-1'], $this->graph->drafts);
    }

    public function testAnAttachmentCutByAFullDiskIsNeverSent(): void
    {
        $bytes = str_repeat('0123456789', 10);
        $send  = fn (): SentMessage => $this->sender->send($this->ana, $this->mail(attachments: [OutgoingAttachment::fromString($bytes, 'plan.txt', 'text/plain')]));

        foreach ([0, 40, 99] as $room) {
            $failure = FullTemporaryDisk::during($room, static function () use ($send): ?MailboxProviderFailure {
                try {
                    $send();
                } catch (MailboxProviderFailure $failure) {
                    return $failure;
                }

                return null;
            });
            self::assertInstanceOf(MailboxProviderFailure::class, $failure, (string) $room);
            self::assertTrue($failure->isRetryable());
            self::assertSame([1, 0], [FullTemporaryDisk::$opened, FullTemporaryDisk::$open], 'the partial file is closed');
            self::assertNull($this->mailboxStore->sendRow($this->ana, self::KEY), 'the key is still free');
            self::assertSame([], $this->graph->drafts);
        }

        // The retry, with the same key, sends the whole file.
        $send();
        self::assertSame(['DRAFT-1'], $this->graph->sendCalls);
        self::assertSame(base64_encode($bytes), $this->graph->added['DRAFT-1'][0]['contentBytes']);
    }

    public function testRepliesAndForwardsPutTheHostsRecipientsAndBodyOnTheDraft(): void
    {
        $reply = $this->sender->send($this->ana, $this->mail(OutgoingKind::Reply, key: 'reply-key-000001', subject: null, html: '<p>Thanks</p><img src="https://x.example/a.png">'));
        self::assertSame('conv-orig-1', $reply->providerThreadId);
        self::assertCount(1, $this->graph->matching('/me/messages/orig-1/createReply', 'POST'));
        $patch = $this->graph->patches[$reply->id->value][0];
        self::assertSame([['emailAddress' => ['address' => 'pedro@example.org', 'name' => 'Pedro']]], $patch['toRecipients']);
        self::assertSame([], $patch['ccRecipients']);
        self::assertSame('html', $patch['body']['contentType']);
        self::assertStringNotContainsString('x.example', $patch['body']['content']);
        self::assertArrayNotHasKey('subject', $patch);

        $all = $this->sender->send($this->ana, $this->mail(OutgoingKind::ReplyAll, key: 'reply-key-000002', subject: 'Re: plan'));
        self::assertCount(1, $this->graph->matching('/me/messages/orig-1/createReplyAll', 'POST'));
        self::assertSame('Re: plan', $this->graph->patches[$all->id->value][0]['subject']);
        self::assertSame(['contentType' => 'text', 'content' => 'Hello'], $this->graph->patches[$all->id->value][0]['body']);

        $this->sender->send($this->ana, $this->mail(OutgoingKind::Forward, key: 'forward-key-0001', subject: null));
        self::assertCount(1, $this->graph->matching('/me/messages/orig-1/createForward', 'POST'));
        self::assertCount(3, $this->graph->delivered);

        // A reply to a message that no longer exists is refused for good.
        try {
            $this->sender->send($this->ana, $this->mail(OutgoingKind::Reply, key: 'reply-key-000003', inResponseTo: 'gone-1'));
            self::fail('The original is gone.');
        } catch (MailboxSendFailed $failure) {
            self::assertSame('not_found:ErrorItemNotFound', $failure->reason);
        }
        $this->expectException(MailboxSendFailed::class);
        $this->sender->send($this->ana, $this->mail(OutgoingKind::Reply, key: 'reply-key-000003', inResponseTo: 'gone-1'));
    }

    public function testAnotherAccountsTokenPausesTheMailboxAndSendsNothing(): void
    {
        $this->graph->account = ['id' => 'other-account', 'mail' => 'eve@example.org', 'userPrincipalName' => 'eve@example.org'];

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('The token belongs to another account.');
        } catch (MailboxGrantFailure $failure) {
            self::assertSame(GrantFailureReason::AccountMismatch, $failure->reason);
        }
        self::assertSame([], $this->graph->drafts);
        self::assertSame(MailboxStatus::PausedGrant, $this->engine->status($this->ana)->status);
        self::assertCount(1, array_filter($this->events->events, static fn (object $e): bool => $e instanceof MailboxGrantFailedEvent));
        self::assertSame('released', $this->row()['status']);

        $this->expectException(MailboxNotActive::class);
        $this->sender->send($this->ana, $this->mail());
    }

    public function testASecondWorkerWithTheSameKeySendsNothingWhileTheFirstIsInFlight(): void
    {
        $inner                 = null;
        $this->graph->override = function (string $method, string $path) use (&$inner): ?MockResponse {
            if ($method === 'POST' && str_contains($path, '/send') && !$inner instanceof Throwable) {
                try {
                    $this->sender->send($this->ana, $this->mail());
                } catch (Throwable $failure) {
                    $inner = $failure;
                }
            }

            return null;
        };
        self::assertFalse($this->sender->send($this->ana, $this->mail())->replayed);
        self::assertInstanceOf(MailboxSendInProgress::class, $inner);
        self::assertSame(['DRAFT-1'], $this->graph->delivered);
        self::assertTrue($this->sender->send($this->ana, $this->mail())->replayed);
    }

    public function testATransientFailureBeforeTheSubmitReleasesTheKeyForTheNextCall(): void
    {
        $switch                = new ArrayObject(['fail' => true]);
        $this->graph->override = static function (string $method, string $path) use ($switch): ?MockResponse {
            if ($switch['fail'] === true && $method === 'POST' && str_contains($path, '/attachments')) {
                return MailboxGraphFake::json(['error' => ['code' => 'ServiceUnavailable']], 503, ['retry-after' => '5']);
            }

            return null;
        };
        $mail = $this->mail(attachments: [OutgoingAttachment::fromString('a', 'a.txt')]);

        try {
            $this->sender->send($this->ana, $mail);
            self::fail('The attachment upload is throttled.');
        } catch (MailboxProviderFailure $failure) {
            self::assertTrue($failure->isRetryable());
        }
        self::assertSame(['DRAFT-1'], $this->graph->deleted, 'the unsent draft is deleted');
        self::assertSame('released', $this->row()['status']);
        self::assertNull($this->row()['provider_message_id']);

        $switch['fail'] = false;
        self::assertSame('DRAFT-2', $this->sender->send($this->ana, $mail)->id->value);
        self::assertSame(['DRAFT-2'], $this->graph->delivered);
    }

    public function testTheTokenPortAndGrantFailuresBeforeTheSubmitReleaseTheKey(): void
    {
        $this->ports->tokenOverride = static fn (): never => throw new MailboxTokenUnavailable();

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('No token.');
        } catch (MailboxTokenUnavailable) {
        }
        self::assertSame('released', $this->row()['status']);

        $this->ports->tokenOverride      = null;
        $this->ports->revoked['mbx-ana'] = GrantFailureReason::Revoked;

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Revoked.');
        } catch (MailboxGrantFailure) {
        }
        self::assertSame(MailboxStatus::PausedGrant, $this->engine->status($this->ana)->status);
        self::assertSame('released', $this->row()['status']);
        self::assertSame([], $this->graph->drafts);
    }

    public function testADefiniteRefusalOfTheDraftFailsTheKeyForGood(): void
    {
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && $path === '/v1.0/me/messages'
            ? MailboxGraphFake::json(['error' => ['code' => 'ErrorInvalidRecipients']], 400)
            : null;

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Refused.');
        } catch (MailboxSendFailed $failure) {
            self::assertSame('refused:ErrorInvalidRecipients', $failure->reason);
        }
        self::assertSame('failed', $this->row()['status']);
        $this->graph->override = null;

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('The key failed for good.');
        } catch (MailboxSendFailed $failure) {
            self::assertSame('refused:ErrorInvalidRecipients', $failure->reason);
        }
        self::assertSame([], $this->graph->drafts);
    }

    public function testAnAmbiguousSubmitIsReconciledByTheDraftStateAndNeverDuplicated(): void
    {
        $calls                 = 0;
        $this->graph->override = static function (string $method, string $path) use (&$calls): ?MockResponse {
            if ($method === 'POST' && str_contains($path, '/send') && ++$calls === 1) {
                return MailboxGraphFake::json(['error' => ['code' => 'GatewayTimeout']], 504);
            }

            return null;
        };

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('The submit timed out.');
        } catch (MailboxSendInProgress $pending) {
            self::assertTrue($pending->reconciling);
        }
        self::assertSame('sending', $this->row()['status']);
        self::assertInstanceOf(ReconcileMailboxSend::class, $this->bus->messages[0]);
        self::assertEquals([new DelayStamp(121_000)], $this->bus->stamps[0]);

        // Within the stale delay: nothing is submitted again.
        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Still reconciling.');
        } catch (MailboxSendInProgress $pending) {
            self::assertTrue($pending->reconciling);
        }
        self::assertSame(1, $this->submits());

        // The background reconcile, once stale: still a draft → that same draft is submitted again (one delivery).
        $this->clock->modify('+122 seconds');
        self::assertSame([], $this->drain());
        self::assertSame(2, $this->submits());
        self::assertSame(['DRAFT-1'], $this->graph->delivered);
        self::assertSame(['DRAFT-1'], $this->graph->drafts, 'no second draft');
        self::assertSame('sent', $this->row()['status']);
        self::assertTrue($this->sender->send($this->ana, $this->mail())->replayed);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function transientSubmits(): iterable
    {
        yield 'request timeout' => [408, '{}'];
        yield 'too early' => [425, '{}'];
        yield 'throttled' => [429, '{}'];
        yield 'throttled, answer over the size limit' => [429, str_repeat('x', 17_000_000)];
    }

    #[DataProvider('transientSubmits')]
    public function testATransientAnswerOfTheSubmitIsReconciledNotRefusedForGood(int $status, string $body): void
    {
        $calls                 = 0;
        $this->graph->override = static function (string $method, string $path) use (&$calls, $status, $body): ?MockResponse {
            return $method === 'POST' && str_contains($path, '/send') && ++$calls === 1 ? new MockResponse($body, ['http_code' => $status]) : null;
        };

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('The submit timed out.');
        } catch (MailboxSendInProgress $pending) {
            self::assertTrue($pending->reconciling);
        }
        self::assertSame('sending', $this->row()['status']);
        self::assertSame([], $this->graph->deleted);

        $this->clock->modify('+122 seconds');
        self::assertSame([], $this->drain());
        self::assertSame(['DRAFT-1'], $this->graph->drafts, 'no second draft');
        self::assertSame(['DRAFT-1'], $this->graph->delivered);
        self::assertSame('sent', $this->row()['status']);
    }

    public function testAnAmbiguousSubmitThatWasDeliveredIsMarkedSent(): void
    {
        $this->graph->override = function (string $method, string $path): ?MockResponse {
            if ($method === 'POST' && str_contains($path, '/send')) {
                $this->graph->deliver('DRAFT-1');

                return new MockResponse('', ['error' => 'Connection reset by peer.']);
            }

            return null;
        };
        $sent = $this->sender->send($this->ana, $this->mail());
        self::assertFalse($sent->replayed);
        self::assertSame(['DRAFT-1'], $this->graph->delivered);
        self::assertInstanceOf(DeliverSentCopy::class, $this->bus->messages[0]);
    }

    public function testADefinitelyRefusedSubmitFailsAndDeletesTheDraft(): void
    {
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && str_contains($path, '/send')
            ? MailboxGraphFake::json(['error' => ['code' => 'ErrorMessageSizeExceeded']], 400)
            : null;

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Refused.');
        } catch (MailboxSendFailed $failure) {
            self::assertSame('refused:ErrorMessageSizeExceeded', $failure->reason);
        }
        self::assertSame(['DRAFT-1'], $this->graph->deleted);
        self::assertSame('failed', $this->row()['status']);
        self::assertSame([], $this->graph->delivered);
    }

    public function testASubmittedDraftThatIsGoneIsUnknownAndNeverSentAgain(): void
    {
        $this->graph->override = function (string $method, string $path): ?MockResponse {
            if ($method === 'POST' && str_contains($path, '/send')) {
                unset($this->graph->messages['DRAFT-1']);

                return MailboxGraphFake::json(['error' => ['code' => 'InternalServerError']], 500);
            }

            return null;
        };

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Unknown.');
        } catch (MailboxSendOutcomeUnknown) {
        }
        self::assertSame('unknown', $this->row()['status']);
        $this->graph->override = null;
        $this->expectException(MailboxSendOutcomeUnknown::class);
        $this->sender->send($this->ana, $this->mail());
    }

    public function testAnUnreadableDraftStateStaysPendingUntilTheAttemptsRunOut(): void
    {
        $this->graph->override = static function (string $method, string $path): ?MockResponse {
            if (($method === 'POST' && str_contains($path, '/send')) || ($method === 'GET' && str_contains($path, 'isDraft'))) {
                return MailboxGraphFake::json(['error' => ['code' => 'ServiceUnavailable']], 503);
            }

            return null;
        };
        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            try {
                $this->sender->send($this->ana, $this->mail());
                self::fail('Pending.');
            } catch (MailboxSendInProgress $pending) {
                self::assertTrue($pending->reconciling);
            }
            $this->clock->modify('+121 seconds');
        }
        self::assertSame(3, $this->row()['attempts']);

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Out of attempts.');
        } catch (MailboxSendOutcomeUnknown) {
        }
        self::assertSame('unknown', $this->row()['status']);
        self::assertSame(1, $this->submits(), 'an unreadable draft is never resubmitted');
        self::assertSame([], $this->graph->delivered);
    }

    public function testAStaleDraftingClaimIsTakenOverAndItsDraftReplaced(): void
    {
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'PATCH'
            ? throw new RuntimeException('worker killed') : null;

        try {
            $this->sender->send($this->ana, $this->mail(bcc: [new MailAddress('boss@example.org')]));
            self::fail('Crashed.');
        } catch (Throwable) {
        }
        // The crash left the row `drafting` (as if the worker died); simulate it by restoring the state.
        $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_send SET status = 'drafting', provider_message_id = 'DRAFT-1'");
        $this->graph->messages['DRAFT-1'] = MailboxGraphFake::message('DRAFT-1', ['isDraft' => true]);
        $this->graph->override            = null;

        try {
            $this->sender->send($this->ana, $this->mail(bcc: [new MailAddress('boss@example.org')]));
            self::fail('Not stale yet.');
        } catch (MailboxSendInProgress $busy) {
            self::assertFalse($busy->reconciling);
        }
        $this->clock->modify('+121 seconds');
        $sent = $this->sender->send($this->ana, $this->mail(bcc: [new MailAddress('boss@example.org')]));
        self::assertSame('DRAFT-2', $sent->id->value);
        self::assertContains('DRAFT-1', $this->graph->deleted);
        self::assertSame(['DRAFT-2'], $this->graph->delivered);
    }

    public function testAPreviousDraftSentByHandOrUnreadableIsNeverSentAgain(): void
    {
        $this->sender->send($this->ana, $this->mail(key: 'other-key-000001'));
        $this->graph->delivered = [];
        $this->mailboxConnection->executeStatement("INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES ('mbx-ana', ?, ?, 'released', 't0', 'DRAFT-1', 1, 0, 0, 0)", [self::KEY, $this->mail()->fingerprint()]);

        // DRAFT-1 reads as sent: the key's message may have left; nothing is sent again.
        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Sent elsewhere.');
        } catch (MailboxSendOutcomeUnknown) {
        }
        self::assertSame('unknown', $this->row()['status']);

        $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_send SET status = 'released', provider_message_id = 'DRAFT-9' WHERE idempotency_key = ?", [self::KEY]);
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, 'DRAFT-9') ? MailboxGraphFake::json([], 500) : null;

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Unreadable previous draft.');
        } catch (MailboxProviderFailure $failure) {
            self::assertTrue($failure->isRetryable());
        }
        self::assertSame('released', $this->row()['status']);
        self::assertSame('DRAFT-9', $this->row()['provider_message_id']);

        // Gone: a new draft is sent.
        $this->graph->override = null;
        self::assertSame('DRAFT-2', $this->sender->send($this->ana, $this->mail())->id->value);
    }

    public function testALostClaimDuringTheUploadStopsWithoutSending(): void
    {
        $this->graph->override = function (string $method, string $path): ?MockResponse {
            if ($method === 'PUT') {
                $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_send SET claim_token = 'another-worker'");
            }

            return null;
        };

        try {
            $this->sender->send($this->ana, $this->mail(attachments: [OutgoingAttachment::fromString(str_repeat('y', 3_000_000), 'big.bin')]));
            self::fail('The claim was taken over.');
        } catch (MailboxSendInProgress $busy) {
            self::assertFalse($busy->reconciling);
        }
        self::assertSame([], $this->graph->sendCalls);
        self::assertSame(['DRAFT-1'], $this->graph->deleted);
        self::assertCount(1, $this->graph->matching('outlook.office.com/upload/', 'DELETE'), 'the upload session is cancelled');
        self::assertSame('drafting', $this->row()['status'], 'the row is the new holder\'s');
    }

    public function testATakenOverSubmitAnswersWhatTheNewHolderRecorded(): void
    {
        $this->graph->override = function (string $method, string $path): ?MockResponse {
            if ($method === 'POST' && str_contains($path, '/send')) {
                $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_send SET claim_token = 'another-worker'");
            }

            return null;
        };

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Taken over.');
        } catch (MailboxSendInProgress $busy) {
            self::assertTrue($busy->reconciling);
        }

        $this->graph->override = function (string $method, string $path): ?MockResponse {
            if ($method === 'POST' && str_contains($path, '/send')) {
                $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_send SET claim_token = 'another-worker', status = 'sent', sent_at = 1");
            }

            return null;
        };
        self::assertTrue($this->sender->send($this->ana, $this->mail(key: 'second-key-00001'))->replayed);
    }

    public function testGrantFailuresAroundTheSubmitKeepTheKeySending(): void
    {
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && str_contains($path, '/send')
            ? MailboxGraphFake::json(['error' => ['code' => 'InvalidAuthenticationToken']], 401)
            : null;

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Revoked.');
        } catch (MailboxGrantFailure $failure) {
            self::assertSame(GrantFailureReason::Revoked, $failure->reason);
        }
        self::assertSame('sending', $this->row()['status']);
        self::assertSame(MailboxStatus::PausedGrant, $this->engine->status($this->ana)->status);

        // After resume, the next call reconciles: still a draft → submitted once.
        $this->mailboxStore->activate($this->ana);
        $this->graph->override = null;
        $this->clock->modify('+121 seconds');
        self::assertTrue($this->sender->send($this->ana, $this->mail())->replayed);
        self::assertSame(['DRAFT-1'], $this->graph->delivered);

        // A refused state read after an ambiguous submit pauses too.
        $this->graph->override = static function (string $method, string $path): ?MockResponse {
            if ($method === 'POST' && str_contains($path, '/send')) {
                return MailboxGraphFake::json([], 503);
            }
            if ($method === 'GET' && str_contains($path, 'isDraft')) {
                return MailboxGraphFake::json(['error' => ['code' => 'InvalidAuthenticationToken']], 401);
            }

            return null;
        };

        try {
            $this->sender->send($this->ana, $this->mail(key: 'second-key-00001'));
            self::fail('Revoked.');
        } catch (MailboxGrantFailure) {
        }
        self::assertSame('sending', $this->row('second-key-00001')['status']);

        // The reconcile of that key pauses again when the account changed meanwhile.
        $this->mailboxStore->activate($this->ana);
        $this->clock->modify('+121 seconds');
        $this->graph->account = ['id' => 'other-account', 'mail' => 'eve@example.org'];

        try {
            $this->sender->send($this->ana, $this->mail(key: 'second-key-00001'));
            self::fail('Another account.');
        } catch (MailboxGrantFailure $failure) {
            self::assertSame(GrantFailureReason::AccountMismatch, $failure->reason);
        }
        self::assertSame('sending', $this->row('second-key-00001')['status']);
    }

    public function testTheBackgroundReconcile(): void
    {
        self::assertTrue($this->sender->reconcile($this->ana, 'missing-key-0001'));
        $this->sender->send($this->ana, $this->mail());
        self::assertTrue($this->sender->reconcile($this->ana, self::KEY), 'already sent');

        $this->graph->override = static fn (string $method, string $path): ?MockResponse => ($method === 'POST' && str_contains($path, '/send')) || ($method === 'GET' && str_contains($path, 'isDraft'))
            ? MailboxGraphFake::json([], 503)
            : null;

        try {
            $this->sender->send($this->ana, $this->mail(key: 'second-key-00001'));
        } catch (MailboxSendInProgress) {
        }
        self::assertFalse($this->sender->reconcile($this->ana, 'second-key-00001'), 'not stale yet');
        $this->clock->modify('+121 seconds');
        self::assertFalse($this->sender->reconcile($this->ana, 'second-key-00001'), 'still unreadable');
        $this->clock->modify('+121 seconds');
        $this->mailboxStore->pauseByHost($this->ana);
        self::assertTrue($this->sender->reconcile($this->ana, 'second-key-00001'), 'paused: the next send() reconciles');
        $this->mailboxStore->activate($this->ana);

        // A gone draft settles as unknown.
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'GET' && str_contains($path, 'isDraft') ? MailboxGraphFake::json(['error' => ['code' => 'ErrorItemNotFound']], 404) : null;
        self::assertTrue($this->sender->reconcile($this->ana, 'second-key-00001'));
        self::assertSame('unknown', $this->row('second-key-00001')['status']);
    }

    public function testTheHandlerRetriesTheSentCopyAndTheReconcileABoundedNumberOfTimes(): void
    {
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'GET' && str_contains($path, '/me/messages/DRAFT-1?')
            ? MailboxGraphFake::json(['error' => ['code' => 'ErrorItemNotFound']], 404)
            : null;
        $this->sender->send($this->ana, $this->mail());
        self::assertSame([], $this->drain());
        self::assertSame([], $this->ports->stored);
        self::assertCount(3, $this->graph->matching('/me/messages/DRAFT-1?', 'GET'));
        self::assertTrue($this->log->has('Mailbox sent copy not found after the last attempt; a sweep of a followed Sent Items delivers it.'));

        $this->handler->sentCopy(new DeliverSentCopy('bad id', 'DRAFT-1'));
        $this->handler->sentCopy(new DeliverSentCopy('mbx-ana', 'bad id'));
        $this->handler->reconcile(new ReconcileMailboxSend('mbx-ana', 'short'));
        self::assertSame([], $this->bus->messages);

        // Not settled → tried again later, at most MAX_DELAYED_ATTEMPTS times.
        $this->handler->reconcile(new ReconcileMailboxSend('mbx-ana', 'no-such-key-0001', 0));
        self::assertSame([], $this->bus->messages, 'nothing to reconcile');
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && str_contains($path, '/send') ? MailboxGraphFake::json([], 503) : null;

        try {
            $this->sender->send($this->ana, $this->mail(key: 'second-key-00001'));
        } catch (MailboxSendInProgress) {
        }
        $this->bus->messages = [];
        $this->bus->stamps   = [];
        $this->handler->reconcile(new ReconcileMailboxSend('mbx-ana', 'second-key-00001', 0));
        self::assertEquals([new ReconcileMailboxSend('mbx-ana', 'second-key-00001', 1)], $this->bus->messages);
        $this->handler->reconcile(new ReconcileMailboxSend('mbx-ana', 'second-key-00001', 9));
        self::assertCount(1, $this->bus->messages);
        self::assertTrue($this->log->has('Mailbox send still unsettled after the last background reconcile; the next send() with the key reconciles it.'));
    }

    public function testGuardsAndLimits(): void
    {
        $this->mailboxConnection->beginTransaction();

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Inside a transaction.');
        } catch (LogicException) {
        } finally {
            $this->mailboxConnection->rollBack();
        }

        $this->harness(sendOptions: new MailboxSendOptions(maxRecipients: 1, maxAttachments: 1, maxAttachmentBytes: 10, maxMessageBytes: 30, maxHtmlBytes: 1024, maxTextBytes: 1024));
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox']));
        $this->mailboxStore->insertMailbox($this->ana, MailboxProvider::Graph);
        $cases = [
            $this->mail(cc: [new MailAddress('cc@example.org')]),
            $this->mail(text: str_repeat('t', 1025)),
            $this->mail(html: str_repeat('h', 1025)),
            $this->mail(attachments: [OutgoingAttachment::fromString('a', 'a'), OutgoingAttachment::fromString('b', 'b')]),
            $this->mail(attachments: [OutgoingAttachment::fromString(str_repeat('a', 11), 'a')]),
            $this->mail(attachments: [OutgoingAttachment::fromString(str_repeat('a', 10), 'a')], text: str_repeat('t', 25)),
        ];
        foreach ($cases as $i => $mail) {
            try {
                $this->sender->send($this->ana, $mail);
                self::fail('Limit ' . $i);
            } catch (InvalidArgumentException) {
            }
        }
        self::assertSame(0, (int) $this->mailboxConnection->fetchOne('SELECT COUNT(*) FROM mail_kit_mailbox_send'));

        $this->mailboxStore->pauseByHost($this->ana);
        $this->expectException(MailboxNotActive::class);
        $this->sender->send($this->ana, $this->mail());
    }

    public function testFailuresAroundTheStoreAndTheBusNeverHideTheOutcome(): void
    {
        // The sent copy cannot be enqueued: the send still succeeds.
        $this->bus->failure = new RuntimeException('bus down');
        self::assertFalse($this->sender->send($this->ana, $this->mail())->replayed);
        self::assertTrue($this->log->has('Mailbox sent copy could not be enqueued.'));

        // The reconcile cannot be enqueued: pending all the same.
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && str_contains($path, '/send') ? MailboxGraphFake::json([], 503) : null;

        try {
            $this->sender->send($this->ana, $this->mail(key: 'second-key-00001'));
            self::fail('Pending.');
        } catch (MailboxSendInProgress) {
        }
        self::assertTrue($this->log->has('Mailbox send reconcile could not be enqueued; the next send() with the key reconciles it.'));
        $this->bus->failure = null;

        // A row deleted between the claim and the read (purge, disconnect): the caller retries.
        $this->graph->override = null;
        $this->mailboxConnection->executeStatement("CREATE TRIGGER ghost_claim BEFORE INSERT ON mail_kit_mailbox_send WHEN NEW.idempotency_key = 'ghost-key-000001' BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: mail_kit_mailbox_send.idempotency_key'); END");

        try {
            $this->sender->send($this->ana, $this->mail(key: 'ghost-key-000001'));
            self::fail('The row vanished.');
        } catch (MailboxSendInProgress $busy) {
            self::assertFalse($busy->reconciling);
        }

        // A sent row without ids (hand-edited) is reported unknown rather than invented.
        $this->mailboxConnection->executeStatement("INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, attempts, row_version, claimed_at, updated_at) VALUES ('mbx-ana', 'third-key-000001', ?, 'sent', 't', 1, 0, 0, 0)", [$this->mail(key: 'third-key-000001')->fingerprint()]);

        try {
            $this->sender->send($this->ana, $this->mail(key: 'third-key-000001'));
            self::fail('A sent row without ids is unknown.');
        } catch (MailboxSendOutcomeUnknown) {
        }

        // A sending row without a draft id cannot be reconciled: unknown.
        $this->mailboxConnection->executeStatement("INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, attempts, row_version, claimed_at, updated_at) VALUES ('mbx-ana', 'fourth-key-00001', ?, 'sending', 't', 1, 0, 0, 0)", [$this->mail(key: 'fourth-key-00001')->fingerprint()]);
        $this->expectException(MailboxSendOutcomeUnknown::class);
        $this->sender->send($this->ana, $this->mail(key: 'fourth-key-00001'));
    }

    public function testRareRacesAndFailuresOnTheWayStayOnTheSafeSide(): void
    {
        // The claim is taken over right after the draft was created: our draft is deleted, nothing is sent.
        $this->graph->override = function (string $method, string $path): ?MockResponse {
            if ($method === 'POST' && $path === '/v1.0/me/messages') {
                $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_send SET claim_token = 'another-worker'");
            }

            return null;
        };

        try {
            $this->sender->send($this->ana, $this->mail(cc: [new MailAddress('cc@example.org', 'Cc')]));
            self::fail('Taken over.');
        } catch (MailboxSendInProgress) {
        }
        self::assertSame(['DRAFT-1'], $this->graph->deleted);
        self::assertStringContainsString('Cc: Cc <cc@example.org>', $this->graph->mime['DRAFT-1']);

        // The abandoned claim cannot be recorded: the original failure still reaches the caller.
        $this->mailboxConnection->executeStatement("CREATE TRIGGER no_release BEFORE UPDATE ON mail_kit_mailbox_send WHEN NEW.status = 'released' BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && $path === '/v1.0/me/messages' ? MailboxGraphFake::json([], 503) : null;

        try {
            $this->sender->send($this->ana, $this->mail(key: 'second-key-00001'));
            self::fail('Throttled.');
        } catch (MailboxProviderFailure $failure) {
            self::assertTrue($failure->isRetryable());
        }
        self::assertTrue($this->log->has('Mailbox send: the abandoned claim could not be recorded; it is taken over once stale.'));
        $this->mailboxConnection->executeStatement('DROP TRIGGER no_release');

        // The draft of a failed attempt can be neither read nor deleted: its id stays for the next holder.
        foreach (['GET' => 'isDraft', 'DELETE' => 'DRAFT-'] as $verb => $fragment) {
            $key                   = 'third-key-' . $verb . '-01';
            $this->graph->override = static function (string $method, string $path) use ($verb, $fragment): ?MockResponse {
                if ($method === 'POST' && str_contains($path, '/attachments')) {
                    return MailboxGraphFake::json([], 503);
                }
                if ($method === $verb && str_contains($path, $fragment)) {
                    return MailboxGraphFake::json(['error' => ['code' => 'InvalidAuthenticationToken']], $verb === 'GET' ? 401 : 500);
                }

                return null;
            };

            try {
                $this->sender->send($this->ana, $this->mail(key: $key, attachments: [OutgoingAttachment::fromString('a', 'a.txt')]));
                self::fail('Throttled.');
            } catch (MailboxProviderFailure) {
            }
            self::assertSame('released', $this->row($key)['status']);
            self::assertNotNull($this->row($key)['provider_message_id'], $verb);
            $this->mailboxStore->activate($this->ana);
        }

        // The token port fails while the state of an ambiguous submit is read: pending, never resent.
        $issued                     = 0;
        $this->graph->override      = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && str_contains($path, '/send') ? MailboxGraphFake::json(['error' => ['code' => 'InvalidAuthenticationToken']], 401) : null;
        $this->ports->tokenOverride = static function () use (&$issued): ?MailboxAccessToken {
            if (++$issued > 1) {
                throw new MailboxTokenUnavailable();
            }

            return null;
        };

        try {
            $this->sender->send($this->ana, $this->mail(key: 'fourth-key-00001'));
            self::fail('Pending.');
        } catch (MailboxSendInProgress $pending) {
            self::assertTrue($pending->reconciling);
        }
        self::assertSame('sending', $this->row('fourth-key-00001')['status']);
        $this->ports->tokenOverride = null;

        // The account check of a reconcile is throttled: still pending.
        $this->clock->modify('+121 seconds');
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'GET' && str_starts_with($path, '/v1.0/me?') ? MailboxGraphFake::json([], 503) : null;

        try {
            $this->sender->send($this->ana, $this->mail(key: 'fourth-key-00001'));
            self::fail('Pending.');
        } catch (MailboxSendInProgress $pending) {
            self::assertTrue($pending->reconciling);
        }

        // Another worker wins the takeover between the read and the update.
        $this->clock->modify('+121 seconds');
        $this->graph->override = null;
        $this->mailboxConnection->executeStatement('CREATE TRIGGER lose_takeover BEFORE UPDATE ON mail_kit_mailbox_send WHEN NEW.attempts > OLD.attempts BEGIN SELECT RAISE(IGNORE); END');

        try {
            $this->sender->send($this->ana, $this->mail(key: 'fourth-key-00001'));
            self::fail('Lost the takeover.');
        } catch (MailboxSendInProgress $pending) {
            self::assertTrue($pending->reconciling);
        }
        $this->mailboxConnection->executeStatement('DROP TRIGGER lose_takeover');
        self::assertTrue($this->sender->send($this->ana, $this->mail(key: 'fourth-key-00001'))->replayed);

        // A sent copy of a paused mailbox is dropped.
        $this->mailboxStore->pauseByHost($this->ana);
        $this->bus->messages = [];
        $this->handler->sentCopy(new DeliverSentCopy('mbx-ana', 'DRAFT-9'));
        self::assertSame([], $this->bus->messages);
    }

    public function testResumeReconcilesTheKeysAGrantFailureLeftSending(): void
    {
        // Audit ZBUv-L2: a grant failure at the submit keeps the key `sending`; resume() enqueues its reconcile, so the
        // host need not call send() with that key again.
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && str_ends_with($path, '/send') ? MailboxGraphFake::json(['error' => ['code' => 'InvalidAuthenticationToken']], 401) : null;

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Revoked.');
        } catch (MailboxGrantFailure) {
        }
        self::assertSame('sending', $this->row()['status']);
        $this->graph->override = null;
        self::assertSame(MailboxStatus::Active, $this->engine->resume($this->ana)->status);
        $reconciles = array_values(array_filter($this->bus->messages, static fn (object $m): bool => $m instanceof ReconcileMailboxSend));
        self::assertEquals([new ReconcileMailboxSend('mbx-ana', self::KEY)], $reconciles);

        // Once stale, the background reconcile submits that same draft once; nothing else is sent.
        $this->clock->modify('+121 seconds');
        $this->drain();
        self::assertSame('sent', $this->row()['status']);
        self::assertSame(['DRAFT-1'], $this->graph->delivered);

        // An enqueue failure on resume is logged; the next send() with the key still reconciles it.
        $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_send SET status = 'sending'");
        $this->engine->pause($this->ana);
        $this->bus->messages = [];
        $this->bus->failure  = new RuntimeException('transport down (fixture)');

        try {
            // The folder sweeps enqueued after the reconcile meet the same failure and are thrown as before.
            $this->engine->resume($this->ana);
        } catch (RuntimeException) {
        }
        self::assertTrue($this->log->has('Mailbox send reconcile could not be enqueued on resume'));
        $this->bus->failure = null;
    }

    public function testTheRefreshedTokenOfThe401RetryIsCheckedAgainstTheMailboxAccount(): void
    {
        // Audit ZBU-L2: after a submit 401 the fresh token belongs to another account: nothing is submitted again.
        $graph           = $this->graph;
        $graph->override = static function (string $method, string $path) use ($graph): ?MockResponse {
            if ($method === 'POST' && str_ends_with($path, '/send')) {
                $graph->account = ['id' => 'other-account', 'mail' => 'eve@example.org'];

                return MailboxGraphFake::json(['error' => ['code' => 'InvalidAuthenticationToken']], 401);
            }

            return null;
        };

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Another account.');
        } catch (MailboxGrantFailure $failure) {
            self::assertSame(GrantFailureReason::AccountMismatch, $failure->reason);
        }
        self::assertSame(1, $this->submits());
        self::assertSame([], $this->graph->delivered);
        self::assertSame('sending', $this->row()['status']);
        self::assertSame(MailboxStatus::PausedGrant, $this->engine->status($this->ana)->status);

        // The account read itself fails after the 401: decided by the draft state, nothing submitted again.
        $this->mailboxStore->activate($this->ana);
        $graph->account  = ['id' => MailboxGraphFake::ACCOUNT_ID, 'mail' => 'Ana@Example.com', 'userPrincipalName' => 'ana@example.com'];
        $first           = true;
        $graph->override = static function (string $method, string $path) use (&$first): ?MockResponse {
            if ($method === 'POST' && str_ends_with($path, '/send')) {
                return MailboxGraphFake::json(['error' => ['code' => 'InvalidAuthenticationToken']], 401);
            }
            if ($method === 'GET' && str_starts_with($path, '/v1.0/me') && !str_contains($path, 'messages') && !$first) {
                return MailboxGraphFake::json([], 503);
            }
            if ($method === 'GET' && str_starts_with($path, '/v1.0/me') && !str_contains($path, 'messages')) {
                $first = false;
            }

            return null;
        };

        try {
            $this->sender->send($this->ana, $this->mail(key: 'second-key-00001'));
            self::fail('Pending.');
        } catch (MailboxSendInProgress $pending) {
            self::assertTrue($pending->reconciling);
        }
        self::assertSame(2, $this->submits());
        self::assertSame([], $this->graph->delivered);
    }

    public function testASentMessageWhoseRowCannotBeWrittenIsReconciledNotFailed(): void
    {
        // Audit ZBU-I5: Graph sent it, the `sent` write throws: the caller is told to retry with the same key.
        $this->mailboxConnection->executeStatement("CREATE TRIGGER no_sent BEFORE UPDATE ON mail_kit_mailbox_send WHEN NEW.status = 'sent' BEGIN SELECT RAISE(ABORT, 'disk full'); END");

        try {
            $this->sender->send($this->ana, $this->mail());
            self::fail('Pending.');
        } catch (MailboxSendInProgress $pending) {
            self::assertTrue($pending->reconciling);
        }
        self::assertSame(['DRAFT-1'], $this->graph->delivered);
        self::assertTrue($this->log->has('the message was sent but its row could not be recorded'));
        self::assertInstanceOf(ReconcileMailboxSend::class, $this->bus->messages[0]);

        $this->mailboxConnection->executeStatement('DROP TRIGGER no_sent');
        $this->clock->modify('+121 seconds');
        self::assertTrue($this->sender->send($this->ana, $this->mail())->replayed);
        self::assertSame(['DRAFT-1'], $this->graph->delivered);
    }

    public function testEverySubmitIsPrecededByAHeartbeatAndInsideItsWindow(): void
    {
        // A 401 on the submit: the sender refreshes the token, renews its claim and submits once more.
        $first                 = true;
        $this->graph->override = static function (string $method, string $path) use (&$first): ?MockResponse {
            if ($first && $method === 'POST' && str_ends_with($path, '/send')) {
                $first = false;

                return MailboxGraphFake::json(['error' => ['code' => 'InvalidAuthenticationToken']], 401);
            }

            return null;
        };
        self::assertFalse($this->sender->send($this->ana, $this->mail())->replayed);
        self::assertSame(2, $this->submits());
        self::assertCount(1, $this->ports->rejectedTokens);
        self::assertSame(['DRAFT-1'], $this->graph->delivered);

        // The token refresh after the 401 outlasts half the stale delay: no second submit (ZAV-L1 a).
        $this->graph->override      = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && str_ends_with($path, '/send') ? MailboxGraphFake::json(['error' => ['code' => 'InvalidAuthenticationToken']], 401) : null;
        $issued                     = 0;
        $clock                      = $this->clock;
        $this->ports->tokenOverride = static function () use (&$issued, $clock): ?MailboxAccessToken {
            if (++$issued === 2) {
                $clock->modify('+61 seconds');
            }

            return null;
        };

        try {
            $this->sender->send($this->ana, $this->mail(key: 'second-key-00001'));
            self::fail('Out of the submit window.');
        } catch (MailboxSendInProgress $pending) {
            self::assertTrue($pending->reconciling);
        }
        self::assertSame(3, $this->submits());
        self::assertSame('sending', $this->row('second-key-00001')['status']);
        self::assertTrue($this->log->has('Mailbox send: the submit window passed (slow token refresh); reconciled by the draft state later.'));

        // Another worker took the claim over while the token was refreshed: the heartbeat fails, nothing is submitted.
        $issued                     = 0;
        $connection                 = $this->mailboxConnection;
        $this->ports->tokenOverride = static function () use (&$issued, $connection): ?MailboxAccessToken {
            if (++$issued === 2) {
                $connection->executeStatement("UPDATE mail_kit_mailbox_send SET claim_token = 'another-worker' WHERE idempotency_key = 'third-key-000001'");
            }

            return null;
        };

        try {
            $this->sender->send($this->ana, $this->mail(key: 'third-key-000001'));
            self::fail('The claim was lost.');
        } catch (MailboxSendInProgress $lost) {
            self::assertTrue($lost->reconciling);
        }
        self::assertSame(4, $this->submits());
        $this->ports->tokenOverride = null;
    }

    public function testTheSentCopyOfAMessageMailKitDidNotSendIsDropped(): void
    {
        $this->graph->messages['FOREIGN-1'] = MailboxGraphFake::message('FOREIGN-1');
        $this->handler->sentCopy(new DeliverSentCopy('mbx-ana', 'FOREIGN-1'));
        self::assertSame([], $this->ports->stored);
        self::assertTrue($this->log->has('Mailbox sent copy dropped: no send of this mailbox has that id.'));
    }

    public function testAReconcileInsideATransactionIsAcknowledgedOnce(): void
    {
        $this->mailboxConnection->beginTransaction();
        $this->handler->reconcile(new ReconcileMailboxSend('mbx-ana', 'some-key-0000001'));
        $this->mailboxConnection->rollBack();
        self::assertSame([], $this->bus->messages);
        self::assertTrue($this->log->has('Mailbox send reconcile skipped: it runs inside a transaction on the mailbox connection'));
    }

    public function testPurgeDeletesLeftoverDraftsOnlyWhenTheyAreDrafts(): void
    {
        $insert = function (string $key, string $status, string $draft, string $mailbox = 'mbx-ana'): void {
            $this->mailboxConnection->executeStatement('INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 1, 0, 0, 0)', [$mailbox, $key, 'h', $status, 't', $draft]);
        };
        foreach (['LEFT-1', 'LEFT-2', 'SENT-1', 'ERR-1'] as $id) {
            $this->graph->messages[$id] = MailboxGraphFake::message($id, ['isDraft' => $id !== 'SENT-1']);
        }
        $insert('key-left-0000001', 'released', 'LEFT-1');
        $insert('key-left-0000002', 'failed', 'LEFT-2');
        $insert('key-sent-0000001', 'released', 'SENT-1');
        $insert('key-gone-0000001', 'released', 'GONE-1');
        $insert('key-err-00000001', 'released', 'ERR-1');
        $insert('key-other-000001', 'released', 'LEFT-9', 'mbx-unknown');
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'DELETE' && str_contains($path, 'ERR-1') ? MailboxGraphFake::json([], 500) : null;

        $this->clock->modify('+8 days');
        $command = new CommandTester(new MailboxPurgeCommand($this->mailboxStore, 'P7D', $this->clock, $this->sender));
        self::assertSame(0, $command->execute(['--drafts' => true]));
        self::assertStringContainsString('2 leftover draft(s) deleted.', $command->getDisplay());
        self::assertSame(['LEFT-1', 'LEFT-2'], array_values(array_filter($this->graph->deleted, static fn (string $id): bool => $id !== 'ERR-1')));
        self::assertTrue($this->log->has('Mailbox orphan draft not deleted; retried by the next purge until its row is purged.'));
        // The draft that could not be deleted and the paused / unknown mailbox's row stay for the next run.
        self::assertSame(['key-err-00000001', 'key-other-000001'], $this->mailboxConnection->fetchFirstColumn('SELECT idempotency_key FROM mail_kit_mailbox_send ORDER BY idempotency_key'));
        $this->graph->override = null;
        self::assertSame(0, $command->execute(['--drafts' => true]));
        self::assertStringContainsString('1 leftover draft(s) deleted.', $command->getDisplay());
        self::assertSame(['key-other-000001'], $this->mailboxConnection->fetchFirstColumn('SELECT idempotency_key FROM mail_kit_mailbox_send'));
        self::assertSame(0, $command->execute([]));
        self::assertSame(0, (int) $this->mailboxConnection->fetchOne('SELECT COUNT(*) FROM mail_kit_mailbox_send'), 'without --drafts every settled row goes');
    }

    public function testADryRunWithDraftsReadsThemAndWritesNothing(): void
    {
        // 2.19.0: one read per leftover draft; no DELETE at the provider, no write here (no disconnect, no pause).
        foreach (['mbx-gone', 'mbx-paused', 'mbx-off', 'mbx-bad', 'mbx-held'] as $mailbox) {
            $this->mailboxStore->insertMailbox(new MailboxId($mailbox), MailboxProvider::Graph);
        }
        $this->mailboxStore->pauseByHost(new MailboxId('mbx-off'));
        $this->ports->add(MemoryMailboxPorts::settings('mbx-paused', paused: true));
        $this->ports->add(MemoryMailboxPorts::settings('mbx-bad'));
        $this->ports->add(MemoryMailboxPorts::settings('mbx-held'));
        $drafts = ['LEFT-1' => 'mbx-ana', 'SENT-1' => 'mbx-ana', 'GONE-1' => 'mbx-ana', 'ERR-1' => 'mbx-ana', 'OUT-1' => 'mbx-gone', 'OUT-2' => 'mbx-gone', 'OUT-3' => 'mbx-paused', 'OUT-4' => 'mbx-off', 'OUT-5' => 'mbx-bad', 'OUT-6' => 'mbx-held'];
        foreach ($drafts as $draft => $mailbox) {
            $this->mailboxConnection->executeStatement('INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 1, 0, 0, 0)', [$mailbox, 'key-' . $draft . '-000001', 'h', 'released', 't', $draft]);
            if ($draft !== 'GONE-1') {
                $this->graph->messages[$draft] = MailboxGraphFake::message($draft, ['isDraft' => $draft !== 'SENT-1']);
            }
        }
        $this->graph->override      = static fn (string $method, string $path): ?MockResponse => str_contains($path, 'ERR-1') ? MailboxGraphFake::json([], 500) : null;
        $this->ports->beforeMailbox = static fn (MailboxId $id): null => $id->value === 'mbx-bad' ? throw new RuntimeException('ana@example.com') : null;
        $this->clock->modify('+8 days');
        $rows = fn (): array => [
            $this->mailboxConnection->fetchAllAssociative('SELECT * FROM mail_kit_mailbox ORDER BY mailbox_id'),
            $this->mailboxConnection->fetchAllAssociative('SELECT * FROM mail_kit_mailbox_send ORDER BY idempotency_key'),
        ];
        $before = $rows();

        $command = new CommandTester(new MailboxPurgeCommand($this->mailboxStore, 'P7D', $this->clock, $this->sender, null, null, false, new RecordingPurgeHold(['mbx-held']), $this->log));
        self::assertSame(1, $command->execute(['--drafts' => true, '--dry-run' => true]), 'a mailbox failed, as in a real run');
        self::assertSame([
            'Dry run: nothing is deleted.',
            'Mailbox mbx-ana: 3 send row(s), 1 leftover draft(s), 0 writer row(s), 0 tracked link row(s).',
            'Mailbox mbx-gone: the directory no longer knows it; a run with --drafts disconnects it and deletes all its rows.',
            'Mailbox mbx-held, kept: 0 send row(s), 1 row(s) with a draft, 0 writer row(s), 0 tracked link row(s).',
            'Total: 3 send row(s), 1 leftover draft(s), 0 writer row(s), 0 tracked link row(s).',
            '1 row(s) kept.',
            '1 leftover draft(s) could not be read; not counted.',
            '1 mailbox(es) failed; see the log.',
            '',
        ], explode("\n", $command->getDisplay()));
        self::assertSame($before, $rows());
        self::assertSame([], $this->graph->deleted);
        self::assertCount(0, $this->graph->matching('/me/messages', 'DELETE'));
        self::assertCount(0, $this->graph->matching('OUT-'), 'no call for a mailbox that is not usable');

        // One mailbox: the others are neither read nor asked for.
        $this->graph->requests = [];
        self::assertSame(0, $command->execute(['--drafts' => true, '--mailbox' => 'mbx-paused', '--dry-run' => true]));
        self::assertSame([], $this->graph->requests);
        self::assertStringNotContainsString('mbx-ana', $command->getDisplay());

        // The real run deletes what was announced, and disconnects the mailbox the directory no longer knows.
        self::assertSame(0, $command->execute(['--drafts' => true, '--mailbox' => 'mbx-ana']));
        self::assertStringContainsString("1 leftover draft(s) deleted.\n3 send row(s) deleted.\n", $command->getDisplay());
        self::assertSame(['LEFT-1'], $this->graph->deleted);
        self::assertSame(1, $command->execute(['--drafts' => true]));
        self::assertFalse($this->mailboxStore->knowsMailbox(new MailboxId('mbx-gone')));
        self::assertSame(['key-ERR-1-000001', 'key-OUT-3-000001', 'key-OUT-4-000001', 'key-OUT-5-000001', 'key-OUT-6-000001'], $this->mailboxConnection->fetchFirstColumn('SELECT idempotency_key FROM mail_kit_mailbox_send ORDER BY idempotency_key'));
    }

    public function testAHoldPlacedAfterTheBatchWasAskedStopsTheDisconnect(): void
    {
        // 2.20.0: the directory no longer knows the mailbox; the hold comes between the question of the batch and its turn.
        $this->mailboxStore->insertMailbox(new MailboxId('mbx-gone'), MailboxProvider::Graph);
        $this->mailboxConnection->executeStatement("INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES ('mbx-gone', 'key-left-0000001', 'h', 'released', 't', 'LEFT-1', 1, 0, 0, 0)");
        $this->clock->modify('+8 days');
        foreach ([['--drafts' => true, '--dry-run' => true], ['--drafts' => true]] as $options) {
            $hold                       = new RecordingPurgeHold();
            $this->ports->beforeMailbox = static function () use ($hold): void {
                $hold->held = ['mbx-gone'];
            };
            $command = new CommandTester(new MailboxPurgeCommand($this->mailboxStore, 'P7D', $this->clock, $this->sender, null, null, false, $hold, $this->log));
            self::assertSame(0, $command->execute($options));
            self::assertSame([['mbx-gone'], ['mbx-gone']], array_slice($hold->calls, 0, 2), 'once for the batch, once before the disconnect');
            self::assertStringNotContainsString('no longer knows it', $command->getDisplay());
            self::assertStringContainsString('1 row(s) kept.', $command->getDisplay());
            self::assertTrue($this->mailboxStore->knowsMailbox(new MailboxId('mbx-gone')));
            self::assertSame(1, (int) $this->mailboxConnection->fetchOne("SELECT COUNT(*) FROM mail_kit_mailbox_send WHERE mailbox_id = 'mbx-gone'"));
        }
    }

    public function testADryRunCountsADraftWhoseReadThrowsAsNotRead(): void
    {
        $this->mailboxConnection->executeStatement("INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES ('mbx-ana', 'key-left-0000001', 'h', 'released', 't', 'LEFT-1', 1, 0, 0, 0)");
        $this->ports->revoked['mbx-ana'] = GrantFailureReason::Revoked;

        $run = new MailboxPurgeRun(dryRun: true);
        self::assertSame(0, $this->sender->purgeOrphanDrafts($this->clock->now()->getTimestamp(), $run));
        self::assertSame([1, 0], [$run->unread(), $run->failed()]);
        self::assertSame([], $run->preview());
    }

    public function testAMailboxTheDirectoryCannotAnswerForDoesNotStopTheDraftPurge(): void
    {
        // 2.18.1: the directory throws for one mailbox (settings over the folder limit, a failed read) on every run.
        $this->ports->add(MemoryMailboxPorts::settings('mbx-bad', 'ana@example.com'));
        $this->engine->start(new MailboxId('mbx-bad'));
        foreach ([['mbx-bad', 'LEFT-1'], ['mbx-bad', 'LEFT-2'], ['mbx-ana', 'LEFT-3'], ['mbx-ana', null]] as [$mailbox, $draft]) {
            $this->mailboxConnection->executeStatement('INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 1, 0, 0, 0)', [$mailbox, 'key-' . ($draft ?? 'NONE-1') . '-00001', 'h', 'released', 't', $draft]);
            if ($draft !== null) {
                $this->graph->messages[$draft] = MailboxGraphFake::message($draft, ['isDraft' => true]);
            }
        }
        $this->clock->modify('+8 days');
        $this->log->records         = [];
        $this->ports->beforeMailbox = static fn (MailboxId $id): null => $id->value === 'mbx-bad' ? throw new RuntimeException('ana@example.com') : null;

        $command = new CommandTester(new MailboxPurgeCommand($this->mailboxStore, 'P7D', $this->clock, $this->sender, logger: $this->log));
        self::assertSame(1, $command->execute(['--drafts' => true]));
        self::assertStringContainsString('1 leftover draft(s) deleted.', $command->getDisplay());
        self::assertStringContainsString('2 send row(s) deleted.', $command->getDisplay());
        self::assertStringContainsString('1 mailbox(es) failed; see the log.', $command->getDisplay());
        self::assertSame(['LEFT-3'], $this->graph->deleted);
        self::assertSame(['key-LEFT-1-00001', 'key-LEFT-2-00001'], $this->mailboxConnection->fetchFirstColumn('SELECT idempotency_key FROM mail_kit_mailbox_send ORDER BY idempotency_key'), 'kept for the next run');
        $warnings = array_values(array_filter($this->log->records, static fn (array $record): bool => $record['level'] === 'warning'));
        self::assertSame([[
            'level'   => 'warning',
            'message' => 'Mailbox orphan drafts not deleted: the mailbox could not be read; the next purge retries them.',
            'context' => ['bundle' => 'NowoMailKitBundle', 'mailbox' => 'mbx-bad', 'error' => RuntimeException::class],
        ]], $warnings, 'one line per mailbox');

        $this->ports->beforeMailbox = null;
        self::assertSame(0, $command->execute(['--drafts' => true]));
        self::assertStringContainsString('2 leftover draft(s) deleted.', $command->getDisplay());
    }

    public function testMoreThanABatchOfDraftsOfUnreadableMailboxesDoesNotBlockTheOthers(): void
    {
        // 2.18.1: the oldest rows are read first, 500 per batch; two mailboxes that always fail have 501 each.
        $statement = $this->mailboxConnection->prepare('INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 1, 0, 0, ?)');
        $insert    = static function (string $mailbox, string $id, int $updated) use ($statement): void {
            foreach ([$mailbox, 'key-' . $id . '-00001', 'h', 'released', 't', $id, $updated] as $index => $value) {
                $statement->bindValue($index + 1, $value);
            }
            $statement->executeStatement();
        };
        // The oldest row belongs to a healthy mailbox and fails at Graph: tried once, although later batches read it again.
        $insert('mbx-ana', 'ERR-1', 0);
        foreach (['mbx-bad', 'mbx-worse'] as $age => $mailbox) {
            $this->ports->add(MemoryMailboxPorts::settings($mailbox, 'ana@example.com'));
            $this->engine->start(new MailboxId($mailbox));
            for ($i = 0; $i <= 500; ++$i) {
                $insert($mailbox, $mailbox . '-' . $i, 1 + $age);
            }
        }
        $insert('mbx-ana', 'LEFT-1', 3);
        foreach (['ERR-1', 'LEFT-1'] as $draft) {
            $this->graph->messages[$draft] = MailboxGraphFake::message($draft, ['isDraft' => true]);
        }
        $this->graph->override      = static fn (string $method, string $path): ?MockResponse => $method === 'DELETE' && str_contains($path, 'ERR-1') ? MailboxGraphFake::json([], 500) : null;
        $this->ports->beforeMailbox = static fn (MailboxId $id): null => $id->value !== 'mbx-ana' ? throw new RuntimeException('x') : null;
        $this->clock->modify('+8 days');
        $this->log->records = [];

        $run = new MailboxPurgeRun();
        self::assertSame(1, $this->sender->purgeOrphanDrafts($this->clock->now()->getTimestamp(), $run));
        self::assertSame(2, $run->failed());
        self::assertCount(1, $this->graph->matching('ERR-1', 'DELETE'));
        self::assertCount(2, array_filter($this->log->records, static fn (array $record): bool => str_contains($record['message'], 'Mailbox orphan drafts not deleted')), 'one line per mailbox');
        self::assertSame(1002, (int) $this->mailboxConnection->fetchOne('SELECT COUNT(*) FROM mail_kit_mailbox_send WHERE mailbox_id <> ? AND provider_message_id IS NOT NULL', ['mbx-ana']));
    }

    public function testTheDraftPurgeStopsAfterFiftyBatches(): void
    {
        // 2.18.1: 51 mailboxes that always fail, one per batch of 500 rows, then a healthy one the run does not reach.
        $this->mailboxConnection->executeStatement("INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) WITH RECURSIVE n(i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i < 25499) SELECT 'mbx-bad-' || (i / 500), 'key-many-' || i, 'h', 'released', 't', 'DRAFT-' || i, 1, 0, 0, i / 500 FROM n");
        for ($i = 0; $i <= 50; ++$i) {
            $this->mailboxStore->insertMailbox(new MailboxId('mbx-bad-' . $i), MailboxProvider::Graph);
        }
        $this->mailboxConnection->executeStatement("INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES ('mbx-ana', 'key-left-0000001', 'h', 'released', 't', 'LEFT-1', 1, 0, 0, 51)");
        $this->graph->messages['LEFT-1'] = MailboxGraphFake::message('LEFT-1', ['isDraft' => true]);
        $this->ports->beforeMailbox      = static fn (MailboxId $id): null => $id->value !== 'mbx-ana' ? throw new RuntimeException('x') : null;

        $run = new MailboxPurgeRun();
        self::assertSame(0, $this->sender->purgeOrphanDrafts($this->clock->now()->getTimestamp(), $run));
        self::assertSame(50, $run->failed());
        self::assertSame([], $this->graph->deleted);
    }

    public function testAHeldMailboxKeepsItsLeftoverDraftsAndTheirRows(): void
    {
        // 2.17.0 LH-PURGE-HOOKS: drafts and rows of a held mailbox stay; unheld mailboxes purge as before.
        foreach (['mbx-ana' => 'LEFT-1', 'mbx-ben' => 'LEFT-2'] as $mailbox => $draft) {
            $this->mailboxConnection->executeStatement('INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 1, 0, 0, 0)', [$mailbox, 'key-' . $draft . '-00001', 'h', 'released', 't', $draft]);
            $this->graph->messages[$draft] = MailboxGraphFake::message($draft, ['isDraft' => true]);
        }
        $this->clock->modify('+8 days');
        $hold    = new RecordingPurgeHold(['mbx-ana']);
        $command = new CommandTester(new MailboxPurgeCommand($this->mailboxStore, 'P7D', $this->clock, $this->sender, null, null, false, $hold, $this->log));
        self::assertSame(0, $command->execute(['--drafts' => true]));
        self::assertStringContainsString('0 leftover draft(s) deleted.', $command->getDisplay());
        self::assertStringContainsString('1 row(s) kept.', $command->getDisplay(), 'the draft (its row still names it, so --drafts keeps it anyway)');
        self::assertSame([], $this->graph->deleted, 'mbx-ben is not active here: its draft is not touched either');
        self::assertSame(['key-LEFT-1-00001', 'key-LEFT-2-00001'], $this->mailboxConnection->fetchFirstColumn('SELECT idempotency_key FROM mail_kit_mailbox_send ORDER BY idempotency_key'));
        self::assertSame([['mbx-ana', 'mbx-ben']], array_slice($hold->calls, 0, 1), 'the drafts of the batch: one call');

        $hold->held = [];
        self::assertSame(0, $command->execute(['--drafts' => true]));
        self::assertStringContainsString('1 leftover draft(s) deleted.', $command->getDisplay());
        self::assertSame(['LEFT-1'], $this->graph->deleted);
    }

    public function testAHolderThatLostTheKeyWhileDecidingWritesAndDeletesNothing(): void
    {
        // ZAV-F1: A gets a definite 4xx, then stalls; B takes over and the row ends `sent`. A's stale view (still a draft,
        // or gone) must neither delete the draft nor overwrite the row.
        foreach (['draft' => true, 'gone' => false] as $case => $staleDraft) {
            $key                   = 'lost-key-' . $case . '-0001';
            $connection            = $this->mailboxConnection;
            $this->graph->override = static function (string $method, string $path) use ($connection, $key, $staleDraft): ?MockResponse {
                if ($method === 'POST' && str_ends_with($path, '/send')) {
                    return MailboxGraphFake::json(['error' => ['code' => 'ErrorInvalidRecipients']], 400);
                }
                if ($method === 'GET' && str_contains($path, 'isDraft')) {
                    $connection->executeStatement("UPDATE mail_kit_mailbox_send SET claim_token = 'worker-b', status = 'sent', sent_at = 1 WHERE idempotency_key = ?", [$key]);

                    preg_match('#/me/messages/([^/?]+)#', $path, $m);

                    return $staleDraft ? MailboxGraphFake::json(['id' => $m[1] ?? '', 'isDraft' => true]) : MailboxGraphFake::json(['error' => ['code' => 'ErrorItemNotFound']], 404);
                }

                return null;
            };
            $this->graph->deleted = [];
            $sent                 = $this->sender->send($this->ana, $this->mail(key: $key));
            self::assertTrue($sent->replayed, $case);
            self::assertSame([], $this->graph->deleted, $case);
            self::assertSame('sent', $this->row($key)['status'], $case);
        }

        // The lost outcomes: failed, unknown, still in flight.
        foreach (['failed' => MailboxSendFailed::class, 'unknown' => MailboxSendOutcomeUnknown::class, 'sending' => MailboxSendInProgress::class] as $status => $expected) {
            $key                   = 'lost-key-' . $status . '-01';
            $connection            = $this->mailboxConnection;
            $this->graph->override = static function (string $method, string $path) use ($connection, $key, $status): ?MockResponse {
                if ($method === 'POST' && str_ends_with($path, '/send')) {
                    return MailboxGraphFake::json(['error' => ['code' => 'ErrorInvalidRecipients']], 400);
                }
                if ($method === 'GET' && str_contains($path, 'isDraft')) {
                    $connection->executeStatement("UPDATE mail_kit_mailbox_send SET claim_token = 'worker-b', status = ?, reason = 'refused' WHERE idempotency_key = ?", [$status, $key]);
                }

                return null;
            };

            try {
                $this->sender->send($this->ana, $this->mail(key: $key));
                self::fail($status);
            } catch (Throwable $failure) {
                self::assertInstanceOf($expected, $failure, $status);
            }
        }

        // A previous draft sent by hand while another worker took the key: nothing written, the caller retries.
        $this->graph->override           = null;
        $this->graph->messages['HAND-1'] = MailboxGraphFake::message('HAND-1', ['isDraft' => false]);
        $this->mailboxConnection->executeStatement("INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES ('mbx-ana', 'hand-key-0000001', ?, 'released', 't0', 'HAND-1', 1, 0, 0, 0)", [$this->mail(key: 'hand-key-0000001')->fingerprint()]);
        $this->mailboxConnection->executeStatement("CREATE TRIGGER lose_unknown BEFORE UPDATE ON mail_kit_mailbox_send WHEN NEW.status = 'unknown' BEGIN SELECT RAISE(IGNORE); END");

        try {
            $this->sender->send($this->ana, $this->mail(key: 'hand-key-0000001'));
            self::fail('Lost.');
        } catch (MailboxSendInProgress $busy) {
            self::assertFalse($busy->reconciling);
        }

        // The attempts run out but the key was lost meanwhile.
        $this->mailboxConnection->executeStatement("INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES ('mbx-ana', 'spent-key-000001', ?, 'sending', 't0', 'DRAFT-77', 9, 0, 0, 0)", [$this->mail(key: 'spent-key-000001')->fingerprint()]);

        try {
            $this->sender->send($this->ana, $this->mail(key: 'spent-key-000001'));
            self::fail('Lost.');
        } catch (MailboxSendInProgress $busy) {
            self::assertTrue($busy->reconciling);
        }
        $this->mailboxConnection->executeStatement('DROP TRIGGER lose_unknown');
    }

    public function testAHolderThatLostTheKeyWhileDraftingAnswersTheRowsOutcome(): void
    {
        // ZAV-F2: a failure before the submit while another worker took the key over and sent the message.
        $connection            = $this->mailboxConnection;
        $this->graph->override = static function (string $method, string $path) use ($connection): ?MockResponse {
            if ($method === 'POST' && str_contains($path, '/attachments')) {
                $connection->executeStatement("UPDATE mail_kit_mailbox_send SET claim_token = 'worker-b', status = 'sent', provider_message_id = 'DRAFT-9', sent_at = 1");

                return MailboxGraphFake::json([], 503);
            }

            return null;
        };
        $sent = $this->sender->send($this->ana, $this->mail(attachments: [OutgoingAttachment::fromString('a', 'a.txt')]));
        self::assertTrue($sent->replayed);
        self::assertSame('DRAFT-9', $sent->id->value);
        self::assertSame([], $this->graph->delivered);
    }

    public function testAnInvalidArgumentInTheBackgroundReconcileIsNotMistakenForATransaction(): void
    {
        $this->mailboxConnection->executeStatement("INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES ('mbx-ana', 'bad-draft-key-01', 'h', 'sending', 't0', 'bad id', 1, 0, 0, 0)");
        $this->expectException(InvalidArgumentException::class);
        $this->handler->reconcile(new ReconcileMailboxSend('mbx-ana', 'bad-draft-key-01'));
    }

    private function submits(): int
    {
        return count(array_filter($this->graph->requests, static fn (array $r): bool => $r['method'] === 'POST' && str_ends_with($r['path'], '/send')));
    }

    /**
     * @return array{status: string, provider_message_id: string|null, attempts: int}
     */
    private function row(string $key = self::KEY): array
    {
        $row = $this->mailboxConnection->fetchAssociative('SELECT status, provider_message_id, attempts FROM mail_kit_mailbox_send WHERE idempotency_key = ?', [$key]);
        self::assertIsArray($row);

        return ['status' => (string) $row['status'], 'provider_message_id' => $row['provider_message_id'] !== null ? (string) $row['provider_message_id'] : null, 'attempts' => (int) $row['attempts']];
    }

    /**
     * @param list<OutgoingAttachment> $attachments
     * @param list<MailAddress> $cc
     * @param list<MailAddress> $bcc
     */
    private function mail(OutgoingKind $kind = OutgoingKind::New, string $key = self::KEY, ?string $subject = 'Plan', array $attachments = [], array $cc = [], array $bcc = [], ?string $html = null, string $text = 'Hello', string $inResponseTo = 'orig-1'): OutgoingMailboxMail
    {
        return new OutgoingMailboxMail(
            $kind,
            $kind === OutgoingKind::New ? null : new ProviderMessageId($inResponseTo),
            [new MailAddress('pedro@example.org', 'Pedro')],
            $cc,
            $bcc,
            $subject,
            $text,
            $html,
            $attachments,
            $key,
        );
    }
}
