<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox;

use Closure;
use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Mailbox\Engine\FolderTreeLimits;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxFolderReader;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxGatewayInterface;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSession;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncEngine;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncOptions;
use Nowo\MailKitBundle\Mailbox\Event\MailboxGrantFailedEvent;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxNotActive;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Graph\GraphMailboxGateway;
use Nowo\MailKitBundle\Mailbox\Html\MailHtmlSanitizer;
use Nowo\MailKitBundle\Mailbox\Html\RemoteImages;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxFolder;
use Nowo\MailKitBundle\Mailbox\Value\MailboxFolderTree;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxSettings;
use Nowo\MailKitBundle\Mailbox\Value\MailboxStatus;
use Nowo\MailKitBundle\Mailbox\Value\ProviderCall;
use Nowo\MailKitBundle\Tests\Support\MailboxFolderFake;
use Nowo\MailKitBundle\Tests\Support\MailboxGraphFake;
use Nowo\MailKitBundle\Tests\Support\MailboxHarness;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Throwable;

use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function hrtime;
use function json_encode;
use function mb_strlen;
use function str_contains;
use function str_repeat;

/**
 * 2.13.0 folder tree of a delegated mailbox (spec 008): paging, nesting, well-known names, limits, loops, hostile names
 * and links, provider failures, providers without folder listing, and nothing personal in logs, exceptions or the
 * profiler of the HTTP client.
 */
final class MailboxFolderReaderTest extends TestCase
{
    use MailboxHarness;

    private MailboxId $ana;

    private MailboxFolderFake $folders;

    protected function setUp(): void
    {
        $this->harness();
        $this->ana     = new MailboxId('mbx-ana');
        $this->folders = new MailboxFolderFake();
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox']));
        $this->engine->start($this->ana);
        $this->graph->requests = [];
        $this->graph->override = fn (string $method, string $path, array $body): ?MockResponse => $this->folders->answer($method, $path, $body);
    }

    public function testATreeWithPagesNestingAndWellKnownNames(): void
    {
        $this->folders->pageSize = 2;
        $this->folders->add('AQ-inbox=')->add('AQ-sent=')->add('AQ-clients=')->add('AQ-old=')->add('AQ-empty=')
            ->add('AQ-c1=', 'AQ-clients=', ['unreadItemCount' => 7, 'totalItemCount' => 9])->add('AQ-c2=', 'AQ-clients=')->add('AQ-c3=', 'AQ-clients=')
            ->add('AQ-c1a=', 'AQ-c1=')
            ->add('123456', 'AQ-c1a=');
        $this->folders->wellKnown = ['inbox' => 'AQ-inbox=', 'sentitems' => 'AQ-sent=', 'archive' => '123456'];

        $tree = $this->tree();

        self::assertSame('mbx-ana', $tree->mailbox->value);
        self::assertFalse($tree->truncated);
        self::assertTrue($tree->wellKnownNamesRead);
        self::assertSame([
            ['AQ-inbox=', null, 'inbox'], ['AQ-sent=', null, 'sentitems'], ['AQ-clients=', null, null], ['AQ-old=', null, null], ['AQ-empty=', null, null],
            ['AQ-c1=', 'AQ-clients=', null], ['AQ-c2=', 'AQ-clients=', null], ['AQ-c3=', 'AQ-clients=', null],
            ['AQ-c1a=', 'AQ-c1=', null],
            // An id of digits only stays a string.
            ['123456', 'AQ-c1a=', 'archive'],
        ], array_map(static fn (MailboxFolder $f): array => [$f->folder->key, $f->parent?->key, $f->wellKnownName], $tree->folders));
        self::assertSame(['Name of AQ-c1=', 7, 9], [$tree->folders[5]->displayName, $tree->folders[5]->unreadCount, $tree->folders[5]->totalCount]);

        // One batch, three pages of the top level, two of one folder, one of two more; nothing for a folder without children.
        self::assertCount(1, $this->graph->matching('$batch', 'POST'));
        self::assertCount(7, $this->graph->matching('/me/mailFolders', 'GET'));
        self::assertSame(['Bearer fake-mbx-ana-2'], [$this->graph->requests[1]['authorization']]);
        self::assertCount(count(FolderRef::WELL_KNOWN), $this->graph->requests[1]['body']['requests']);
        self::assertStringContainsString('$select=id,displayName,childFolderCount,unreadItemCount,totalItemCount,isHidden&$top=100', $this->graph->matching('/me/mailFolders', 'GET')[0]['url']);
        // Every write-free call is metered with an existing label.
        self::assertSame(['list'], array_values(array_unique(array_map(static fn (ProviderCall $call): string => $call->operation, array_slice($this->ports->calls, -8)))));
    }

