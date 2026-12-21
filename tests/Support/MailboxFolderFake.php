<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support;

use Closure;
use Symfony\Component\HttpClient\Response\MockResponse;

use function array_map;
use function array_slice;
use function count;
use function is_array;
use function parse_str;
use function parse_url;
use function preg_match;
use function rawurlencode;

use const PHP_URL_QUERY;

/**
 * Folder tree of the simulated Microsoft Graph (2.13.0): answers `GET /me/mailFolders`, `/childFolders` (pages of
 * {@see $pageSize}), `GET /me/mailFolders/{key}` and the `$batch` call of the well-known names. Use {@see answer()} as
 * the override of {@see MailboxGraphFake}. Fixture data only.
 */
final class MailboxFolderFake
{
    /** @var array<string, list<mixed>> parent id ('' = top level) => folder resources */
    public array $children = [];

    /** @var array<string, string> well-known name => folder id */
    public array $wellKnown = [];

    /** @var array<string, true> keys Graph no longer knows */
    public array $gone = [];

    public int $pageSize = 100;

    /** @var (Closure(string, string, array<mixed>): ?MockResponse)|null answers first */
    public ?Closure $first = null;

    /**
     * Adds a folder under a parent ('' = top level) and counts it in the parent's `childFolderCount`.
     *
     * @param array<string, mixed> $fields
     */
    public function add(string $id, string $parent = '', array $fields = []): self
    {
        $this->children[$parent][] = $fields + ['id' => $id, 'displayName' => 'Name of ' . $id, 'childFolderCount' => 0, 'unreadItemCount' => 1, 'totalItemCount' => 2, 'isHidden' => false];
        $count                     = count($this->children[$parent]);
        foreach ($this->children as $key => $list) {
            $this->children[$key] = array_map(static fn (mixed $folder): mixed => is_array($folder) && ($folder['id'] ?? null) === $parent ? ['childFolderCount' => $count] + $folder : $folder, $list);
        }

        return $this;
    }

    /**
     * @param array<mixed> $body
     */
    public function answer(string $method, string $path, array $body): ?MockResponse
    {
        $response = $this->first instanceof Closure ? ($this->first)($method, $path, $body) : null;
        if ($response instanceof MockResponse) {
            return $response;
        }
        if ($path === '/v1.0/$batch') {
            $answers = [];
            foreach (is_array($body['requests'] ?? null) ? $body['requests'] : [] as $request) {
                $name      = is_array($request) ? (string) ($request['id'] ?? '') : '';
                $answers[] = isset($this->wellKnown[$name])
                    ? ['id' => $name, 'status' => 200, 'body' => ['id' => $this->wellKnown[$name]]]
                    : ['id' => $name, 'status' => 404, 'body' => ['error' => ['code' => 'ErrorItemNotFound']]];
            }

            return MailboxGraphFake::json(['responses' => $answers]);
        }
        if (preg_match("#^/v1\\.0/me/mailFolders(?:/|\\(')([^/?']+)(?:'\\))?(?:\\?|/messages/delta)#", $path, $m) === 1 && isset($this->gone[$m[1]])) {
            return MailboxGraphFake::json(['error' => ['code' => 'ErrorItemNotFound']], 404);
        }
        if ($method !== 'GET' || preg_match('#^/v1\.0/me/mailFolders(?:/([^/?]+)/childFolders)?\?#', $path, $m) !== 1) {
            return null;
        }
        $parent = $m[1] ?? '';
        if (isset($this->gone[$parent])) {
            return MailboxGraphFake::json(['error' => ['code' => 'ErrorItemNotFound']], 404);
        }
        parse_str((string) parse_url('https://x' . $path, PHP_URL_QUERY), $query);
        $skip = (int) ($query['$skip'] ?? 0);
        $all  = $this->children[$parent] ?? [];
        $next = $skip + $this->pageSize;

        return MailboxGraphFake::json(['value' => array_slice($all, $skip, $this->pageSize)] + ($next < count($all)
            ? ['@odata.nextLink' => MailboxGraphFake::BASE . '/me/mailFolders' . ($parent !== '' ? '/' . rawurlencode($parent) . '/childFolders' : '') . '?$skip=' . $next]
            : []));
    }
}
