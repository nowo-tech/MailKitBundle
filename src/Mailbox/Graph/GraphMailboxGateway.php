<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Graph;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use finfo;
use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\Inbound\GraphInboundProcessor;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundAddress;
use Nowo\MailKitBundle\Graph\Inbound\InboundFileTypes;
use Nowo\MailKitBundle\Graph\Send\AttachmentFilename;
use Nowo\MailKitBundle\Graph\Send\GraphMailSender;
use Nowo\MailKitBundle\Mailbox\Engine\ChangeItem;
use Nowo\MailKitBundle\Mailbox\Engine\ChangePage;
use Nowo\MailKitBundle\Mailbox\Engine\CursorExpired;
use Nowo\MailKitBundle\Mailbox\Engine\DraftRef;
use Nowo\MailKitBundle\Mailbox\Engine\DraftState;
use Nowo\MailKitBundle\Mailbox\Engine\FetchedMessage;
use Nowo\MailKitBundle\Mailbox\Engine\FolderListingMailboxGatewayInterface;
use Nowo\MailKitBundle\Mailbox\Engine\FolderTreeLimits;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxGatewayInterface;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSession;
use Nowo\MailKitBundle\Mailbox\Engine\OutgoingExtras;
use Nowo\MailKitBundle\Mailbox\Engine\ProviderAccount;
use Nowo\MailKitBundle\Mailbox\Engine\RemoteSubscription;
use Nowo\MailKitBundle\Mailbox\Engine\SubmitTokenRejected;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Html\MailHtmlSanitizer;
use Nowo\MailKitBundle\Mailbox\Html\RemoteImages;
use Nowo\MailKitBundle\Mailbox\Value\AttachmentKind;
use Nowo\MailKitBundle\Mailbox\Value\AttachmentRef;
use Nowo\MailKitBundle\Mailbox\Value\AttachmentUnavailableReason;
use Nowo\MailKitBundle\Mailbox\Value\BoundReason;
use Nowo\MailKitBundle\Mailbox\Value\FetchedAttachment;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxFolderTree;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MessageEnvelope;
use Nowo\MailKitBundle\Mailbox\Value\MessageOrigin;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingAttachment;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingKind;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingMailboxMail;
use Nowo\MailKitBundle\Mailbox\Value\ProviderAttachmentId;
use Nowo\MailKitBundle\Mailbox\Value\ProviderCall;
use Nowo\MailKitBundle\Mailbox\Value\ProviderMessageId;
use Nowo\MailKitBundle\Mailbox\Value\SyncedMessage;
use Nowo\MailKitBundle\Mailbox\Value\ThreadKey;
use Nowo\MailKitBundle\Sender\MailAddress;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;
use Throwable;

use function array_slice;
use function array_values;
use function assert;
use function base64_encode;
use function fclose;
use function fopen;
use function fread;
use function in_array;
use function is_array;
use function is_bool;
use function is_numeric;
use function is_resource;
use function is_string;
use function json_encode;
use function max;
use function mb_substr;
use function min;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function rawurlencode;
use function rewind;
use function str_contains;
use function strlen;
use function strtolower;
use function trim;

