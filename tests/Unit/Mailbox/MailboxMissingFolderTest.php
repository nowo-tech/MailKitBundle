<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox;

use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncOptions;
use Nowo\MailKitBundle\Mailbox\Event\MailboxFolderSyncFailedEvent;
use Nowo\MailKitBundle\Mailbox\Event\MailboxGrantFailedEvent;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\SyncMailboxFolder;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\FolderSyncState;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxStatus;
use Nowo\MailKitBundle\Tests\Support\MailboxFolderFake;
use Nowo\MailKitBundle\Tests\Support\MailboxGraphFake;
use Nowo\MailKitBundle\Tests\Support\MailboxHarness;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

use function array_filter;
use function array_map;
use function array_values;
use function rawurldecode;
use function str_contains;

/**
 * 2.13.0 (spec 008): a followed folder deleted from the mailbox is `folder_missing` with one event, told apart from a
 * missing mailbox, a lost grant and a temporary failure; no more provider calls for it, the other folders go on, its
 * messages are not reported as removed, and it recovers when the host acts.
 */
final class MailboxMissingFolderTest extends TestCase
{
    use MailboxHarness;

    private MailboxId $ana;

    private MailboxFolderFake $folders;

    protected function setUp(): void
    {
        $this->build();
        $this->graph->delta['clients'] = [[['id' => 'm1']]];
        $this->graph->messages['m1']   = MailboxGraphFake::message('m1');
        $this->engine->start($this->ana);
        self::assertSame([], $this->drain());
        self::assertCount(1, $this->ports->stored);
        $this->graph->requests = [];
    }

    public function testADeletedFolderIsReportedOnceAndLeftAlone(): void
    {
        $this->folders->gone = ['clients' => true];
        $this->engine->sweepAll();
        self::assertSame([], $this->drain(), 'not a failed message');

        $events = $this->events->of(MailboxFolderSyncFailedEvent::class);
        self::assertCount(1, $events);
        self::assertSame(['mbx-ana', 'clients', 'folder_missing', 'ErrorItemNotFound'], [$events[0]->mailbox->value, $events[0]->folder->key, $events[0]->reason, $events[0]->providerCode]);
        $state = $this->state('clients');
        self::assertSame('folder_missing:ErrorItemNotFound', $state->syncError);
        self::assertTrue($state->isMissing());
        self::assertFalse($this->state('inbox')->isMissing());
        self::assertSame(MailboxStatus::Active, $this->engine->status($this->ana)->status);
        self::assertSame([], $this->ports->removedMessages, 'the messages already delivered are not reported as removed');
        self::assertTrue($this->log->has('no longer exists'));

        // Later sweeps, late notifications and renewals ask nothing about it; the inbox goes on.
        $this->graph->requests       = [];
        $this->graph->after['inbox'] = [['id' => 'm2']];
        $this->graph->messages['m2'] = MailboxGraphFake::message('m2');
        $tokens                      = $this->ports->issued['mbx-ana'];
        $this->bus->dispatch(new SyncMailboxFolder('mbx-ana', 'clients'));
        self::assertSame([], $this->drain());
        self::assertSame($tokens, $this->ports->issued['mbx-ana'], 'not even a token');
        $this->engine->sweepAll();
        $this->engine->sweep($this->ana);
        $this->clock->sleep(6 * 86_400);
        $this->engine->renew($this->ana);
        self::assertSame([], $this->drain());
        self::assertSame([], $this->graph->matching('clients'));
        self::assertArrayHasKey('mbx-ana' . "\n" . 'm2', $this->ports->stored);
        self::assertCount(1, $this->events->of(MailboxFolderSyncFailedEvent::class));
        self::assertNull($this->state('clients')->subscriptionExpiresAt);
        self::assertCount(2, $this->graph->subscribed, 'no new subscription');
        self::assertCount(1, $this->mailboxStore->subscriptions($this->ana), 'the row of the missing folder is dropped');
        self::assertSame([], $this->graph->unsubscribed, 'without a call: the folder is gone');
    }

