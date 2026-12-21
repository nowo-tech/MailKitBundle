<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Graph;

use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Mailbox\Engine\FolderTreeLimits;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSession;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\MailboxFolder;
use Nowo\MailKitBundle\Mailbox\Value\MailboxFolderTree;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

use function array_shift;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function max;
use function mb_substr;
use function preg_match;
use function preg_replace;
use function rawurlencode;
use function strtolower;
use function trim;

/**
 * Folder tree of a delegated Outlook mailbox (2.13.0, spec 008): `GET /me/mailFolders`, then
 * `/me/mailFolders/{id}/childFolders` for each folder that says it has children, breadth first, following `@odata.nextLink`
 * only after {@see GraphMailboxLinks} accepted it. Graph v1.0 has no property with the well-known name of a folder, so
 * the ids of the ten names of {@see FolderRef::WELL_KNOWN} are asked in one `$batch` call.
 *
 * - The parent of a folder is the folder whose children were asked, never what the answer claims, and an id already
 *   listed is skipped: no loop is possible.
 * - Hidden folders and search folders (virtual: their messages are in other folders) are left out.
 * - Limits: folders, depth, provider calls and time; each call is also cut at the time left, and the names call at half
 *   of it. Nothing read at all is a transient failure, never an empty list.
 * - Names never reach a log, an exception or the HTTP client's profiler (`trace_content` off).
 *
 * Stateless.
 *
 * @internal
 */
