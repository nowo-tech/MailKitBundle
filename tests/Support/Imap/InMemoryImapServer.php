<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support\Imap;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapConnectionInterface;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapConnectorInterface;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapEndpoint;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFailure;
use Nowo\MailKitBundle\Mailbox\Imap\ImapAuthMode;
use Nowo\MailKitBundle\Mailbox\Imap\ImapMailboxGateway;
use SensitiveParameter;

use function array_keys;
use function count;
use function hash_equals;
use function in_array;
use function strtoupper;

/**
 * An IMAP server in memory (2.12.0 test kit): a {@see ImapConnectorInterface} for your tests, with no network. Wire it
 * in place of the default connector (service `Nowo\MailKitBundle\Mailbox\Imap\Client\ImapConnectorInterface`) or give
 * it to {@see ImapMailboxGateway} directly.
 *
 * - Folders with a UIDVALIDITY and a next UID; {@see deliver()} appends a message, {@see renumber()} simulates a server
 *   that reset its UIDs (new UIDVALIDITY).
 * - One accepted user name and secret (password or token); anything else fails the login.
 * - {@see failNext()} makes the next call of one operation fail with an {@see ImapFailure} kind.
 * - {@see $log} records every command (`connect`, `login`, `examine INBOX`, `fetch 3`, `seen 3`, `move 3 Processed`, …)
 *   and {@see $endpoints} every endpoint, so a test can assert what was read, when and where.
 * - `$supportsMove = false` simulates a server without MOVE (copy, flag and UID EXPUNGE).
 *
 * For tests only: not thread-safe and not registered as a service.
 */
final class InMemoryImapServer implements ImapConnectorInterface
{
    /** @var array<string, array{validity: int, next: int, messages: array<int, array{raw: string, flags: list<string>, date: DateTimeImmutable}>}> */
    private array $folders = [];

    /** @var array<string, string> operation => failure kind, for the next call */
    private array $failures = [];

    /** @var list<string> commands, in order */
    public array $log = [];

    /** @var list<ImapEndpoint> endpoints connected to, in order */
    public array $endpoints = [];

    /** Connections opened and not closed yet. */
    public int $open = 0;

    /** @var (Closure(string, string): void)|null called before every command (operation, detail): a race hook */
    public ?Closure $onStep = null;

    /** False: the server answers MOVE with NO (the client falls back to COPY + `\Deleted` + UID EXPUNGE). */
    public bool $supportsMove = true;

    /**
     * @param string $username the accepted user name
     * @param string $secret the accepted password or access token
     */
    public function __construct(
        private readonly string $username = 'inbox@example.com',
        #[SensitiveParameter]
        private readonly string $secret = 'secret',
    ) {
        $this->addFolder('INBOX');
    }

    /**
     * Creates a folder (no-op when it exists).
     */
    public function addFolder(string $name, int $uidValidity = 1): void
    {
        $this->folders[$this->key($name)] ??= ['validity' => $uidValidity, 'next' => 1, 'messages' => []];
    }

    /**
     * Appends a message to a folder; returns its UID.
     *
     * @param list<string> $flags e.g. `['\Seen']`
     */
    public function deliver(string $folder, string $raw, array $flags = [], ?DateTimeImmutable $date = null): int
    {
        $key                     = $this->folder($folder);
        $state                   = $this->folders[$key];
        $uid                     = $state['next'];
        $state['next']           = $uid + 1;
        $state['messages'][$uid] = ['raw' => $raw, 'flags' => $flags, 'date' => $date ?? new DateTimeImmutable()];
        $this->folders[$key]     = $state;

        return $uid;
    }

    /**
     * Gives a folder a new UIDVALIDITY and renumbers its messages from 1 (what a server does after a rebuild).
     */
    public function renumber(string $folder, int $uidValidity): void
    {
        $key      = $this->folder($folder);
        $messages = [];
        $uid      = 1;
        foreach ($this->folders[$key]['messages'] as $message) {
            $messages[$uid++] = $message;
        }
        $this->folders[$key] = ['validity' => $uidValidity, 'next' => $uid, 'messages' => $messages];
    }

    /**
     * The messages of a folder by UID.
     *
     * @return array<int, array{raw: string, flags: list<string>, date: DateTimeImmutable}>
     */
    public function messages(string $folder): array
    {
        return $this->folders[$this->folder($folder)]['messages'];
    }

    /**
     * Whether a folder exists.
     */
    public function hasFolder(string $folder): bool
    {
        return isset($this->folders[$this->key($folder)]);
    }