    public function testAHostActionChecksOnceMoreAndAFolderThatIsBackGoesOn(): void
    {
        $this->miss();

        // Still missing: one check per action, no second event.
        foreach (['start', 'resume', 'sweep'] as $action) {
            $this->graph->requests = [];
            match ($action) {
                'start'  => $this->engine->start($this->ana),
                'resume' => $this->engine->resume($this->ana),
                'sweep'  => $this->engine->sweep($this->ana, new FolderRef('clients')),
            };
            self::assertSame([], $this->drain());
            self::assertCount(1, $this->deltas());
            $this->engine->sweepAll();
            self::assertSame([], $this->drain());
            self::assertCount(1, $this->deltas());
        }
        self::assertCount(1, $this->events->of(MailboxFolderSyncFailedEvent::class));

        // Back: it goes on from the stored cursor and gets its subscription again.
        $this->folders->gone           = [];
        $this->graph->after['clients'] = [['id' => 'm3']];
        $this->graph->messages['m3']   = MailboxGraphFake::message('m3');
        $this->graph->requests         = [];
        $this->engine->sweep($this->ana, new FolderRef('clients'));
        self::assertSame([], $this->drain());
        self::assertStringContainsString('deltatoken', rawurldecode($this->deltas()[0]));
        self::assertArrayHasKey('mbx-ana' . "\n" . 'm3', $this->ports->stored);
        self::assertNull($this->state('clients')->syncError);
        self::assertNotNull($this->state('clients')->subscriptionExpiresAt);
        self::assertCount(3, $this->graph->subscribed);

        // Deleted again: a new transition, a new event.
        $this->miss();
        self::assertCount(2, $this->events->of(MailboxFolderSyncFailedEvent::class));
    }

    public function testTheHostStopsFollowingIt(): void
    {
        $this->miss();
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox']));
        $this->engine->start($this->ana);
        self::assertSame([], $this->drain());
        self::assertSame(['inbox'], array_map(static fn (FolderSyncState $f): string => $f->folder->key, $this->engine->status($this->ana)->folders));
        self::assertCount(1, $this->mailboxStore->cursors($this->ana));
        self::assertSame([], $this->ports->removedMessages);
    }

    public function testACheckWithoutAnAnswerIsDoneByTheNextScheduledSweep(): void
    {
        $this->miss();
        $this->folders->gone   = [];
        $this->folders->first  = static fn (string $method, string $path): ?MockResponse => str_contains($path, 'clients') ? MailboxGraphFake::json(['error' => ['code' => 'x']], 503) : null;
        $this->graph->requests = [];
        $this->engine->sweep($this->ana, new FolderRef('clients'));
        self::assertSame([], $this->drain(), 'acknowledged as before: no message is sent in a loop');
        self::assertCount(1, $this->deltas());
        self::assertTrue($this->state('clients')->isMissing(), 'a temporary failure decides nothing');

        $this->folders->first = null;
        $this->engine->sweepAll();
        self::assertSame([], $this->drain());
        self::assertNull($this->state('clients')->syncError);
    }

    public function testACursorLostWhileMissingKeepsTheReason(): void
    {
        $this->miss();
        $this->folders->first = static fn (string $method, string $path): ?MockResponse => str_contains($path, 'deltatoken') ? MailboxGraphFake::json(['error' => ['code' => 'syncStateNotFound']], 410) : null;
        $this->engine->sweep($this->ana, new FolderRef('clients'));
        self::assertSame([], $this->drain());
        self::assertTrue($this->state('clients')->isMissing());
        self::assertCount(1, $this->events->of(MailboxFolderSyncFailedEvent::class));
    }

    public function testOnlyAProvenAbsenceIsAMissingFolder(): void
    {
        $delta = self::isDelta(...);
        $error = static fn (int $status, string $code): MockResponse => MailboxGraphFake::json(['error' => ['code' => $code]], $status);
        $cases = [
            'the folder answers'      => [static fn (string $m, string $p): ?MockResponse => $delta($p) ? $error(404, 'ErrorItemNotFound') : null, 'not_found:ErrorItemNotFound'],
            'the root is gone too'    => [static fn (string $m, string $p): ?MockResponse => $delta($p) || str_contains($p, 'clients') || str_contains($p, 'msgfolderroot') ? $error(404, 'ErrorItemNotFound') : null, 'not_found:ErrorItemNotFound'],
            'the probe is refused'    => [static fn (string $m, string $p): ?MockResponse => $delta($p) ? $error(404, 'ErrorItemNotFound') : (str_contains($p, 'clients') ? $error(400, 'x') : null), 'not_found:ErrorItemNotFound'],
            'the probe is throttled'  => [static fn (string $m, string $p): ?MockResponse => $delta($p) ? $error(404, 'ErrorItemNotFound') : (str_contains($p, 'clients') ? $error(429, 'x') : null), null],
            'the root is unreachable' => [static fn (string $m, string $p): ?MockResponse => str_contains($p, 'msgfolderroot') ? $error(503, 'x') : (str_contains($p, 'clients') ? $error(404, 'ErrorItemNotFound') : null), null],
        ];
        foreach ($cases as $case => [$answer, $expected]) {
            $this->setUpCase();
            $this->folders->first = $answer;
            $this->engine->sweepAll();
            self::assertSame([], $this->drain(), $case);
            self::assertSame($expected, $this->state('clients')->syncError, $case);
            self::assertFalse($this->state('clients')->isMissing(), $case);
            self::assertSame(MailboxStatus::Active, $this->engine->status($this->ana)->status, $case);
        }

        // The mailbox itself is gone: the existing grant failure, not a folder reason.
        $this->setUpCase();
        $this->folders->first = static fn (string $m, string $p): ?MockResponse => $delta($p) ? $error(404, 'ErrorItemNotFound') : (str_contains($p, 'clients') ? $error(404, 'MailboxNotEnabledForRESTAPI') : null);
        $this->engine->sweepAll();
        $this->drain();
        self::assertSame(MailboxStatus::PausedGrant, $this->engine->status($this->ana)->status);
        self::assertCount(1, $this->events->of(MailboxGrantFailedEvent::class));
        self::assertCount(0, $this->events->of(MailboxFolderSyncFailedEvent::class));
    }