use const FILEINFO_MIME_TYPE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Microsoft Graph delegated provider of the mailbox engine (2.5.0). Calls **only** `/me/…` paths with the host's
 * token (the token decides the mailbox: a wrong address can never point it at another person's mail) through the 1.8
 * client (pinned `https://graph.microsoft.com/v1.0`, no redirects, one retry with a fresh token on 401, capped
 * answers, errors without bodies or URLs). Delta / next links are followed only when they are a mail-folder message
 * delta of `/me` or of the bound account. A folder's first delta asks Graph for the window with
 * `$filter=receivedDateTime ge …`; when Graph answers 400 to that filter (not a sync-state code), it is asked once more
 * without it and MailKit drops older messages itself on every page of that cursor (2.10.1). Every remote field is
 * validated and bounded; HTML goes through the mail sanitiser. Graph errors become grant failures (pause) only for
 * grant, consent and account problems (design section 13); everything else is a {@see MailboxProviderFailure},
 * transient or not. A followed folder Graph no longer knows has its own reason (2.13.0). The folder tree is read by
 * {@see GraphFolderTreeReader}. Stateless.
 *
 * Send (2.5.0 part 2, Q-MB-1): draft + send, never `sendMail`. A new message is a MIME draft (the 1.8 path: own
 * Message-ID, Bcc by a PATCH); a reply / reply all / forward is `createReply` / `createReplyAll` / `createForward` on
 * the original, then the host's recipients, subject and body are PATCHed over Outlook's (Q-MB-7). Attachments below
 * 2.9 MB are one POST; larger ones go through an upload session whose URL is checked against the upload host
 * allow-list before use and never receives the token. Outgoing HTML goes through the mail sanitiser with remote images
 * dropped (no script, style or event handler leaves the mailbox; no remote image is sent). These calls never resend:
 * the sender reads the draft state after any failure of the submit.
 */
final class GraphMailboxGateway implements MailboxGatewayInterface, FolderListingMailboxGatewayInterface
{
    /** Fields read by the fetch (one call). */
    public const SELECT = 'id,internetMessageId,conversationId,subject,from,sender,replyTo,toRecipients,ccRecipients,bccRecipients,receivedDateTime,sentDateTime,body,hasAttachments,internetMessageHeaders';

    /** Fields of the delta page: enough for the exclusion policy before the fetch (Q-MB-3). */
    public const DELTA_SELECT = 'id,from,sender,receivedDateTime';

    /** Most attachment references listed per message. */
    public const MAX_ATTACHMENT_REFS = 100;

    /** Inline parts whose Content-ID is read (one call each). */
    public const MAX_INLINE_LOOKUPS = 20;

    /** Graph error codes of a mailbox that does not exist behind the account. */
    public const MAILBOX_NOT_FOUND_CODES = ['MailboxNotEnabledForRESTAPI', 'MailboxNotSupportedForRESTAPI', 'ErrorInvalidUser', 'ErrorNonExistentMailbox'];

    /** Graph error codes of a withdrawn consent or access to the mailbox (403). */
    public const CONSENT_CODES = ['ErrorAccessDenied', 'AccessDenied', 'Authorization_RequestDenied', 'ErrorAccessDeniedConsent', 'ConsentRequired'];

    /** Graph error codes of a lost or invalid sync state (400 / 410): the folder resyncs (audit ZAT-I5). */
    public const SYNC_STATE_CODES = ['syncstatenotfound', 'resyncrequired', 'errorinvalidsyncstatedata', 'syncstateinvalid', 'errorsyncstatenotfound', 'errorinvalidsyncstate'];

    /**
     * Suffix of a stored cursor whose first delta ran without `$filter` (Graph refused it, request 2026-11-29): the
     * window start (UNIX seconds) follows; messages received before it are dropped on every page of that cursor.
     */
    public const WINDOW_MARK = '#mail-kit-since=';

    /** Graph error codes of a token without a needed scope. */
    public const SCOPE_MISSING_CODES = ['ErrorInsufficientPermissionsInAccessToken', 'InsufficientScopes'];

    /** Well-known name of the folder that holds every other one: it is there whenever the mailbox is. */
    private const ROOT_FOLDER = 'msgfolderroot';

    /** Cap of an oversized message's envelope read. */
    private const MAX_OVERSIZED_BYTES = 262_144;

    /** Cap of small JSON answers (account, subscriptions, attachment metadata). */
    private const MAX_SMALL_BYTES = 262_144;

    /** Cap of a delta page or an attachment list. */
    private const MAX_PAGE_BYTES = 4_194_304;

    /** Bytes of an attachment read for the content type detection. */
    private const SNIFF_BYTES = 65_536;

    /** The outgoing HTML sanitiser of a gateway built without one. */
    private readonly MailHtmlSanitizer $outgoing;

    private readonly GraphMailboxLinks $links;

    private readonly GraphFolderTreeReader $folderTree;

    /**
     * @param GraphApiClient $api the 1.8 client (built for delegated calls: host pin, no app-only tokens needed)
     * @param GraphMessageNormalizer $normalizer the 1.9 normaliser with the mailbox HTML sanitiser
     * @param int $maxMessageBytes `mailboxes.limits.max_message_bytes`
     * @param MailHtmlSanitizer|null $outgoingSanitizer sanitiser of outgoing HTML (null: remote images dropped, 2 MB)
     * @param ClockInterface|null $clock clock of the time limit of a folder listing (2.13.0; null: a monotonic one)
     */
    public function __construct(
        private readonly GraphApiClient $api,
        private readonly GraphMessageNormalizer $normalizer,
        private readonly int $maxMessageBytes = 26_214_400,
        private readonly ?LoggerInterface $logger = null,
        ?MailHtmlSanitizer $outgoingSanitizer = null,
        ?ClockInterface $clock = null,
    ) {
        $this->outgoing   = $outgoingSanitizer ?? new MailHtmlSanitizer(RemoteImages::Dropped, 2_000_000);
        $this->links      = new GraphMailboxLinks($api);
        $this->folderTree = new GraphFolderTreeReader($api, $this->links, $clock ?? new MonotonicClock(), $logger);
    }

    /**
     * {@inheritDoc}
     */
    public function provider(): MailboxProvider
    {
        return MailboxProvider::Graph;
    }

    /**
     * {@inheritDoc}
     */
    public function account(MailboxSession $session): ProviderAccount
    {
        $data = $this->call($session, 'GET', '/me?$select=id,mail,userPrincipalName', [], [200], 'account', self::MAX_SMALL_BYTES);
        $id   = is_string($data['id'] ?? null) ? $data['id'] : '';
        if (preg_match('/^[A-Za-z0-9._@-]{1,128}\z/', $id) !== 1) {
            throw new MailboxProviderFailure('Microsoft Graph account returned no usable id.', MailboxProviderFailure::REFUSED, 200);
        }
        $addresses = [];
        foreach (['mail', 'userPrincipalName'] as $field) {
            $value = is_string($data[$field] ?? null) ? strtolower(trim($data[$field])) : '';
            if ($value !== '' && mb_substr($value, 0, 254) === $value && !in_array($value, $addresses, true)) {
                $addresses[] = $value;
            }
        }

        return new ProviderAccount(strtolower($id), $addresses);
    }

    /**
     * {@inheritDoc}
     */
    public function subscribe(MailboxSession $session, FolderRef $folder, string $notificationUrl, string $clientState, int $expiresAt): RemoteSubscription
    {
        $answer = $this->call($session, 'POST', '/subscriptions', [
            'headers' => ['Prefer' => 'IdType="ImmutableId"'],
            'json'    => [
                'changeType'                => 'created',
                'notificationUrl'           => $notificationUrl,
                'lifecycleNotificationUrl'  => $notificationUrl,
                'resource'                  => "me/mailFolders('" . $folder->key . "')/messages",
                'expirationDateTime'        => $this->iso($expiresAt),
                'clientState'               => $clientState,
                'latestSupportedTlsVersion' => 'v1_2',
            ],
        ], [201], 'subscribe', self::MAX_SMALL_BYTES, true);
        $id = is_string($answer['id'] ?? null) ? $answer['id'] : '';
        if (preg_match('/^[A-Za-z0-9-]{1,128}\z/', $id) !== 1) {
            throw new MailboxProviderFailure('Microsoft Graph subscribe returned no usable id.', MailboxProviderFailure::REFUSED, 201);
        }

        return new RemoteSubscription($id, $this->timestamp($answer['expirationDateTime'] ?? null) ?? $expiresAt);
    }

    /**
     * {@inheritDoc}
     */
    public function renew(MailboxSession $session, string $subscriptionId, int $expiresAt): ?int
    {
        try {
            $answer = $this->call($session, 'PATCH', '/subscriptions/' . rawurlencode($subscriptionId), ['json' => ['expirationDateTime' => $this->iso($expiresAt)]], [200], 'renew', self::MAX_SMALL_BYTES);
        } catch (MailboxProviderFailure $failure) {
            if ($failure->reason === MailboxProviderFailure::NOT_FOUND) {
                return null;
            }

            throw $failure;
        }

        return $this->timestamp($answer['expirationDateTime'] ?? null) ?? $expiresAt;
    }

    /**
     * {@inheritDoc}
     */
    public function unsubscribe(MailboxSession $session, string $subscriptionId): void
    {
        $this->call($session, 'DELETE', '/subscriptions/' . rawurlencode($subscriptionId), [], [204, 404], 'unsubscribe', self::MAX_SMALL_BYTES);
    }

    /**
     * {@inheritDoc}
     */
    public function changes(MailboxSession $session, FolderRef $folder, #[SensitiveParameter] ?string $cursor, int $since, int $pageSize): ChangePage
    {
        $options = ['headers' => ['Prefer' => 'odata.maxpagesize=' . $pageSize . ', IdType="ImmutableId"']];
        // Start of the window MailKit applies itself (the unfiltered first delta, request 2026-11-29), or null.
        $window = null;

        try {
            if ($cursor === null) {
                $path = '/me/mailFolders/' . rawurlencode($folder->key) . '/messages/delta?$select=' . self::DELTA_SELECT;

                try {
                    $data = $this->call($session, 'GET', $path . '&$filter=' . rawurlencode('receivedDateTime ge ' . $this->iso($since)), $options, [200], 'delta', self::MAX_PAGE_BYTES);
                } catch (MailboxProviderFailure $failure) {
                    if ($failure->status !== 400 || $this->isSyncStateFailure($failure)) {
                        throw $failure;
                    }
                    // Graph refused the date filter of the first delta: one try without it; the window is applied
                    // here by receivedDateTime and travels with the cursor. A second refusal is an ordinary one.
                    $this->logger?->notice('Microsoft Graph refused the date filter of a first delta; retried once without it, the window is applied by MailKit.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $session->mailbox->value, 'operation' => 'delta', 'status' => $failure->status, 'graph_code' => $failure->providerCode]);
                    $data   = $this->call($session, 'GET', $path, $options, [200], 'delta', self::MAX_PAGE_BYTES);
                    $window = $since;
                }
            } else {
                [$cursor, $window] = $this->splitCursor($cursor);
                $this->assertDeltaLink($session, $folder, $cursor);
                $data = $this->call($session, 'GET', $cursor, $options, [200], 'delta', self::MAX_PAGE_BYTES, false, true);
            }
        } catch (MailboxProviderFailure $failure) {
            if ($failure->status === 410 || $this->isSyncStateFailure($failure)) {
                throw new CursorExpired();
            }
            // A well-known folder can appear later under the same name (`archive`): it keeps `not_found`, asked again on
            // every sweep (audit ZOE-M1). A deleted folder's id does not come back that way.
            if ($failure->reason === MailboxProviderFailure::NOT_FOUND && !$folder->isWellKnown() && $this->isFolderMissing($session, $folder)) {
                throw new MailboxProviderFailure('Microsoft Graph delta: the followed folder no longer exists.', MailboxProviderFailure::FOLDER_MISSING, $failure->status, null, $failure->providerCode, 'delta');
            }

            throw $failure;
        }

        $items = [];
        foreach (is_array($data['value'] ?? null) ? $data['value'] : [] as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null) || preg_match(ProviderMessageId::PATTERN, $item['id']) !== 1) {
                continue;
            }
            $id = new ProviderMessageId($item['id']);
            if (isset($item['@removed'])) {
                $items[] = new ChangeItem($id, true);

                continue;
            }
            $receivedAt = $this->date($item['receivedDateTime'] ?? null);
            if ($window !== null && $receivedAt instanceof DateTimeImmutable && $receivedAt->getTimestamp() < $window) {
                // Older than the first-sync window of an unfiltered delta: not imported.
                continue;
            }
            $hasEnvelope = isset($item['from']) || isset($item['sender']);
            $items[]     = new ChangeItem($id, false, $hasEnvelope, $this->address($item['from'] ?? null), $this->address($item['sender'] ?? null), $receivedAt);
        }
        $delta = $data['@odata.deltaLink'] ?? null;
        $next  = $data['@odata.nextLink'] ?? null;
        $link  = is_string($delta) ? $delta : (is_string($next) ? $next : null);
        if ($link === null) {
            throw new MailboxProviderFailure('Microsoft Graph delta answered without a next or delta link.', MailboxProviderFailure::REFUSED, 200);
        }
        $this->assertDeltaLink($session, $folder, $link);

        return new ChangePage($items, $window !== null ? $link . self::WINDOW_MARK . $window : $link, is_string($delta));
    }

    /**
     * {@inheritDoc}
     */
    public function folders(MailboxSession $session, FolderTreeLimits $limits): MailboxFolderTree
    {
        return $this->folderTree->read($session, $limits);
    }

    /**
     * After a delta answered 404: true only when Graph does not know the folder either **and** still knows the root
     * folder of the mailbox (2.13.0). Graph documents no error code for a deleted folder and answers the same 404 for a
     * mailbox it cannot open, so the two reads decide, not the code. Any other answer is not a proof: false.
     *
     * @throws MailboxGrantFailure the mailbox or the grant is gone, not the folder
     * @throws MailboxProviderFailure transient only: nothing is known yet
     */
    private function isFolderMissing(MailboxSession $session, FolderRef $folder): bool
    {
        return $this->folderAnswer($session, $folder->key) === 404 && $this->folderAnswer($session, self::ROOT_FOLDER) === 200;
    }

    /**
     * HTTP status of `GET /me/mailFolders/{key}?$select=id` (0 without one).
     *
     * @throws MailboxGrantFailure
     * @throws MailboxProviderFailure transient only
     */
    private function folderAnswer(MailboxSession $session, string $key): int
    {
        try {
            $this->call($session, 'GET', '/me/mailFolders/' . rawurlencode($key) . '?$select=id', ['headers' => ['Prefer' => 'IdType="ImmutableId"']], [200], 'list', self::MAX_SMALL_BYTES);
        } catch (MailboxProviderFailure $failure) {
            if ($failure->isRetryable()) {
                throw $failure;
            }

            return (int) $failure->status;
        }

        return 200;
    }

    /**
     * A 400 whose Graph code is one of a lost or invalid sync state.
     */
    private function isSyncStateFailure(MailboxProviderFailure $failure): bool
    {
        return $failure->status === 400 && in_array(strtolower((string) $failure->providerCode), self::SYNC_STATE_CODES, true);
    }

    /**
     * The Graph link of a stored cursor and the window MailKit applies to it (a cursor of an unfiltered first delta
     * ends with {@see self::WINDOW_MARK} and the window start; Graph links never carry a fragment).
     *
     * @return array{0: string, 1: int|null}
     */
    private function splitCursor(#[SensitiveParameter] string $cursor): array
    {
        if (preg_match('/^(.+)' . preg_quote(self::WINDOW_MARK, '/') . '(\d{1,12})\z/s', $cursor, $match) === 1) {
            return [$match[1], (int) $match[2]];
        }

        return [$cursor, null];
    }

    /**
     * {@inheritDoc}
     */
    public function fetch(MailboxSession $session, FolderRef $folder, ProviderMessageId $message): ?FetchedMessage
    {
        $path      = '/me/messages/' . rawurlencode($message->value);
        $oversized = false;

        try {
            $data = $this->call($session, 'GET', $path . '?$select=' . self::SELECT, ['headers' => ['Prefer' => 'outlook.body-content-type="html", IdType="ImmutableId"']], [200], 'get_message', $this->maxMessageBytes);
        } catch (MailboxProviderFailure $failure) {
            if ($failure->reason === MailboxProviderFailure::NOT_FOUND) {
                return null;
            }
            if ($failure->reason !== MailboxProviderFailure::TOO_LARGE) {
                throw $failure;
            }
            // Over limits.max_message_bytes: the envelope without body or headers, flagged oversized (as 1.9).
            $oversized = true;

            try {
                $data = $this->call($session, 'GET', $path . '?$select=' . GraphInboundProcessor::SELECT_OVERSIZED, ['headers' => ['Prefer' => 'IdType="ImmutableId"']], [200], 'get_message', self::MAX_OVERSIZED_BYTES);
            } catch (MailboxProviderFailure $envelope) {
                if ($envelope->reason !== MailboxProviderFailure::TOO_LARGE) {
                    throw $envelope;
                }
                $data = $this->call($session, 'GET', $path . '?$select=' . GraphInboundProcessor::SELECT_MINIMAL, ['headers' => ['Prefer' => 'IdType="ImmutableId"']], [200], 'get_message', self::MAX_OVERSIZED_BYTES);
            }
        }
        // The id in the answer must be the one asked for (immutable ids); anything else is not this message.
        if (($data['id'] ?? null) !== $message->value) {
            throw new MailboxProviderFailure('Microsoft Graph get_message answered for another id.', MailboxProviderFailure::REFUSED, 200);
        }
        $subject  = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', is_string($data['subject'] ?? null) ? $data['subject'] : '')), 0, GraphMessageNormalizer::MAX_SUBJECT);
        $envelope = new MessageEnvelope(
            $session->mailbox,
            $folder,
            $message,
            $this->address($data['from'] ?? null),
            $this->address($data['sender'] ?? null),
            GraphMessageNormalizer::listIdOf($data),
            $subject,
            $this->date($data['receivedDateTime'] ?? null),
            true,
        );

        return new FetchedMessage($message, $folder, $envelope, $data, $oversized);
    }

    /**
     * {@inheritDoc}
     */
    public function stillExists(MailboxSession $session, ProviderMessageId $message): bool
    {
        try {
            $data = $this->call($session, 'GET', '/me/messages/' . rawurlencode($message->value) . '?$select=id,parentFolderId', ['headers' => ['Prefer' => 'IdType="ImmutableId"']], [200], 'get_message', self::MAX_SMALL_BYTES);
        } catch (MailboxProviderFailure $failure) {
            if ($failure->reason === MailboxProviderFailure::NOT_FOUND) {
                return false;
            }
            if ($failure->isRetryable()) {
                throw $failure;
            }
            // Audit ZAT-R1: an unexpected refusal (another 403 / 400) must not stop the folder. "Moved out" is the safe
            // answer: the host never deletes on it.
            $this->logger?->warning('Microsoft Graph refused the existence check of a removed message; reported as moved out.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $session->mailbox->value, 'status' => $failure->status]);

            return true;
        }

        return ($data['id'] ?? null) === $message->value;
    }

    /**
     * {@inheritDoc}
     */
    public function attachments(MailboxSession $session, FetchedMessage $message): array
    {
        if ($message->oversized || !GraphMessageNormalizer::mayHaveAttachments($message->data)) {
            return [];
        }
        $path = '/me/messages/' . rawurlencode($message->id->value) . '/attachments';

        try {
            $list = $this->call($session, 'GET', $path . '?$select=id,name,contentType,size,isInline', ['headers' => ['Prefer' => 'IdType="ImmutableId"']], [200], 'list', self::MAX_PAGE_BYTES);
        } catch (MailboxProviderFailure $failure) {
            if ($failure->isRetryable() || ($message->data['hasAttachments'] ?? false) === true) {
                throw $failure;
            }
            // Asked only because the body refers to inline images: a definite refusal never keeps the message back.
            $this->logger?->warning('Microsoft Graph refused the attachment list of a message with inline images; the message is delivered without them.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $session->mailbox->value, 'operation' => 'list', 'status' => $failure->status, 'code' => $failure->providerCode]);

            return [];
        }
        $refs    = [];
        $lookups = 0;
        $refused = false;
        foreach (array_slice(is_array($list['value'] ?? null) ? array_values($list['value']) : [], 0, self::MAX_ATTACHMENT_REFS) as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null) || preg_match(ProviderAttachmentId::PATTERN, $item['id']) !== 1) {
                continue;
            }
            $kind = match ($item['@odata.type'] ?? null) {
                '#microsoft.graph.fileAttachment'      => AttachmentKind::File,
                '#microsoft.graph.itemAttachment'      => AttachmentKind::Item,
                '#microsoft.graph.referenceAttachment' => AttachmentKind::Reference,
                default                                => null,
            };
            if ($kind === null) {
                continue;
            }
            $inline      = is_bool($item['isInline'] ?? null) && $item['isInline'];
            $contentId   = null;
            $unavailable = null;
            if ($inline && $kind === AttachmentKind::File && $lookups < self::MAX_INLINE_LOOKUPS) {
                ++$lookups;

                try {
                    $contentId = GraphInboundProcessor::contentIdOf($this->call($session, 'GET', $path . '/' . rawurlencode($item['id']) . '?$select=' . GraphInboundProcessor::SELECT_CONTENT_ID, ['headers' => ['Prefer' => 'IdType="ImmutableId"']], [200], 'get_attachment', self::MAX_SMALL_BYTES));
                } catch (MailboxProviderFailure $failure) {
                    // The Content-ID is optional: a refusal never keeps the message from the sink. Transient failures are
                    // retried and grant failures (401, 403 of a withdrawn consent or scope) pause the mailbox, as always.
                    if ($failure->isRetryable()) {
                        throw $failure;
                    }
                    // 404 and 410 say the attachment itself is gone (2.17.0: unavailable, reported by the engine); any
                    // other refusal is about the lookup only, so the attachment stays downloadable.
                    $unavailable = $failure->status === 400 ? null : AttachmentUnavailableReason::fromFailure($failure);
                    if (!$unavailable instanceof AttachmentUnavailableReason && !$refused) {
                        $refused = true;
                        $this->logger?->warning('Microsoft Graph refused the Content-ID lookup of an inline attachment; the message is delivered without it.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $session->mailbox->value, 'operation' => 'get_attachment', 'status' => $failure->status, 'code' => $failure->providerCode]);
                    }
                }
            }
            $refs[] = new AttachmentRef(
                new ProviderAttachmentId($item['id']),
                $kind,
                AttachmentFilename::neutralise(is_string($item['name'] ?? null) ? $item['name'] : null),
                $this->contentType($item['contentType'] ?? null),
                is_numeric($item['size'] ?? null) && (int) $item['size'] > 0 ? (int) $item['size'] : 0,
                $inline,
                $contentId,
                $unavailable,
            );
        }

        return $refs;
    }

    /**
     * {@inheritDoc}
     */
    public function normalize(MailboxSession $session, FetchedMessage $message, array $attachments, MessageOrigin $origin): SyncedMessage
    {
        $address     = $session->address ?? '';
        $normalized  = $this->normalizer->normalize($session->mailbox->value, $address, $message->data, [], false, $message->oversized);
        $from        = $this->fromInbound($normalized->from);
        $fromMailbox = $from instanceof MailAddress && $address !== '' && strtolower($from->email) === $address;
        $text        = $normalized->text;

        return new SyncedMessage(
            mailbox: $session->mailbox,
            provider: MailboxProvider::Graph,
            folder: $message->folder,
            id: $message->id,
            providerThreadId: $normalized->conversationId,
            threadKey: ThreadKey::for(MailboxProvider::Graph, $normalized->conversationId, $normalized->references, $normalized->inReplyTo, $normalized->internetMessageId, $message->id),
            internetMessageId: $normalized->internetMessageId,
            inReplyTo: $normalized->inReplyTo,
            references: $normalized->references,
            from: $from,
            sender: $this->fromInbound($normalized->sender),
            replyTo: $this->list($normalized->replyTo),
            to: $this->list($normalized->to),
            cc: $this->list($normalized->cc),
            bcc: $fromMailbox ? $this->recipients($message->data['bccRecipients'] ?? null) : [],
            subject: $normalized->subject,
            snippet: mb_substr(trim((string) preg_replace('/\s+/u', ' ', mb_substr($text, 0, 4 * SyncedMessage::MAX_SNIPPET))), 0, SyncedMessage::MAX_SNIPPET),
            text: $text,
            html: $normalized->html,
            remoteImagesBlocked: $normalized->html !== null ? MailHtmlSanitizer::blockedImages($normalized->html) : 0,
            receivedAt: $normalized->receivedAt,
            sentAt: $this->date($message->data['sentDateTime'] ?? null),
            fromMailbox: $fromMailbox,
            listId: $normalized->listId,
            attachments: $attachments,
            authentication: $normalized->authentication,
            oversized: $message->oversized,
            origin: $origin,
            // 2.15.1: Graph bounds a message only by limits.max_message_bytes (the full read went past it).
            boundReason: $message->oversized ? BoundReason::SizeTooLarge : null,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function open(MailboxSession $session, ProviderMessageId $message, ProviderAttachmentId $attachment, int $maxBytes): FetchedAttachment
    {
        $path = '/me/messages/' . rawurlencode($message->value) . '/attachments/' . rawurlencode($attachment->value);
        // A 403 on one attachment ends this read only; it never pauses the mailbox (audit ZAT-I4).
        $meta = $this->call($session, 'GET', $path . '?$select=id,name,contentType,size,isInline', ['headers' => ['Prefer' => 'IdType="ImmutableId"']], [200], 'get_attachment', self::MAX_SMALL_BYTES, true);
        if (($meta['@odata.type'] ?? null) !== '#microsoft.graph.fileAttachment') {
            throw new MailboxProviderFailure('Microsoft Graph attachment is not a file; it cannot be downloaded.', MailboxProviderFailure::NOT_DOWNLOADABLE, 200);
        }
        if (is_numeric($meta['size'] ?? null) && (int) $meta['size'] > $maxBytes) {
            throw new MailboxProviderFailure('Microsoft Graph attachment exceeds the requested size limit.', MailboxProviderFailure::TOO_LARGE, 200);
        }
        $stream = fopen('php://temp/maxmemory:262144', 'w+');
        assert(is_resource($stream));

        try {
            $size = $this->download($session, $path . '/$value', $stream, $maxBytes);
            rewind($stream);
            $detected = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer((string) fread($stream, self::SNIFF_BYTES));
            rewind($stream);
        } catch (MailboxProviderFailure|MailboxGrantFailure $failure) {
            fclose($stream);

            throw $failure;
        }
        $detected = preg_match('#^[a-z0-9][a-z0-9!\#$&^_.+-]{0,63}/[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}\z#', $detected) === 1 ? $detected : 'application/octet-stream';
        $name     = AttachmentFilename::neutralise(is_string($meta['name'] ?? null) ? $meta['name'] : null);

        return new FetchedAttachment($stream, $size, $detected, InboundFileTypes::safeFilename($name, $detected));
    }

    /**
     * {@inheritDoc}
     */
    public function createDraft(MailboxSession $session, OutgoingMailboxMail $mail, string $messageId, ?OutgoingExtras $extras = null): DraftRef
    {
        $prefer = ['Prefer' => 'IdType="ImmutableId"'];
        if (!$mail->inResponseTo instanceof ProviderMessageId) {
            $answer = $this->call($session, 'POST', '/me/messages', [
                'headers' => ['Content-Type' => 'text/plain'] + $prefer,
                'body'    => base64_encode($this->mime($session, $mail, $messageId, $extras)),
            ], [201], 'create_draft', $this->maxMessageBytes);
        } else {
            $action = match ($mail->kind) {
                OutgoingKind::Reply    => 'createReply',
                OutgoingKind::ReplyAll => 'createReplyAll',
                default                => 'createForward',
            };
            // The draft carries the original's quoted body (and, for a forward, its attachments' metadata). Custom
            // internet message headers can only be set when the item is created (2.11.0, writer header; only with
            // send.on_behalf_header_on_replies, audit ZFX-M1: Graph may refuse it, which fails the send for good).
            $header = $extras?->replyHeader === true ? $extras->header() : null;
            $answer = $this->call($session, 'POST', '/me/messages/' . rawurlencode($mail->inResponseTo->value) . '/' . $action, [
                'headers' => ['Content-Type' => 'application/json'] + $prefer,
                'body'    => $header !== null ? json_encode(['message' => ['internetMessageHeaders' => [$header]]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : '{}',
            ], [201], 'create_draft', $this->maxMessageBytes);
        }
        $id = is_string($answer['id'] ?? null) ? $answer['id'] : '';
        if (preg_match(ProviderMessageId::PATTERN, $id) !== 1) {
            throw new MailboxProviderFailure('Microsoft Graph create_draft returned no usable id.', MailboxProviderFailure::REFUSED, 201);
        }
        $internetId = is_string($answer['internetMessageId'] ?? null) ? trim($answer['internetMessageId'], '<> ') : '';
        $thread     = is_string($answer['conversationId'] ?? null) && preg_match(ProviderMessageId::PATTERN, $answer['conversationId']) === 1 ? $answer['conversationId'] : null;

        return new DraftRef(new ProviderMessageId($id), preg_match('/^[^<>\s]{1,500}\z/', $internetId) === 1 ? $internetId : '', $thread);
    }

    /**
     * {@inheritDoc}
     */
    public function updateDraft(MailboxSession $session, DraftRef $draft, OutgoingMailboxMail $mail, ?OutgoingExtras $extras = null): void
    {
        if ($mail->kind === OutgoingKind::New) {
            // The MIME draft carries To, Cc, subject and bodies; MIME never carries Bcc.
            if ($mail->bcc !== []) {
                $this->call($session, 'PATCH', '/me/messages/' . rawurlencode($draft->id->value), ['headers' => ['Prefer' => 'IdType="ImmutableId"'], 'json' => ['bccRecipients' => $this->recipientsJson($mail->bcc)]], [200], 'update_draft', $this->maxMessageBytes);
            }

            return;
        }
        // Q-MB-7: the host's recipients and body win over the ones Outlook put on the draft (its quote included).
        $patch = [
            'toRecipients'  => $this->recipientsJson($mail->to),
            'ccRecipients'  => $this->recipientsJson($mail->cc),
            'bccRecipients' => $this->recipientsJson($mail->bcc),
            'body'          => $mail->html !== null ? ['contentType' => 'html', 'content' => $extras->html ?? $this->outgoing->sanitize($mail->html)] : ['contentType' => 'text', 'content' => $mail->text],
        ];
        if ($mail->subject !== null) {
            $patch['subject'] = $mail->subject;
        }
        $this->call($session, 'PATCH', '/me/messages/' . rawurlencode($draft->id->value), ['headers' => ['Prefer' => 'IdType="ImmutableId"'], 'json' => $patch], [200], 'update_draft', $this->maxMessageBytes);
    }

    /**
     * {@inheritDoc}
     */
    public function addAttachment(MailboxSession $session, DraftRef $draft, OutgoingAttachment $attachment, Closure $progress): void
    {
        $path   = '/me/messages/' . rawurlencode($draft->id->value) . '/attachments';
        $item   = ['name' => $attachment->filename, 'contentType' => $attachment->contentType, 'isInline' => $attachment->inline] + ($attachment->contentId !== null ? ['contentId' => $attachment->contentId] : []);
        $handle = $attachment->open();

        try {
            if ($attachment->size < GraphMailSender::LARGE_ATTACHMENT_BYTES) {
                $this->call($session, 'POST', $path, ['json' => ['@odata.type' => '#microsoft.graph.fileAttachment', 'contentBytes' => base64_encode($this->read($handle, $attachment->size))] + $item], [201], 'upload', self::MAX_SMALL_BYTES, true);
                $progress();

                return;
            }
            $this->upload($session, $path, $attachment, $item, $handle, $progress);
        } finally {
            $attachment->close($handle);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function sendDraft(MailboxSession $session, ProviderMessageId $draft): void
    {
        // One request only (audit ZAV-L1): a 401 is not retried here, so the sender renews its claim before the retry.
        try {
            $this->api->call(new DelegatedGraphCredential($session), 'POST', '/me/messages/' . rawurlencode($draft->value) . '/send', ['headers' => ['Prefer' => 'IdType="ImmutableId"'], 'body' => ''], [202], 'send', self::MAX_SMALL_BYTES, false);
        } catch (GraphException $failure) {
            if ($failure->status === 401) {
                throw new SubmitTokenRejected();
            }

            throw self::failure($failure, 'send');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function draftState(MailboxSession $session, ProviderMessageId $draft): DraftState
    {
        try {
            $data = $this->call($session, 'GET', '/me/messages/' . rawurlencode($draft->value) . '?$select=id,isDraft', ['headers' => ['Prefer' => 'IdType="ImmutableId"']], [200], 'get_message', self::MAX_SMALL_BYTES, true);
        } catch (MailboxProviderFailure $failure) {
            return $failure->reason === MailboxProviderFailure::NOT_FOUND ? DraftState::Gone : DraftState::Unreadable;
        }
        if (($data['id'] ?? null) !== $draft->value || !is_bool($data['isDraft'] ?? null)) {
            return DraftState::Unreadable;
        }

        return $data['isDraft'] ? DraftState::Draft : DraftState::Sent;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteDraft(MailboxSession $session, ProviderMessageId $draft): void
    {
        $this->call($session, 'DELETE', '/me/messages/' . rawurlencode($draft->value), [], [204, 404], 'delete_draft', self::MAX_SMALL_BYTES, true);
    }

    /**
     * The MIME of a new message from the mailbox's own address (the 1.8 rules: Symfony Mime builds every header from
     * validated values; Bcc is never in the MIME).
     */
    private function mime(MailboxSession $session, OutgoingMailboxMail $mail, string $messageId, ?OutgoingExtras $extras): string
    {
        try {
            $email = (new Email())->from(new Address((string) $session->address))->subject((string) $mail->subject)->text($mail->text);
            foreach ($mail->to as $recipient) {
                $email->addTo(new Address($recipient->email, $recipient->name ?? ''));
            }
            foreach ($mail->cc as $recipient) {
                $email->addCc(new Address($recipient->email, $recipient->name ?? ''));
            }
            if ($mail->html !== null) {
                $email->html($extras->html ?? $this->outgoing->sanitize($mail->html));
            }
            $email->getHeaders()->addIdHeader('Message-ID', $messageId);
            if ($extras?->header() !== null) {
                $email->getHeaders()->addTextHeader((string) $extras->headerName, (string) $extras->headerValue);
            }
            if ($mail->to === [] && $mail->cc === []) {
                // Bcc-only: Mime renders no message without a To, Cc or Bcc header; toString() strips the Bcc again.
                $email->addBcc(new Address($mail->bcc[0]->email));
            }
            $mime = $email->toString();
        } catch (MimeException) {
            throw new MailboxProviderFailure('The message could not be rendered as MIME (invalid address).', MailboxProviderFailure::REFUSED);
        }
        if (strlen($mime) > GraphMailSender::MAX_MIME_BYTES) {
            throw new MailboxProviderFailure('The message bodies are too large for one Microsoft Graph draft.', MailboxProviderFailure::TOO_LARGE);
        }

        return $mime;
    }

    /**
     * An upload session (URL checked against the upload host allow-list, never given the token) fed in chunks read
     * from the stream; cancelled on any failure.
     *
     * @param array<string, mixed> $item
     * @param resource $handle
     * @param Closure(): void $progress
     */
    private function upload(MailboxSession $session, string $path, OutgoingAttachment $attachment, array $item, mixed $handle, Closure $progress): void
    {
        $answer     = $this->call($session, 'POST', $path . '/createUploadSession', ['json' => ['AttachmentItem' => ['attachmentType' => 'file', 'size' => $attachment->size] + $item]], [201], 'upload', self::MAX_SMALL_BYTES, true);
        $url        = is_string($answer['uploadUrl'] ?? null) ? $answer['uploadUrl'] : '';
        $credential = new DelegatedGraphCredential($session);

        try {
            $this->api->assertUploadUrl($url);
        } catch (GraphException $failure) {
            throw self::failure($failure, 'upload', true);
        }

        try {
            $offset = 0;
            $status = 0;
            while ($offset < $attachment->size) {
                $chunk  = $this->read($handle, min(GraphMailSender::CHUNK_BYTES, $attachment->size - $offset));
                $status = $this->api->uploadChunk($credential, $url, $chunk, $offset, $attachment->size);
                $offset += strlen($chunk);
                $progress();
                if ($status === 201 && $offset < $attachment->size) {
                    throw new MailboxProviderFailure('Microsoft Graph attachment upload ended before the last chunk.', MailboxProviderFailure::REFUSED, 201);
                }
            }
            if ($status !== 201) {
                throw new MailboxProviderFailure('Microsoft Graph attachment upload did not complete.', MailboxProviderFailure::REFUSED, $status);
            }
        } catch (GraphException $failure) {
            $this->api->cancelUpload($credential, $url);

            throw self::failure($failure, 'upload', true);
        } catch (Throwable $failure) {
            $this->api->cancelUpload($credential, $url);

            throw $failure;
        }
    }

    /**
     * Reads exactly `$length` bytes (a shorter stream is refused: the declared size was wrong).
     *
     * @param resource $handle
     */
    private function read(mixed $handle, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $part = fread($handle, max(1, $length - strlen($data)));
            if ($part === false || $part === '') {
                throw new MailboxProviderFailure('An attachment is shorter than its declared size.', MailboxProviderFailure::REFUSED);
            }
            $data .= $part;
        }

        return $data;
    }

    /**
     * @param list<MailAddress> $recipients
     *
     * @return list<array{emailAddress: array{address: string, name?: string}}>
     */
    private function recipientsJson(array $recipients): array
    {
        $list = [];
        foreach ($recipients as $recipient) {
            $list[] = ['emailAddress' => ['address' => $recipient->email] + ($recipient->name !== null ? ['name' => $recipient->name] : [])];
        }

        return $list;
    }

    /**
     * A Graph call with the session's token, its failure mapped (design section 13).
     *
     * @param array<string, mixed> $options
     * @param list<int> $expected
     * @param string $operation label of {@see ProviderCall::OPERATIONS}
     * @param bool $subscription a 403 is not a grant failure (a personal account without subscriptions stays
     *                           sweep-only, Q-MB-21; one attachment refused, ZAT-I4)
     * @param bool $absolute `$path` is an absolute link returned by Graph
     *
     * @return array<mixed>
     */
    private function call(MailboxSession $session, string $method, #[SensitiveParameter] string $path, #[SensitiveParameter] array $options, array $expected, string $operation, int $maxBytes, bool $subscription = false, bool $absolute = false): array
    {
        $credential = new DelegatedGraphCredential($session);

        try {
            return $absolute
                ? $this->api->callUrl($credential, $method, $path, $options, $expected, $operation, $maxBytes)
                : $this->api->call($credential, $method, $path, $options, $expected, $operation, $maxBytes);
        } catch (GraphException $failure) {
            throw self::failure($failure, $operation, $subscription);
        }
    }

    /**
     * Streams a 2xx body into a sink (attachment `$value`), failure mapped.
     *
     * @param resource $sink
     */
    private function download(MailboxSession $session, string $path, mixed $sink, int $maxBytes): int
    {
        try {
            return $this->api->download(new DelegatedGraphCredential($session), $path, $sink, $maxBytes, 'get_attachment');
        } catch (GraphException $failure) {
            throw self::failure($failure, 'get_attachment', true);
        }
    }

    /**
     * Grant failure (pause) or provider failure of a Graph error (design section 13).
     */
    public static function failure(GraphException $failure, string $operation, bool $subscription = false): MailboxGrantFailure|MailboxProviderFailure
    {
        $status = $failure->status;
        $code   = $failure->graphCode;
        // Only grant, consent, scope and account errors pause (design section 13, audit ZAT-I4): another 403 (an item
        // or attachment refused, a refused subscription) ends that call only.
        $reason = match (true) {
            $status === 401                                                                       => GrantFailureReason::Revoked,
            $status === 403 && !$subscription && in_array($code, self::SCOPE_MISSING_CODES, true) => GrantFailureReason::ScopeMissing,
            $status === 403 && !$subscription && in_array($code, self::CONSENT_CODES, true)       => GrantFailureReason::ConsentMissing,
            $status === 404 && in_array($code, self::MAILBOX_NOT_FOUND_CODES, true)               => GrantFailureReason::MailboxNotFound,
            default                                                                               => null,
        };
        if ($reason !== null) {
            return new MailboxGrantFailure($reason, 'Microsoft Graph ' . $operation . ' refused the mailbox grant (HTTP ' . (int) $status . ($code !== null ? ', ' . $code : '') . ').');
        }
        $kind = match (true) {
            $failure->isRetryable()                               => MailboxProviderFailure::TRANSIENT,
            $failure->reason === GraphException::REASON_TOO_LARGE => MailboxProviderFailure::TOO_LARGE,
            $status === 404                                       => MailboxProviderFailure::NOT_FOUND,
            default                                               => MailboxProviderFailure::REFUSED,
        };

        return new MailboxProviderFailure($failure->getMessage(), $kind, $status, $failure->retryAfter, $code, $operation);
    }

    /**
     * A delta / next link is followed only when {@see GraphMailboxLinks} finds it is a mail-folder message delta of this
     * mailbox. The folder segment should be the cursor's folder (audit ZAT-I3): its key, or the provider id Graph names
     * it by (read once per operation with `GET /me/mailFolders/{key}?$select=id`); another form is logged and accepted
     * (audit ZAT-R1).
     */
    private function assertDeltaLink(MailboxSession $session, FolderRef $folder, #[SensitiveParameter] string $url): void
    {
        $segment = $this->links->folderOf($session, $url, GraphMailboxLinks::MESSAGES_DELTA, 'delta');
        if ($segment !== strtolower($folder->key) && $segment !== strtolower($this->folderId($session, $folder))) {
            // Audit ZAT-R1: the pinned host and the mailbox check above are the security boundary; an unrecognised
            // folder form (another id spelling) is logged and accepted instead of stopping the folder for good.
            $this->logger?->warning('Microsoft Graph delta link names the folder in a form MailKit does not recognise; followed.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $session->mailbox->value]);
        }
    }

    /**
     * Provider id of a followed folder (`GET /me/mailFolders/{key}?$select=id`), memoised on the operation's session.
     */
    private function folderId(MailboxSession $session, FolderRef $folder): string
    {
        $known = $session->folderId($folder->key);
        if ($known !== null) {
            return $known;
        }
        // The same id form as the delta request (immutable ids).
        try {
            $data = $this->call($session, 'GET', '/me/mailFolders/' . rawurlencode($folder->key) . '?$select=id', ['headers' => ['Prefer' => 'IdType="ImmutableId"']], [200], 'list', self::MAX_SMALL_BYTES);
        } catch (MailboxProviderFailure $failure) {
            if ($failure->isRetryable()) {
                throw $failure;
            }
            $data = [];
        }
        $id = is_string($data['id'] ?? null) && preg_match(FolderRef::PATTERN, $data['id']) === 1 ? $data['id'] : '';
        $session->rememberFolderId($folder->key, $id);

        return $id;
    }

    /**
     * @return list<MailAddress>
     */
    private function recipients(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? array_slice($list, 0, 500) : [] as $recipient) {
            $address = $this->address($recipient);
            if ($address instanceof MailAddress) {
                $out[] = $address;
            }
        }

        return $out;
    }

    /**
     * A Graph `recipient` as a MailAddress (address lower-cased and stripped like 1.9, display name cleaned), or null.
     */
    private function address(mixed $recipient): ?MailAddress
    {
        $email = is_array($recipient) && is_array($recipient['emailAddress'] ?? null) ? $recipient['emailAddress'] : null;
        if ($email === null || !is_string($email['address'] ?? null) || !str_contains($email['address'], '@')) {
            return null;
        }

        return $this->fromInbound(new InboundAddress($email['address'], is_string($email['name'] ?? null) ? $email['name'] : null, ''));
    }

    private function fromInbound(?InboundAddress $address): ?MailAddress
    {
        return $address instanceof InboundAddress && str_contains($address->address, '@') ? new MailAddress($address->address, $address->name) : null;
    }

    /**
     * @param list<InboundAddress> $addresses
     *
     * @return list<MailAddress>
     */
    private function list(array $addresses): array
    {
        $out = [];
        foreach ($addresses as $address) {
            $mail = $this->fromInbound($address);
            if ($mail instanceof MailAddress) {
                $out[] = $mail;
            }
        }

        return $out;
    }

    private function contentType(mixed $value): string
    {
        $type = strtolower(trim(is_string($value) ? $value : ''));

        return preg_match('#^[a-z0-9][a-z0-9!\#$&^_.+-]{0,63}/[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}\z#', $type) === 1 ? $type : 'application/octet-stream';
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '' || strlen($value) > 64) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
    }

    private function timestamp(mixed $value): ?int
    {
        return $this->date($value)?->getTimestamp();
    }

    private function iso(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