    /**
     * The next call of `$operation` fails with `$kind`.
     *
     * @param string $operation `connect`, `login`, `examine`, `select`, `search`, `sizes`, `fetch`, `header`, `seen`,
     *                          `move`, `exists` or `create`
     * @param string $kind an {@see ImapFailure} kind
     */
    public function failNext(string $operation, string $kind = ImapFailure::PROTOCOL): void
    {
        $this->failures[$operation] = $kind;
    }

    /**
     * {@inheritDoc}
     */
    public function connect(ImapEndpoint $endpoint, string $username, #[SensitiveParameter] string $secret, ImapAuthMode $mode): ImapConnectionInterface
    {
        $this->endpoints[] = $endpoint;
        $this->step('connect');
        $this->log[] = 'login ' . $mode->value;
        if (isset($this->failures['login']) || $username !== $this->username || !hash_equals($this->secret, $secret)) {
            unset($this->failures['login']);

            throw new ImapFailure(ImapFailure::AUTH, 'login');
        }
        ++$this->open;

        return new InMemoryImapConnection($this);
    }

    /**
     * Records a command and throws when a failure was armed for it (used by the connection).
     *
     * @internal
     */
    public function step(string $operation, string $detail = ''): void
    {
        if ($this->onStep instanceof Closure) {
            ($this->onStep)($operation, $detail);
        }
        $this->log[] = $operation . ($detail !== '' ? ' ' . $detail : '');
        if (isset($this->failures[$operation])) {
            $kind = $this->failures[$operation];
            unset($this->failures[$operation]);

            throw new ImapFailure($kind, $operation);
        }
    }

    /**
     * UIDVALIDITY, next UID and count of a folder, or null when it is missing (used by the connection).
     *
     * @internal
     *
     * @return array{0: int, 1: int, 2: int}|null
     */
    public function status(string $folder): ?array
    {
        $state = $this->folders[$this->key($folder)] ?? null;

        return $state === null ? null : [$state['validity'], $state['next'], count($state['messages'])];
    }

    /**
     * UIDs of a folder, optionally since a day (used by the connection).
     *
     * @internal
     *
     * @return list<int>
     */
    public function uids(string $folder, ?DateTimeImmutable $since = null): array
    {
        $uids = [];
        foreach ($this->folders[$this->folder($folder)]['messages'] as $uid => $message) {
            if (!$since instanceof DateTimeImmutable || $message['date']->format('Y-m-d') >= $since->format('Y-m-d')) {
                $uids[] = $uid;
            }
        }

        return $uids;
    }

    /**
     * One message, or null (used by the connection).
     *
     * @internal
     *
     * @return array{raw: string, flags: list<string>, date: DateTimeImmutable}|null
     */
    public function message(string $folder, int $uid): ?array
    {
        return $this->folders[$this->folder($folder)]['messages'][$uid] ?? null;
    }

    /**
     * Adds a flag (used by the connection).
     *
     * @internal
     */
    public function flag(string $folder, int $uid, string $flag): void
    {
        $key = $this->folder($folder);
        if (isset($this->folders[$key]['messages'][$uid]) && !in_array($flag, $this->folders[$key]['messages'][$uid]['flags'], true)) {
            $this->folders[$key]['messages'][$uid]['flags'][] = $flag;
        }
    }

    /**
     * Moves a message (used by the connection): false when it is not in the source folder.
     *
     * @internal
     */
    public function transfer(string $from, int $uid, string $to): bool
    {
        $source  = $this->folder($from);
        $target  = $this->folder($to);
        $message = $this->folders[$source]['messages'][$uid] ?? null;
        if ($message === null) {
            return false;
        }
        unset($this->folders[$source]['messages'][$uid]);
        $state                             = $this->folders[$target];
        $state['messages'][$state['next']] = $message;
        ++$state['next'];
        $this->folders[$target] = $state;

        return true;
    }

    /**
     * Names of the folders.
     *
     * @return list<string>
     */
    public function folderNames(): array
    {
        return array_keys($this->folders);
    }

    /**
     * Closes one connection (used by the connection).
     *
     * @internal
     */
    public function closed(): void
    {
        --$this->open;
        $this->log[] = 'logout';
    }

    /**
     * The key of an existing folder.
     *
     * @throws ImapFailure {@see ImapFailure::FOLDER_MISSING}
     */
    private function folder(string $name): string
    {
        $key = $this->key($name);
        if (!isset($this->folders[$key])) {
            throw new ImapFailure(ImapFailure::FOLDER_MISSING, 'folder');
        }

        return $key;
    }

    private function key(string $name): string
    {
        if ($name === '') {
            throw new InvalidArgumentException('A folder needs a name.');
        }

        return strtoupper($name) === 'INBOX' ? 'INBOX' : $name;
    }
}