    public function testAListedIdIsFollowedAsItIs(): void
    {
        $this->folders->add('AAMk_x-Y9=');
        $folder = $this->tree()->folders[0]->folder;
        $this->ports->add(new MailboxSettings($this->ana, MailboxProvider::Graph, 'ana@example.com', [$folder]));
        $this->engine->start($this->ana);
        self::assertSame([], $this->drain());

        self::assertSame("me/mailFolders('AAMk_x-Y9=')/messages", $this->graph->subscribed[1]['resource']);
        self::assertCount(1, $this->graph->matching('/me/mailFolders/AAMk_x-Y9%3D/messages/delta'));
        self::assertNotNull($this->engine->status($this->ana)->folders[0]->lastCompleteSweep);
    }

    public function testHostileNamesAndEntries(): void
    {
        $this->folders->add('f1', '', ['displayName' => '../../etc\\passwd/<script>alert(1)</script>']);
        $this->folders->add('f2', '', ['displayName' => "\u{202E}gpj\u{2066}\r\nSet-Cookie:\0 x\u{2028}y\u{200F}"]);
        $this->folders->add('f3', '', ['displayName' => str_repeat("\u{1F600}", 5000)]);
        $this->folders->add('f4', '', ['displayName' => ['a'], 'unreadItemCount' => -4, 'totalItemCount' => '9']);
        $this->folders->add('hidden', '', ['isHidden' => true]);
        $this->folders->add('search', '', ['@odata.type' => '#microsoft.graph.mailSearchFolder']);
        $tree = $this->tree();
        self::assertFalse($tree->truncated, 'hidden and search folders are left out on purpose');
        self::assertSame(['f1', 'f2', 'f3', 'f4'], $this->keys($tree));
        self::assertSame('../../etc\\passwd/<script>alert(1)</script>', $tree->folders[0]->displayName, 'text, not a path: the host escapes it');
        self::assertSame('gpj Set-Cookie:  x y', $tree->folders[1]->displayName);
        self::assertSame(MailboxFolder::MAX_NAME, mb_strlen($tree->folders[2]->displayName));
        self::assertSame(['', 0, 0], [$tree->folders[3]->displayName, $tree->folders[3]->unreadCount, $tree->folders[3]->totalCount]);

        // Audit ZOE-I3: a child count that is no number may hide children: the list is not whole.
        foreach (['3', true, null] as $count) {
            $this->folders->children = ['' => [['id' => 'odd', 'childFolderCount' => $count]]];
            $tree                    = $this->tree();
            self::assertSame([['odd'], true], [$this->keys($tree), $tree->truncated]);
        }

        // An entry that could not be followed is left out and said.
        foreach (['../x', 'a b', '', str_repeat('a', 256), 7, null] as $id) {
            $this->folders->children = ['' => [['id' => $id, 'displayName' => 'x'], ['id' => 'ok']]];
            $tree                    = $this->tree();
            self::assertSame([['ok'], true], [$this->keys($tree), $tree->truncated]);
        }
        $this->folders->children = ['' => ['text', ['id' => 'ok']]];
        self::assertTrue($this->tree()->truncated);
    }

