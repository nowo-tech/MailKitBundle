<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Client;

use DateTimeImmutable;
use Throwable;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;
use Webklex\PHPIMAP\IMAP;

use function array_keys;
use function array_values;
use function ctype_digit;
use function is_array;
use function is_int;
use function is_string;
use function mb_check_encoding;
use function mb_convert_encoding;
use function preg_match;
use function sort;

/**
 * One session of {@see WebklexImapConnector} (2.12.0). Folder names are sent in IMAP modified UTF-7 when they are not
 * ASCII. A server error on a read becomes {@see ImapFailure::PROTOCOL} (or {@see ImapFailure::FOLDER_MISSING} when
 * opening a folder) with a fixed message.
 *
 * @internal
 */
final class WebklexImapConnection implements ImapConnectionInterface
{
    private bool $closed = false;

    /**
     * Wraps a connected protocol object.
     */
    public function __construct(private readonly ImapProtocol $protocol)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function examine(string $folder): ImapFolderStatus
    {
        return $this->open($folder, false);
    }

    /**
     * {@inheritDoc}
     */
    public function select(string $folder): ImapFolderStatus
    {
        return $this->open($folder, true);
    }

    /**
     * {@inheritDoc}
     */
    public function searchSince(DateTimeImmutable $day): array
    {
        return $this->search(['SINCE', $day->format('d-M-Y')], 1);
    }

    /**
     * {@inheritDoc}
     */
    public function searchFrom(int $uid): array
    {
        // "n:*" also matches the highest UID when every UID is below n (RFC 3501): filtered out here.
        return $this->search(['UID', $uid . ':*'], $uid);
    }

    /**
     * {@inheritDoc}
     */
    public function sizes(array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $data  = $this->fetch('RFC822.SIZE', $uids, 'size');
        $sizes = [];
        foreach ($data as $uid => $size) {
            if (is_int($uid) && (is_int($size) || (is_string($size) && ctype_digit($size)))) {
                $sizes[$uid] = (int) $size;
            }
        }

        return $sizes;
    }

    /**
     * {@inheritDoc}
     */
    public function fetchRaw(int $uid): ?string
    {
        $value = $this->fetch('RFC822', [$uid], 'fetch')[$uid] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * {@inheritDoc}
     */
    public function fetchHeader(int $uid): ?string
    {
        $value = $this->fetch('RFC822.HEADER', [$uid], 'fetch header')[$uid] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * {@inheritDoc}
     */
    public function addSeen(int $uid): void
    {
        try {
            $this->protocol->store(['\Seen'], $uid, null, '+', true, IMAP::ST_UID);
        } catch (Throwable) {
            throw new ImapFailure(ImapFailure::PROTOCOL, 'store');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function move(int $uid, string $folder): void
    {
        $target = $this->protocol->escapeString($this->encode($folder));

        try {
            $this->protocol->requestAndResponse('UID MOVE', [(string) $uid, $target], true);

            return;
        } catch (ImapServerErrorException) {
            // A server without MOVE (RFC 6851): copy, flag, then expunge only this UID below.
        } catch (Throwable) {
            throw new ImapFailure(ImapFailure::PROTOCOL, 'move');
        }

        try {
            $this->protocol->requestAndResponse('UID COPY', [(string) $uid, $target], true);
            $this->protocol->store(['\Deleted'], $uid, null, '+', true, IMAP::ST_UID);
        } catch (Throwable) {
            throw new ImapFailure(ImapFailure::PROTOCOL, 'move');
        }

        try {
            // UIDPLUS: never a plain EXPUNGE, which would remove every message flagged \Deleted by someone else.
            $this->protocol->requestAndResponse('UID EXPUNGE', [(string) $uid], true);
        } catch (Throwable) {
            // Without UIDPLUS the copy is in the target folder and the original stays flagged \Deleted (and \Seen) for
            // the mailbox's own clean-up; the cursor never reads it again.
        }
    }

    /**
     * {@inheritDoc}
     */
    public function exists(string $folder): bool
    {
        $name = $this->encode($folder);

        try {
            $list = $this->protocol->folders('', $name)->data();
        } catch (Throwable) {
            throw new ImapFailure(ImapFailure::PROTOCOL, 'list');
        }
        foreach (is_array($list) ? array_keys($list) : [] as $found) {
            if ($found === $name || (is_string($found) && preg_match('/^inbox\z/i', $name) === 1 && preg_match('/^inbox\z/i', $found) === 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function create(string $folder): void
    {
        try {
            $this->protocol->createFolder($this->encode($folder));
        } catch (Throwable) {
            throw new ImapFailure(ImapFailure::PROTOCOL, 'create');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        // @igor-ignore - A connection object lives for one operation (built per call, closed in finally), never shared.
        $this->closed = true;

        try {
            $this->protocol->logout();
        } catch (Throwable) {
            // Best effort: the socket is dropped with the object anyway.
        }
    }

    private function open(string $folder, bool $write): ImapFolderStatus
    {
        try {
            $response = $write ? $this->protocol->selectFolder($this->encode($folder)) : $this->protocol->examineFolder($this->encode($folder));
            $data     = $response->getErrors() === [] ? $response->data() : null;
        } catch (ImapServerErrorException) {
            throw new ImapFailure(ImapFailure::FOLDER_MISSING, 'open folder');
        } catch (Throwable) {
            throw new ImapFailure(ImapFailure::PROTOCOL, 'open folder');
        }
        if (!is_array($data)) {
            throw new ImapFailure(ImapFailure::FOLDER_MISSING, 'open folder');
        }
        $validity = $data['uidvalidity'] ?? null;
        $next     = $data['uidnext'] ?? null;
        if (!is_int($validity) || $validity < 1) {
            // Without UIDVALIDITY no cursor can be trusted.
            throw new ImapFailure(ImapFailure::PROTOCOL, 'open folder');
        }

        return new ImapFolderStatus($validity, is_int($next) ? $next : 0, is_int($data['exists'] ?? null) ? $data['exists'] : 0);
    }

    /**
     * @param list<string> $criteria
     *
     * @return list<int>
     */
    private function search(array $criteria, int $min): array
    {
        try {
            $data = $this->protocol->search($criteria, IMAP::ST_UID)->data();
        } catch (Throwable) {
            throw new ImapFailure(ImapFailure::PROTOCOL, 'search');
        }
        $uids = [];
        foreach (is_array($data) ? $data : [] as $value) {
            if ((is_string($value) && ctype_digit($value)) || is_int($value)) {
                $uid = (int) $value;
                if ($uid >= $min) {
                    $uids[$uid] = $uid;
                }
            }
        }
        $uids = array_values($uids);
        sort($uids);

        return $uids;
    }

    /**
     * @param list<int> $uids
     *
     * @return array<mixed>
     */
    private function fetch(string $item, array $uids, string $step): array
    {
        try {
            $data = $this->protocol->fetch([$item], $uids, null, IMAP::ST_UID)->data();
        } catch (Throwable) {
            throw new ImapFailure(ImapFailure::PROTOCOL, $step);
        }

        return is_array($data) ? $data : [];
    }

    /**
     * A folder name as sent: unchanged when ASCII, IMAP modified UTF-7 otherwise (RFC 3501 section 5.1.3).
     */
    private function encode(string $folder): string
    {
        if (preg_match('/[\x80-\xFF]/', $folder) !== 1 || !mb_check_encoding($folder, 'UTF-8')) {
            return $folder;
        }

        return mb_convert_encoding($folder, 'UTF7-IMAP', 'UTF-8');
    }
}
