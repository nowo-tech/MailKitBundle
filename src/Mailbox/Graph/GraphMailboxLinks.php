<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Graph;

use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSession;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use SensitiveParameter;

use function hash;
use function hash_equals;
use function parse_url;
use function preg_match;
use function rawurldecode;
use function str_contains;
use function strtolower;

use const PHP_URL_PATH;

/**
 * Check of the pagination links Microsoft Graph returns to the delegated mailboxes (moved out of
 * {@see GraphMailboxGateway} in 2.13.0, so the folder listing uses the same one): a link is followed only on
 * `https://graph.microsoft.com/v1.0/` (the 1.8 SSRF guard) when its path is exactly the expected collection of `/me`,
 * of the session's address or of the account MailKit bound (`users/{id}` whose SHA-256 is the stored account hash):
 * case-insensitive, no `.` / `..` segment or `;`, even after a second URL-decoding. Stateless.
 *
 * @internal
 */
final readonly class GraphMailboxLinks
{
    /** The message delta of one mail folder. */
    public const MESSAGES_DELTA = self::FOLDER . '/messages/delta';

    /** The top-level mail folders. */
    public const TOP_FOLDERS = '/?';

    /** The child folders of one mail folder. */
    public const CHILD_FOLDERS = self::FOLDER . '/childfolders/?';

    /** Decoded, lower-cased start of every accepted path. */
    private const MAILBOX = "/v1\\.0/(?:me|users/([^/()';]+)|users\\('([^/()';]+)'\\))/mailfolders";

    /** One folder, as a segment or a key. */
    private const FOLDER = "(?:/([^/()';]+)|\\('([^/()';]+)'\\))";

    /**
     * Wires the client that holds the host check.
     */
    public function __construct(private GraphApiClient $api)
    {
    }

    /**
     * Refuses a link outside the mailbox or outside the expected collection; returns the folder the link names
     * (decoded, lower-cased), or '' for the top-level folders.
     *
     * @param string $collection one of the constants
     * @param string $operation fixed label for the error (`delta`, `list`)
     *
     * @throws MailboxGrantFailure|MailboxProviderFailure
     */
    public function folderOf(MailboxSession $session, #[SensitiveParameter] string $url, string $collection, string $operation): string
    {
        try {
            $this->api->assertGraphUrl($url, $operation);
        } catch (GraphException $failure) {
            throw GraphMailboxGateway::failure($failure, $operation);
        }
        $once  = strtolower(rawurldecode((string) parse_url($url, PHP_URL_PATH)));
        $twice = rawurldecode($once);
        foreach ([$once, $twice] as $path) {
            if (str_contains($path, ';') || preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path) === 1) {
                throw $this->outside($operation);
            }
        }
        if (preg_match('#^' . self::MAILBOX . $collection . '\z#', $once, $match) !== 1) {
            throw $this->outside($operation);
        }
        $user = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
        if ($user !== '' && $user !== $session->address && ($session->accountHash === null || !hash_equals($session->accountHash, hash('sha256', $user)))) {
            throw $this->outside($operation);
        }

        return ($match[3] ?? '') !== '' ? $match[3] : ($match[4] ?? '');
    }

    /**
     * The refusal, without the link.
     */
    public function outside(string $operation): MailboxProviderFailure
    {
        return new MailboxProviderFailure('Microsoft Graph ' . $operation . ' returned a link outside the mailbox; refused.', MailboxProviderFailure::REFUSED);
    }
}