    public function testAFolderAlreadyNotFoundBeforeTheUpgradeGetsTheNewReasonOnce(): void
    {
        self::assertTrue($this->mailboxStore->markFolderError($this->ana, 'clients', 'not_found:ErrorItemNotFound'));
        $this->miss();
        self::assertTrue($this->state('clients')->isMissing());
        self::assertCount(1, $this->events->of(MailboxFolderSyncFailedEvent::class));

        // Known to the provider again but refused: that is news too.
        $this->folders->gone  = [];
        $this->folders->first = static fn (string $m, string $p): ?MockResponse => self::isDelta($p) ? MailboxGraphFake::json(['error' => ['code' => 'ErrorInvalidUrlQueryFilter']], 400) : null;
        $this->engine->sweep($this->ana, new FolderRef('clients'));
        self::assertSame([], $this->drain());
        self::assertSame('refused:ErrorInvalidUrlQueryFilter', $this->state('clients')->syncError);
        self::assertCount(2, $this->events->of(MailboxFolderSyncFailedEvent::class));
    }

    public function testAStalledRunNeverStopsAFolderAnotherWorkerSynced(): void
    {
        // While this run waits for the provider its lease ends and another worker takes the folder.
        $this->folders->first = function (string $method, string $path): ?MockResponse {
            if (str_contains($path, 'msgfolderroot')) {
                $this->clock->sleep(10_000);
                self::assertTrue($this->mailboxStore->acquireLease($this->ana, 'clients', 'other-worker', 120));
            }

            return null;
        };
        $this->folders->gone = ['clients' => true];
        $this->engine->sweepAll();
        self::assertSame([], $this->drain());
        self::assertNull($this->state('clients')->syncError);
        self::assertSame([], $this->events->of(MailboxFolderSyncFailedEvent::class));
    }

    public function testAStalledRunNeverReplacesTheMissingState(): void
    {
        // Audit ZOE-L3: this run outlives its lease, another worker records the missing folder, then this run is refused.
        $this->folders->first = function (string $method, string $path): ?MockResponse {
            if (!self::isDelta($path)) {
                return null;
            }
            $this->clock->sleep(10_000);
            self::assertTrue($this->mailboxStore->acquireLease($this->ana, 'clients', 'other-worker', 120));
            self::assertTrue($this->mailboxStore->markFolderError($this->ana, 'clients', 'folder_missing:x', 'other-worker'));
            self::assertFalse($this->mailboxStore->releaseLease($this->ana, 'clients', 'other-worker'));

            return MailboxGraphFake::json(['error' => ['code' => 'ErrorInvalidRequest']], 400);
        };
        $this->engine->sweepAll();
        self::assertSame([], $this->drain());
        self::assertSame('folder_missing:x', $this->state('clients')->syncError);
        self::assertSame([], $this->events->of(MailboxFolderSyncFailedEvent::class));
    }

    public function testACheckAskedForWhileAnotherRunsIsNotLost(): void
    {
        // Audit ZOE-L1: the running check already has its answer when the folder is restored and the host asks again;
        // both for a folder known to be missing and for the run that is finding it out.
        foreach ([true, false] as $known) {
            $this->setUpCase();
            if ($known) {
                $this->miss();
            }
            $this->folders->gone  = ['clients' => true];
            $this->folders->first = function (string $method, string $path): ?MockResponse {
                if (str_contains($path, 'msgfolderroot')) {
                    $this->folders->gone  = [];
                    $this->folders->first = null;
                    $this->engine->sweep($this->ana, new FolderRef('clients'));
                }

                return null;
            };
            $this->engine->sweep($this->ana, new FolderRef('clients'));
            self::assertSame([], $this->drain());
            self::assertNull($this->state('clients')->syncError);
            self::assertCount(1, $this->events->of(MailboxFolderSyncFailedEvent::class));
        }
    }

