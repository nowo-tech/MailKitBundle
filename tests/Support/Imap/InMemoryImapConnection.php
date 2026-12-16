<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support\Imap;

use DateTimeImmutable;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapConnectionInterface;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFailure;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFolderStatus;

use function array_slice;
use function array_values;
use function count;
use function max;
use function strlen;
use function strpos;
use function substr;

/**
 * One session of {@see InMemoryImapServer} (2.12.0 test kit). Reads on a folder opened with `examine()` never change
 * flags; flag changes and moves need `select()`, like a real server.
 */
final class InMemoryImapConnection implements ImapConnectionInterface
{
    private ?string $folder = null;

    private bool $writable = false;

    private bool $closed = false;

    /**
     * Session of the server.
     */
    public function __construct(private readonly InMemoryImapServer $server)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function examine(string $folder): ImapFolderStatus
    {
        return $this->open('examine', $folder, false);
    }

    /**
     * {@inheritDoc}
     */
    public function select(string $folder): ImapFolderStatus
    {
        return $this->open('select', $folder, true);
    }

    /**
     * {@inheritDoc}
     */
    public function searchSince(DateTimeImmutable $day, int $limit = self::MAX_UIDS): array
    {
        $this->server->step('search', 'since ' . $day->format('Y-m-d'));

        return array_slice($this->server->uids($this->current(), $day), 0, $limit);
    }

    /**
     * {@inheritDoc}
     */
    public function searchFrom(int $uid, int $limit = self::MAX_UIDS): array
    {
        $this->server->step('search', 'from ' . $uid);
        $found = [];
        foreach ($this->server->uids($this->current()) as $candidate) {
            if ($candidate >= $uid) {
                $found[] = $candidate;
            }
        }

        return array_slice($found, 0, $limit);
    }

    /**
     * {@inheritDoc}
     */
    public function highestUid(): int
    {
        $this->server->step('search', 'highest');
        $all = $this->server->uids($this->current());

        return $all === [] ? 0 : max($all);
    }

    /**
     * {@inheritDoc}
     */
    public function sizes(array $uids): array
    {
        $this->server->step('sizes', (string) count($uids));
        $sizes = [];
        foreach ($uids as $uid) {
            $message = $this->server->message($this->current(), $uid);
            if ($message !== null) {
                $sizes[$uid] = strlen($message['raw']);
            }
        }

        return $sizes;
    }

    /**
     * {@inheritDoc}
     */
    public function fetchRaw(int $uid, int $maxBytes): ?string
    {
        $this->server->step('fetch', (string) $uid);
        $raw = $this->server->message($this->current(), $uid)['raw'] ?? null;

        return $raw === null ? null : substr($raw, 0, $maxBytes);
    }

    /**
     * {@inheritDoc}
     */
    public function fetchHeader(int $uid, int $maxBytes): ?string
    {
        $this->server->step('header', (string) $uid);
        $raw = $this->server->message($this->current(), $uid)['raw'] ?? null;
        if ($raw === null) {
            return null;
        }
        $end = strpos($raw, "\r\n\r\n");

        return substr($end === false ? $raw : substr($raw, 0, $end + 2), 0, $maxBytes);
    }

    /**
     * {@inheritDoc}
     */
    public function addSeen(int $uid): void
    {
        $this->server->step('seen', (string) $uid);
        $this->server->flag($this->writableFolder(), $uid, '\Seen');
    }

    /**
     * {@inheritDoc}
     */
    public function move(int $uid, string $folder): void
    {
        $this->server->step('move', $uid . ' ' . $folder);
        $source = $this->writableFolder();
        if (!$this->server->supportsMove) {
            $this->server->flag($source, $uid, '\Deleted');
        }
        $this->server->transfer($source, $uid, $folder);
    }

    /**
     * {@inheritDoc}
     */
    public function exists(string $folder): bool
    {
        $this->server->step('exists', $folder);

        return $this->server->hasFolder($folder);
    }

    /**
     * {@inheritDoc}
     */
    public function create(string $folder): void
    {
        $this->server->step('create', $folder);
        $this->server->addFolder($folder, 1);
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->server->closed();
    }

    private function open(string $operation, string $folder, bool $writable): ImapFolderStatus
    {
        $this->server->step($operation, $folder);
        $status = $this->server->status($folder);
        if ($status === null) {
            throw new ImapFailure(ImapFailure::FOLDER_MISSING, 'open folder');
        }
        $this->folder   = $folder;
        $this->writable = $writable;

        return new ImapFolderStatus(...array_values($status));
    }

    private function current(): string
    {
        if ($this->folder === null) {
            throw new ImapFailure(ImapFailure::PROTOCOL, 'no folder open');
        }

        return $this->folder;
    }

    private function writableFolder(): string
    {
        $folder = $this->current();
        if (!$this->writable) {
            throw new ImapFailure(ImapFailure::PROTOCOL, 'folder opened read-only');
        }

        return $folder;
    }
}