    public function testLoopsInTheParentChainEnd(): void
    {
        // a > b > a, a folder that is its own child, and the same page for ever.
        $this->folders->children = [
            ''  => [['id' => 'a', 'childFolderCount' => 1], ['id' => 'self', 'childFolderCount' => 1, 'parentFolderId' => 'self'], ['id' => 'a', 'childFolderCount' => 1]],
            'a' => [['id' => 'b', 'childFolderCount' => 1]], 'b' => [['id' => 'a', 'childFolderCount' => 1]], 'self' => [['id' => 'self', 'childFolderCount' => 1]],
        ];
        $tree = $this->tree();
        self::assertSame(['a', 'self', 'b'], $this->keys($tree));
        self::assertFalse($tree->truncated);

        $this->folders->first = static fn (string $method, string $path): ?MockResponse => $method === 'GET' && str_contains($path, '/me/mailFolders?')
            ? MailboxGraphFake::json(['value' => [['id' => 'a']], '@odata.nextLink' => MailboxGraphFake::BASE . '/me/mailFolders?$skip=1']) : null;
        $this->graph->requests = [];
        $tree                  = $this->tree(new FolderTreeLimits(maxCalls: 6));
        self::assertSame([['a'], true], [$this->keys($tree), $tree->truncated]);
        self::assertCount(5, $this->graph->matching('/me/mailFolders', 'GET'), 'six calls with the batch, then it stops');
    }

    public function testLimitsCutTheListAndSaySo(): void
    {
        $this->folders->add('a')->add('b')->add('c')->add('a1', 'a')->add('a2', 'a1')->add('b1', 'b');

        $tree = $this->tree(new FolderTreeLimits(maxFolders: 2));
        self::assertSame([['a', 'b'], true], [$this->keys($tree), $tree->truncated]);
        $tree = $this->tree(new FolderTreeLimits(maxFolders: 6));
        self::assertSame([6, false], [count($tree->folders), $tree->truncated], 'exactly the limit is not cut');

        $tree = $this->tree(new FolderTreeLimits(maxDepth: 1));
        self::assertSame([['a', 'b', 'c'], true], [$this->keys($tree), $tree->truncated]);
        $tree = $this->tree(new FolderTreeLimits(maxDepth: 2));
        self::assertSame([['a', 'b', 'c', 'a1', 'b1'], true], [$this->keys($tree), $tree->truncated]);
        self::assertFalse($this->tree(new FolderTreeLimits(maxDepth: 3))->truncated);

        $tree = $this->tree(new FolderTreeLimits(maxCalls: 3));
        self::assertSame([['a', 'b', 'c', 'a1'], true], [$this->keys($tree), $tree->truncated]);
        self::assertFalse($this->tree(new FolderTreeLimits(maxCalls: 5))->truncated);
    }

    public function testTheTimeLimitEndsTheListing(): void
    {
        $this->folders->add('a')->add('b')->add('a1', 'a')->add('b1', 'b');
        $durations            = [];
        $this->folders->first = function (string $method, string $path): ?MockResponse {
            $this->clock->sleep(4);

            return null;
        };
        $client = $this->graph->client();
        $reader = $this->clockedReader(new MockHttpClient(static function (string $method, string $url, array $options) use ($client, &$durations): MockResponse {
            $durations[] = [$options['max_duration'], $options['extra']['trace_content'] ?? null];
            $client->request($method, $url, ['headers' => $options['headers'], 'body' => $options['body'] ?? '']);

            return new MockResponse($client->request($method, $url, ['headers' => $options['headers'], 'body' => $options['body'] ?? ''])->getContent(false));
        }));
        // The fake is asked twice per call here, so each call takes eight seconds: batch, top level, one child page.
        $tree = $reader->tree($this->ana);
        self::assertSame([['a', 'b', 'a1'], true], [$this->keys($tree), $tree->truncated]);
        // The names call gets half of the time.
        self::assertEqualsWithDelta([10.0, 12.0, 4.0], [$durations[1][0], $durations[2][0], $durations[3][0]], 0.001);
        self::assertCount(4, $durations);
        self::assertSame([null, false, false, false], [$durations[0][1], $durations[1][1], $durations[2][1], $durations[3][1]]);
    }

    public function testTheRetryAfterA401StaysWithinTheTimeLimit(): void
    {
        // Audit ZOE-I1: the second attempt of a call only gets what the first one left.
        $this->folders->add('a');
        $durations = [];
        $client    = $this->graph->client();
        $reader    = $this->clockedReader(new MockHttpClient(static function (string $method, string $url, array $options) use ($client, &$durations): MockResponse {
            if (str_contains($url, 'mailFolders?')) {
                $durations[] = $options['max_duration'];
                if (count($durations) === 1) {
                    // The first attempt takes 40 ms.
                    $started = hrtime(true);
                    do {
                        $elapsed = hrtime(true) - $started;
                    } while ($elapsed < 40_000_000);

                    return MailboxGraphFake::json(['error' => ['code' => 'InvalidAuthenticationToken']], 401);
                }
            }

            return new MockResponse($client->request($method, $url, ['headers' => $options['headers'], 'body' => $options['body'] ?? ''])->getContent(false));
        }));
        self::assertSame(['a'], $this->keys($reader->tree($this->ana)));
        self::assertCount(2, $durations);
        self::assertSame(20.0, $durations[0]);
        self::assertLessThan(19.98, $durations[1]);
    }