final readonly class GraphFolderTreeReader
{
    /** Fields read per folder. */
    public const SELECT = 'id,displayName,childFolderCount,unreadItemCount,totalItemCount,isHidden';

    /** Folders asked per page. */
    public const PAGE_SIZE = 100;

    /** Cap of one page or of the batch answer. */
    private const MAX_BYTES = 1_048_576;

    /** Control, line separator and bidirectional formatting characters, replaced by one space. */
    private const UNSAFE_NAME = '/[\p{Cc}\p{Zl}\p{Zp}\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u';

    /**
     * Wires the client, the link check and the clock of the time limit.
     */
    public function __construct(
        private GraphApiClient $api,
        private GraphMailboxLinks $links,
        private ClockInterface $clock,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Reads the tree within the limits.
     *
     * @throws MailboxGrantFailure the grant is gone or lacks a scope
     * @throws MailboxProviderFailure transient, or an answer or link that was refused
     */
    public function read(MailboxSession $session, FolderTreeLimits $limits): MailboxFolderTree
    {
        $budget    = new FolderTreeBudget($limits, $this->clock);
        $names     = $this->wellKnownNames($session, $budget);
        $folders   = [];
        $seen      = [];
        $truncated = false;
        /** @var list<array{0: FolderRef|null, 1: int, 2: string|null}> $queue parent, depth of its children, next link */
        $queue = [[null, 1, null]];
        while ($queue !== []) {
            [$parent, $depth, $link] = array_shift($queue);
            $page                    = $budget->take() ? $this->page($session, $parent, $link, $budget, $folders !== []) : null;
            if ($page === null && !$parent instanceof FolderRef && $link === null) {
                // Audit ZOE-L4: the names call used up the listing; an empty list would read as an empty mailbox.
                throw new MailboxProviderFailure('Microsoft Graph list: no time left to read the folders.', MailboxProviderFailure::TRANSIENT);
            }
            if ($page === null) {
                // No call or time left (so the rest of the queue ends here too), or this folder has just gone away.
                $truncated = true;

                continue;
            }
            foreach ($page['items'] as $item) {
                if (is_array($item) && (($item['isHidden'] ?? null) === true || ($item['@odata.type'] ?? null) === '#microsoft.graph.mailSearchFolder')) {
                    continue;
                }
                $id = is_array($item) && is_string($item['id'] ?? null) ? $item['id'] : '';
                if (!is_array($item) || preg_match(FolderRef::PATTERN, $id) !== 1) {
                    // It could not be followed: say that the list is not whole.
                    $truncated = true;

                    continue;
                }
                if (isset($seen[$id])) {
                    continue;
                }
                if (count($folders) >= $limits->maxFolders) {
                    $truncated = true;

                    break 2;
                }
                $seen[$id] = true;
                $folder    = new FolderRef($id);
                $folders[] = new MailboxFolder($folder, $parent, $this->name($item['displayName'] ?? null), $this->count($item['unreadItemCount'] ?? null), $this->count($item['totalItemCount'] ?? null), $names['names'][$id] ?? null);
                if (!is_int($item['childFolderCount'] ?? null)) {
                    // Audit ZOE-I3: it may have children nobody will ask for.
                    $truncated = true;
                }
                if ($this->count($item['childFolderCount'] ?? null) > 0) {
                    if ($depth >= $limits->maxDepth) {
                        $truncated = true;
                    } else {
                        $queue[] = [$folder, $depth + 1, null];
                    }
                }
            }
            if ($page['next'] !== null) {
                // The next page of the same folder comes first, so siblings stay together.
                $queue = [[$parent, $depth, $page['next']], ...$queue];
            }
        }

        return new MailboxFolderTree($session->mailbox, $folders, $truncated, $names['read']);
    }

    /**
     * One page of the children of a folder (null: the top-level folders); null when the folder has gone away since it
     * was listed, or when the time ended during the call and there is something to answer.
     *
     * @param bool $partial some folder is already listed
     *
     * @throws MailboxGrantFailure
     * @throws MailboxProviderFailure
     *
     * @return array{items: array<mixed>, next: string|null}|null
     */
    private function page(MailboxSession $session, ?FolderRef $parent, #[SensitiveParameter] ?string $link, FolderTreeBudget $budget, bool $partial): ?array
    {
        $credential = new DelegatedGraphCredential($session);
        $options    = $this->options($budget);

        try {
            if ($link !== null) {
                $data = $this->api->callUrl($credential, 'GET', $link, $options, [200], 'list', self::MAX_BYTES);
            } else {
                $path = '/me/mailFolders' . ($parent instanceof FolderRef ? '/' . rawurlencode($parent->key) . '/childFolders' : '');
                $data = $this->api->call($credential, 'GET', $path . '?$select=' . self::SELECT . '&$top=' . self::PAGE_SIZE, $options, [200], 'list', self::MAX_BYTES);
            }
        } catch (GraphException $exception) {
            $failure = GraphMailboxGateway::failure($exception, 'list');
            if ($failure instanceof MailboxProviderFailure
                && (($parent instanceof FolderRef && $failure->reason === MailboxProviderFailure::NOT_FOUND) || ($partial && $failure->isRetryable() && $budget->isExpired()))) {
                return null;
            }

            throw $failure;
        }
        if (!is_array($data['value'] ?? null)) {
            throw new MailboxProviderFailure('Microsoft Graph list answered without a folder collection.', MailboxProviderFailure::REFUSED, 200);
        }
        $next = is_string($data['@odata.nextLink'] ?? null) ? $data['@odata.nextLink'] : null;
        if ($next !== null) {
            $named = $this->links->folderOf($session, $next, $parent instanceof FolderRef ? GraphMailboxLinks::CHILD_FOLDERS : GraphMailboxLinks::TOP_FOLDERS, 'list');
            if ($named !== strtolower($parent instanceof FolderRef ? $parent->key : '')) {
                throw $this->links->outside('list');
            }
        }

        return ['items' => $data['value'], 'next' => $next];
    }

    /**
     * Folder id => well-known name, read in one `$batch` call. A name the mailbox does not have (404) is an answer; any
     * other failure of the call or of one name only says that the names were not all read: the list is still useful.
     *
     * @throws MailboxGrantFailure the token was refused
     *
     * @return array{names: array<array-key, string>, read: bool}
     */
    private function wellKnownNames(MailboxSession $session, FolderTreeBudget $budget): array
    {
        // Always granted: a listing starts with at least one call and one second.
        $budget->take();
        $requests = [];
        foreach (FolderRef::WELL_KNOWN as $name) {
            $requests[] = ['id' => $name, 'method' => 'GET', 'url' => '/me/mailFolders/' . $name . '?$select=id', 'headers' => ['Prefer' => 'IdType="ImmutableId"']];
        }

        try {
            $data = $this->api->call(new DelegatedGraphCredential($session), 'POST', '/$batch', ['json' => ['requests' => $requests]] + $this->options($budget, 2), [200], 'list', self::MAX_BYTES);
        } catch (GraphException $exception) {
            // A 403 here is about batching, not about the mailbox: the listing itself finds a missing scope.
            $failure = GraphMailboxGateway::failure($exception, 'list', true);
            if ($failure instanceof MailboxGrantFailure) {
                throw $failure;
            }
            $this->logger?->notice('Microsoft Graph did not answer the well-known folder names; the folders are listed without them.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $session->mailbox->value, 'status' => $failure->status]);

            return ['names' => [], 'read' => false];
        }
        $names    = [];
        $answered = [];
        foreach (is_array($data['responses'] ?? null) ? $data['responses'] : [] as $response) {
            $name = is_array($response) && is_string($response['id'] ?? null) ? $response['id'] : '';
            if (!is_array($response) || !in_array($name, FolderRef::WELL_KNOWN, true)) {
                continue;
            }
            $id = is_array($response['body'] ?? null) && is_string($response['body']['id'] ?? null) ? $response['body']['id'] : '';
            if (($response['status'] ?? null) === 200 && $id !== '') {
                $names[$id]      = $name;
                $answered[$name] = true;
            } elseif (($response['status'] ?? null) === 404) {
                $answered[$name] = true;
            }
        }

        return ['names' => $names, 'read' => count($answered) === count(FolderRef::WELL_KNOWN)];
    }

    /**
     * Request options of every call: the id form of the delta and subscription calls, the time left as a hard limit
     * and no copy of the answer (folder names) in the HTTP client's profiler.
     *
     * @param int $share the call gets the time left divided by this
     *
     * @return array<string, mixed>
     */
    private function options(FolderTreeBudget $budget, int $share = 1): array
    {
        return [
            'headers' => ['Prefer' => 'IdType="ImmutableId"'],
            // 0 would mean "no limit".
            'max_duration' => max(0.1, $budget->secondsLeft() / $share),
            'extra'        => ['trace_content' => false],
        ];
    }

    private function name(#[SensitiveParameter] mixed $value): string
    {
        return mb_substr(trim((string) preg_replace(self::UNSAFE_NAME, ' ', is_string($value) ? $value : '')), 0, MailboxFolder::MAX_NAME);
    }

    private function count(mixed $value): int
    {
        return is_int($value) && $value > 0 ? $value : 0;
    }
}