    public function testACheckOfAKilledWorkerIsDoneByALaterSweep(): void
    {
        $this->miss();
        $this->folders->gone = [];
        // Audit ZOE-L1: a worker took the request with the lease and died before the provider answered.
        $this->mailboxStore->requestMissingFolderCheck($this->ana, 'clients');
        self::assertTrue($this->mailboxStore->acquireLease($this->ana, 'clients', 'killed-worker', 120));
        $this->engine->sweepFolder($this->ana, 'clients');
        self::assertTrue($this->state('clients')->isMissing(), 'the lease is still held');

        $this->clock->sleep(121);
        $this->engine->sweepAll();
        self::assertSame([], $this->drain());
        self::assertNull($this->state('clients')->syncError);
    }

    public function testACheckEndedByTwoLostCursorsStaysAskedFor(): void
    {
        $this->miss();
        $this->folders->gone  = [];
        $this->folders->first = static fn (string $method, string $path): ?MockResponse => self::isDelta($path) ? MailboxGraphFake::json(['error' => ['code' => 'syncStateNotFound']], 410) : null;
        $this->engine->sweep($this->ana, new FolderRef('clients'));
        self::assertSame([], $this->drain());
        self::assertTrue($this->state('clients')->isMissing(), 'no answer about the folder');

        $this->folders->first = null;
        $this->engine->sweepAll();
        self::assertSame([], $this->drain());
        self::assertNull($this->state('clients')->syncError);
    }

    public function testAWellKnownFolderThatDoesNotExistYetRecoversByItself(): void
    {
        // Audit ZOE-M1: as in 2.12.0, no host action is needed.
        $this->build(['inbox', 'archive']);
        $this->folders->gone = ['archive' => true];
        $this->engine->start($this->ana);
        self::assertSame([], $this->drain());
        self::assertSame('not_found:ErrorItemNotFound', $this->state('archive')->syncError);
        self::assertFalse($this->state('archive')->isMissing());
        self::assertNotNull($this->state('inbox')->lastCompleteSweep);
        self::assertSame([], $this->graph->matching('msgfolderroot'), 'nothing to prove');
        $this->engine->sweepAll();
        self::assertSame([], $this->drain());
        self::assertCount(1, $this->events->of(MailboxFolderSyncFailedEvent::class));

        $this->folders->gone = [];
        $this->engine->sweepAll();
        self::assertSame([], $this->drain());
        self::assertNull($this->state('archive')->syncError);
        self::assertNotNull($this->state('archive')->lastCompleteSweep);
    }

    public function testAFolderThatIsBackAsksForNoSubscriptionWithoutANotificationUrl(): void
    {
        $this->build(options: new MailboxSyncOptions());
        $this->engine->start($this->ana);
        $this->miss();
        $this->folders->gone = [];
        $this->mailboxStore->requestMissingFolderCheck($this->ana, 'clients');
        $this->engine->sweepFolder($this->ana, 'clients');
        self::assertNull($this->state('clients')->syncError);
        self::assertSame([], $this->bus->messages);
    }

    public function testTheReasonsAreNotRetried(): void
    {
        self::assertFalse((new MailboxProviderFailure('x', MailboxProviderFailure::FOLDER_MISSING, 404))->isRetryable());
        self::assertFalse((new MailboxProviderFailure('x', MailboxProviderFailure::NOT_SUPPORTED))->isRetryable());
    }

    /**
     * @param list<string> $followed
     */
    private function build(array $followed = ['inbox', 'clients'], ?MailboxSyncOptions $options = null): void
    {
        $this->harness($options);
        $this->ana     = new MailboxId('mbx-ana');
        $this->folders = new MailboxFolderFake();
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', $followed));
        $this->graph->override = fn (string $method, string $path, array $body): ?MockResponse => $this->folders->answer($method, $path, $body);
    }

    private function setUpCase(): void
    {
        $this->build();
        $this->engine->start($this->ana);
        self::assertSame([], $this->drain());
    }

    /**
     * The followed folder is deleted and one scheduled sweep finds out.
     */
    private function miss(): void
    {
        $this->folders->gone = ['clients' => true];
        $this->engine->sweepAll();
        self::assertSame([], $this->drain());
        self::assertTrue($this->state('clients')->isMissing());
    }

    /**
     * A delta call of the folder, by its first URL or by the link form Graph answers.
     */
    private static function isDelta(string $path): bool
    {
        return str_contains($path, 'clients') && str_contains($path, 'messages/delta');
    }

    /**
     * @return list<string> URLs of the delta calls of the folder
     */
    private function deltas(): array
    {
        return array_values(array_filter(array_map(static fn (array $request): string => $request['url'], $this->graph->requests), self::isDelta(...)));
    }

    private function state(string $folder): FolderSyncState
    {
        foreach ($this->engine->status($this->ana)->folders as $state) {
            if ($state->folder->key === $folder) {
                return $state;
            }
        }
        self::fail('No state of the folder.');
    }
}