    public function testACallCutByTheTimeLimitKeepsWhatWasRead(): void
    {
        $this->folders->add('a')->add('a1', 'a');
        $slow = function (string $fragment): Closure {
            return function (string $method, string $path) use ($fragment): ?MockResponse {
                if (!str_contains($path, $fragment)) {
                    return null;
                }
                $this->clock->sleep(30);

                return new MockResponse('', ['error' => 'Max duration was reached']);
            };
        };
        $this->folders->first = $slow('childFolders');
        $tree                 = $this->clockedReader($this->graph->client())->tree($this->ana);
        self::assertSame([['a'], true], [$this->keys($tree), $tree->truncated]);

        // Audit ZOE-L4: the names call used all the time, so no folder was asked for: a failure, not an empty mailbox.
        $this->folders->first  = $slow('$batch');
        $this->graph->requests = [];
        $this->expectFailure(MailboxProviderFailure::TRANSIENT, fn (): MailboxFolderTree => $this->clockedReader($this->graph->client())->tree($this->ana));
        self::assertSame([], $this->graph->matching('mailFolders?'));

        // Nothing read yet: there is no list to answer.
        $this->folders->first = $slow('mailFolders?');
        $this->expectFailure(MailboxProviderFailure::TRANSIENT, fn (): MailboxFolderTree => $this->clockedReader($this->graph->client())->tree($this->ana));
    }

    /**
     * @return iterable<string, array{0: int, 1: string, 2: non-empty-string}>
     */
    public static function failures(): iterable
    {
        yield '401' => [401, 'InvalidAuthenticationToken', 'grant:revoked'];
        yield '403 scope' => [403, 'ErrorAccessDenied', 'grant:'];
        yield '429' => [429, 'ApplicationThrottled', MailboxProviderFailure::TRANSIENT];
        yield '500' => [500, 'ErrorInternalServerError', MailboxProviderFailure::TRANSIENT];
        yield '503' => [503, 'ErrorServerBusy', MailboxProviderFailure::TRANSIENT];
        yield '400' => [400, 'ErrorInvalidRequest', MailboxProviderFailure::REFUSED];
    }

    /**
     * @param non-empty-string $expected
     */
    #[DataProvider('failures')]
    public function testProviderFailuresUseTheExistingReasons(int $status, string $code, string $expected): void
    {
        $this->folders->add('a')->add('a1', 'a');
        foreach (['/me/mailFolders?', '/childFolders?'] as $fragment) {
            $this->engine->resume($this->ana);
            $this->events->events = [];
            $this->folders->first = static fn (string $method, string $path): ?MockResponse => str_contains($path, $fragment) ? MailboxGraphFake::json(['error' => ['code' => $code]], $status) : null;

            try {
                $this->tree();
                self::fail('A failure was expected.');
            } catch (MailboxGrantFailure $failure) {
                self::assertStringStartsWith($expected, 'grant:' . $failure->reason->value);
                self::assertCount(1, $this->events->of(MailboxGrantFailedEvent::class));
                self::assertNotSame(MailboxStatus::Active, $this->engine->status($this->ana)->status);
            } catch (MailboxProviderFailure $failure) {
                self::assertSame($expected, $failure->reason);
                self::assertSame(MailboxStatus::Active, $this->engine->status($this->ana)->status);
            }
        }
    }

    public function testNotFoundIsTheMailboxAtTheTopAndAVanishedFolderBelow(): void
    {
        $this->folders->add('a')->add('b')->add('a1', 'a')->add('b1', 'b');
        $this->folders->gone = ['a' => true];
        $tree                = $this->tree();
        self::assertSame([['a', 'b', 'b1'], true], [$this->keys($tree), $tree->truncated]);

        $this->folders->first = static fn (string $method, string $path): ?MockResponse => str_contains($path, 'mailFolders?') ? MailboxGraphFake::json(['error' => ['code' => 'ErrorItemNotFound']], 404) : null;
        $this->expectFailure(MailboxProviderFailure::NOT_FOUND, fn (): MailboxFolderTree => $this->tree());

        $this->folders->first = static fn (string $method, string $path): ?MockResponse => str_contains($path, 'mailFolders?') ? MailboxGraphFake::json(['error' => ['code' => 'x']]) : null;
        $this->expectFailure(MailboxProviderFailure::REFUSED, fn (): MailboxFolderTree => $this->tree());
    }

    public function testTheListIsStillUsefulWithoutTheWellKnownNames(): void
    {
        $this->folders->add('a');
        $answers = [
            'batch refused' => MailboxGraphFake::json(['error' => ['code' => 'ErrorAccessDenied']], 403),
            'throttled'     => MailboxGraphFake::json(['error' => ['code' => 'x']], 429),
            'no responses'  => MailboxGraphFake::json(['responses' => 'x']),
            'one throttled' => MailboxGraphFake::json(['responses' => [['id' => 'inbox', 'status' => 429], ['id' => 'other', 'status' => 200, 'body' => ['id' => 'a']], 'x', ['id' => 'sentitems', 'status' => 200], ['id' => 'archive', 'status' => 404]]]),
        ];
        foreach ($answers as $case => $answer) {
            $this->folders->first = static fn (string $method, string $path): ?MockResponse => str_contains($path, '$batch') ? $answer : null;
            $tree                 = $this->tree();
            self::assertSame([['a'], false, false, null], [$this->keys($tree), $tree->truncated, $tree->wellKnownNamesRead, $tree->folders[0]->wellKnownName], $case);
            self::assertSame(MailboxStatus::Active, $this->engine->status($this->ana)->status, $case);
        }

        $this->folders->first = static fn (string $method, string $path): ?MockResponse => str_contains($path, '$batch') ? MailboxGraphFake::json(['error' => ['code' => 'InvalidAuthenticationToken']], 401) : null;

        try {
            $this->tree();
            self::fail('The token was refused.');
        } catch (MailboxGrantFailure $failure) {
            self::assertSame(GrantFailureReason::Revoked, $failure->reason);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: bool, 2: bool}> next link, accepted at the top, accepted under `Par_ent`
     */
    public static function links(): iterable
    {
        $base = MailboxGraphFake::BASE;
        yield 'other host' => ['https://graph.example.net/v1.0/me/mailFolders?$skip=1', false, false];
        yield 'plain http' => ['http://graph.microsoft.com/v1.0/me/mailFolders?$skip=1', false, false];
        yield 'user info' => ['https://graph.microsoft.com@evil.example/v1.0/me/mailFolders?$skip=1', false, false];
        yield 'beta' => ['https://graph.microsoft.com/beta/me/mailFolders?$skip=1', false, false];
        yield 'messages' => [$base . '/me/messages?$skip=1', false, false];
        yield 'folder messages' => [$base . "/me/mailFolders('par_ent')/messages/delta?x=1", false, false];
        yield 'dot segments' => [$base . '/me/mailFolders/../messages', false, false];
        yield 'encoded dots' => [$base . '/me/mailFolders/%252e%252e/childFolders', false, false];
        yield 'path parameter' => [$base . '/me/mailFolders;x/', false, false];
        yield 'other user' => [$base . '/users/bob@example.com/mailFolders?$skip=1', false, false];
        yield 'other folder' => [$base . '/me/mailFolders/Other/childFolders?$skip=1', false, false];
        yield 'not text' => ['', false, false];
        yield 'top' => [$base . '/me/mailFolders?$skip=1', true, false];
        yield 'top with slash' => [$base . '/me/mailFolders/?$skip=1', true, false];
        yield 'own address' => [$base . "/users('ana@example.com')/mailFolders?\$skip=1", true, false];
        yield 'own account id' => [$base . '/users/' . MailboxGraphFake::ACCOUNT_ID . '/mailFolders?$skip=1', true, false];
        yield 'children' => [$base . '/me/mailFolders/Par_ent/childFolders?$skip=1', false, true];
        yield 'children as a key' => [$base . "/users('ana%40example.com')/mailFolders('Par_ent')/childFolders?\$skip=1", false, true];
    }

    #[DataProvider('links')]
    public function testANextLinkIsFollowedOnlyInsideTheListedCollection(string $link, bool $top, bool $child): void
    {
        foreach (['' => $top, 'Par_ent' => $child] as $parent => $accepted) {
            $served               = 0;
            $this->folders->first = static function (string $method, string $path) use ($link, $parent, &$served): ?MockResponse {
                if ($method !== 'GET' || !str_contains($path, 'ailFolders') || str_contains($path, '$skip')) {
                    return str_contains($path, '$skip') ? MailboxGraphFake::json(['value' => [['id' => 'second']]]) : null;
                }
                $isTop = str_contains($path, 'mailFolders?');
                if ($isTop && $parent !== '') {
                    return MailboxGraphFake::json(['value' => [['id' => 'Par_ent', 'childFolderCount' => 1]]]);
                }
                ++$served;

                return MailboxGraphFake::json(['value' => [['id' => 'first']], '@odata.nextLink' => $link]);
            };
            $this->graph->requests = [];
            if ($accepted) {
                self::assertContains('second', $this->keys($this->tree()));

                continue;
            }

            try {
                $this->tree();
                self::fail('The link must be refused: ' . $link);
            } catch (MailboxProviderFailure $failure) {
                self::assertSame(MailboxProviderFailure::REFUSED, $failure->reason);
                self::assertStringNotContainsString('ana@', $failure->getMessage());
                self::assertStringNotContainsString('skip', $failure->getMessage());
            }
            self::assertSame(1, $served);
            self::assertCount(0, $this->graph->matching('$skip'), 'never followed');
        }
    }

    public function testInactiveMailboxesAndProvidersWithoutFolders(): void
    {
        $this->graph->requests = [];

        try {
            $this->reader()->tree(new MailboxId('nobody'));
            self::fail('Unknown mailbox.');
        } catch (MailboxNotActive $failure) {
            self::assertSame(MailboxStatus::Unknown, $failure->status);
        }
        self::assertSame([], $this->graph->requests);

        // The account behind the token changed: no name is read.
        $this->graph->account = ['id' => '00000000-0000-4000-8000-0000000000bb', 'mail' => 'bob@example.com', 'userPrincipalName' => 'bob@example.com'];

        try {
            $this->tree();
            self::fail('Another account.');
        } catch (MailboxNotActive $failure) {
            self::assertSame(MailboxStatus::PausedGrant, $failure->status);
        }
        self::assertCount(0, $this->graph->matching('mailFolders'));
    }

    public function testAProviderWithoutFolderListingAnswersNotSupported(): void
    {
        $gateway = $this->createMock(MailboxGatewayInterface::class);
        $gateway->method('provider')->willReturn(MailboxProvider::Imap);
        $gateway->expects(self::never())->method('account');
        $this->mailboxStore->insertMailbox(new MailboxId('mbx-imap'), MailboxProvider::Imap);
        $this->ports->add(new MailboxSettings(new MailboxId('mbx-imap'), MailboxProvider::Imap, 'ana@example.com', [FolderRef::inbox()]));
        $engine = new MailboxSyncEngine($this->mailboxStore, $this->ports, $this->ports, $this->ports, $this->ports, $this->ports, ['imap' => $gateway], $this->bus, new MailboxSyncOptions(), $this->events, $this->clock, $this->log);

        try {
            (new MailboxFolderReader($engine))->tree(new MailboxId('mbx-imap'));
            self::fail('IMAP does not list folders.');
        } catch (MailboxProviderFailure $failure) {
            self::assertSame(MailboxProviderFailure::NOT_SUPPORTED, $failure->reason);
            self::assertFalse($failure->isRetryable());
            self::assertSame('Folder listing is not supported by the mailbox provider "imap".', $failure->getMessage());
        }
    }

    public function testNoNameAddressOrTokenInLogsExceptionsOrTheProfiler(): void
    {
        $this->folders->add('a', '', ['displayName' => 'Private divorce papers'])->add('a1', 'a');
        $traced = new TraceableHttpClient($this->graph->client());
        $reader = $this->clockedReader($traced);
        $reader->tree($this->ana);
        $data = (string) json_encode($traced->getTracedRequests());
        self::assertStringContainsString('mailFolders', $data);
        self::assertStringNotContainsString('divorce', $data);

        $this->folders->first = static fn (string $method, string $path): ?MockResponse => str_contains($path, 'mailFolders') || str_contains($path, 'batch')
            ? MailboxGraphFake::json(['error' => ['code' => 'x', 'message' => 'Private divorce papers of ana@example.com']], 503) : null;

        try {
            $reader->tree($this->ana);
            self::fail('503.');
        } catch (MailboxProviderFailure $failure) {
            $text = '';
            for ($e = $failure; $e instanceof Throwable; $e = $e->getPrevious()) {
                $text .= $e->getMessage() . $e->getTraceAsString();
            }
            self::assertTrue($this->log->has('well-known folder names'));
            $text .= json_encode($this->log->records);
            foreach (['divorce', 'ana@example.com', 'fake-mbx-ana'] as $secret) {
                self::assertStringNotContainsString($secret, $text);
            }
        }
    }

    public function testTwoMailboxesDoNotMix(): void
    {
        $this->ports->add(MemoryMailboxPorts::settings('mbx-bob', 'ana@example.com', ['inbox']));
        $this->engine->start(new MailboxId('mbx-bob'));
        $reader               = $this->reader();
        $this->folders->first = function (string $method, string $path): ?MockResponse {
            $owner = str_contains($this->graph->requests[count($this->graph->requests) - 1]['authorization'], 'mbx-bob') ? 'bob' : 'ana';

            return str_contains($path, 'mailFolders?') ? MailboxGraphFake::json(['value' => [['id' => 'f-' . $owner]]]) : null;
        };
        for ($i = 0; $i < 6; ++$i) {
            $id   = $i % 2 === 0 ? 'mbx-ana' : 'mbx-bob';
            $tree = $reader->tree(new MailboxId($id));
            self::assertSame([$id, ['f-' . ($i % 2 === 0 ? 'ana' : 'bob')]], [$tree->mailbox->value, $this->keys($tree)]);
        }
    }

    public function testAGatewayCallWithoutABoundAccountRefusesAUserLink(): void
    {
        $session              = new MailboxSession($this->ana, MailboxProvider::Graph, null, null, $this->ports, $this->ports);
        $this->folders->first = static fn (string $method, string $path): ?MockResponse => str_contains($path, 'mailFolders?')
            ? MailboxGraphFake::json(['value' => [], '@odata.nextLink' => MailboxGraphFake::BASE . '/users/' . MailboxGraphFake::ACCOUNT_ID . '/mailFolders?$skip=1']) : null;
        $this->expectFailure(MailboxProviderFailure::REFUSED, fn (): MailboxFolderTree => $this->gateway->folders($session, new FolderTreeLimits()));
    }

    private function tree(FolderTreeLimits $limits = new FolderTreeLimits()): MailboxFolderTree
    {
        return $this->reader($limits)->tree($this->ana);
    }

    private function reader(FolderTreeLimits $limits = new FolderTreeLimits()): MailboxFolderReader
    {
        return new MailboxFolderReader($this->engine, $limits);
    }

    /**
     * A reader whose time limit runs on the test clock, on another HTTP client.
     */
    private function clockedReader(MockHttpClient|TraceableHttpClient $client): MailboxFolderReader
    {
        $gateway = new GraphMailboxGateway(new GraphApiClient($client, null), new GraphMessageNormalizer(new MailHtmlSanitizer(RemoteImages::Blocked)), logger: $this->log, clock: $this->clock);

        return new MailboxFolderReader(new MailboxSyncEngine($this->mailboxStore, $this->ports, $this->ports, $this->ports, $this->ports, $this->ports, ['graph' => $gateway], $this->bus, new MailboxSyncOptions(), $this->events, $this->clock, $this->log));
    }

    /**
     * @return list<string>
     */
    private function keys(MailboxFolderTree $tree): array
    {
        return array_map(static fn (MailboxFolder $folder): string => $folder->folder->key, $tree->folders);
    }

    /**
     * @param Closure(): mixed $call
     */
    private function expectFailure(string $reason, Closure $call): void
    {
        try {
            $call();
        } catch (MailboxProviderFailure $failure) {
            self::assertSame($reason, $failure->reason);

            return;
        }
        self::fail('Expected the failure ' . $reason . '.');
    }
}
