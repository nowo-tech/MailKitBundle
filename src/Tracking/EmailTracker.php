<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tracking;

use Closure;
use InvalidArgumentException;
use Nowo\MailKitBundle\Concurrency\StorageConflicts;
use Nowo\MailKitBundle\Mailer\MailHeaders;
use Nowo\MailKitBundle\Tracking\Store\TrackingStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Throwable;

use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function fnmatch;
use function html_entity_decode;
use function htmlspecialchars;
use function is_resource;
use function is_string;
use function mb_strlen;
use function parse_url;
use function preg_match;
use function preg_match_all;
use function preg_replace_callback;
use function rewind;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stream_get_contents;
use function stream_get_meta_data;
use function strlen;
use function strtolower;
use function strtr;
use function trim;

use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const FNM_CASEFOLD;
use const PHP_URL_HOST;

/**
 * Prepares the tracked copy of an outgoing e-mail (1.10), called by the runtime transport right before delivery (in
 * the Messenger worker for queued mail). The caller's message is never changed: the tracked copy is a clone, and the
 * transport strips the internal headers from the copy it delivers only (audit NU-H1). A Messenger retry therefore
 * re-sends the original with its headers intact (`X-Mail-Kit-No-Track`, template, tag, redaction values), is decided
 * again from scratch and, when tracked, gets a new send id (the failed attempt's send was discarded).
 *
 * In order — any "no" sends the original untouched and stores nothing:
 *
 * 1. an {@see Email} with an HTML body (templated e-mails are rendered first) of at most `tracking.max_html_bytes`,
 *    exactly one envelope recipient, no `X-Mail-Kit-No-Track` header, no pixel of this application already;
 * 2. its template id (`X-Mail-Kit-Template`, else the tag) does not match {@see self::SECURITY_TEMPLATES} (always) or
 *    `tracking.extra_never_track_templates`, and it
 *    declares no redaction values while `tracking.skip_redacted` is on (one-time links and codes);
 * 3. the host {@see EmailTrackingPolicyInterface} answers {@see TrackingDecision::track()} (an exception = no);
 * 4. the pixel signer is available (a bad secret = no, logged as critical) and the send row is stored (a store
 *    failure = no).
 *
 * Then each absolute http(s) link that is not credential-bearing ({@see CredentialLinkDetector}), not this
 * application's pixel and allowed by the {@see TrackableLinkFilterInterface} goes through the
 * {@see EmailLinkRewriterInterface}; the text part gets the same tracking URLs; the pixel is added. Stateless (FrankenPHP
 * worker mode): everything lives in the call.
 */
final readonly class EmailTracker
{
    /** Most URLs of one synced message looked up as tracked links (2.11.0). */
    public const MAX_LINK_CANDIDATES = 500;

    /** Characters dropped from the end of a link candidate when it is also looked up without them (2.11.1, audit ZGA-I5). */
    private const TRAILING_PUNCTUATION = '.,;:!?)]}';

    /** Longest tracking URL accepted from the rewriter. */
    public const MAX_URL = 2048;

    /**
     * Template id patterns (`fnmatch`, case-insensitive) that are never tracked, whatever the configuration or the
     * policy says (audit NU-M2): security e-mails. `tracking.extra_never_track_templates` adds to them.
     */
    public const SECURITY_TEMPLATES = ['*password*', '*reset*', '*magic*', '*login*', '*sign_in*', '*signin*', '*one_time*', '*otp*', '*code*', '*verif*', '*confirm*', '*security*', '*new_device*', '*email_change*', '*invitation*', '*invite*', '*2fa*', '*mfa*', '*token*'];

    /**
     * @param string $pixelBase absolute URL prefix of the pixel: `tracking.public_base_url` (checked when first used, so
     *                          it may come from an env variable) followed by `$pathPrefix`
     * @param Closure(): TrackingTokenSigner|TrackingTokenSigner $signer the signer, or a factory of it (built lazily so
     *                                                                   a bad secret leaves mail untracked, not undelivered)
     * @param list<string> $neverTrackTemplates extra `fnmatch` patterns (case-insensitive) of template ids never
     *                                          tracked, on top of {@see self::SECURITY_TEMPLATES}
     * @param bool $skipRedacted never track an e-mail that declares redaction values
     * @param list<string> $essentialPatterns case-insensitive substrings of the URL or label of essential links
     * @param int $maxHtmlBytes larger HTML bodies are sent untracked
     * @param BodyRendererInterface|null $renderer renders a templated e-mail before it is tracked (`twig.mime_body_renderer`)
     * @param string $pathPrefix `tracking.path_prefix`, appended to the validated base
     */
    public function __construct(
        private EmailTrackingPolicyInterface $policy,
        private EmailLinkRewriterInterface $rewriter,
        private TrackableLinkFilterInterface $filter,
        private CredentialLinkDetector $credentials,
        private TrackingTokenSigner|Closure $signer,
        private TrackingStore $store,
        private HtmlLinkTracker $html,
        private string $pixelBase,
        private array $neverTrackTemplates = [],
        private bool $skipRedacted = true,
        private array $essentialPatterns = [],
        private int $maxHtmlBytes = 2_097_152,
        private ?BodyRendererInterface $renderer = null,
        private ?LoggerInterface $logger = null,
        private string $pathPrefix = '',
    ) {
    }

    /**
     * The tracked copy to deliver, or null to deliver the original. Throws only a storage lock conflict (deadlock, lock
     * wait timeout, serialization failure) of the tracking store, the tracking policy or the link rewriter (1.13,
     * REQ-RUNTIME-003 rule 8): nothing was sent yet, so the caller's unit or Messenger can replay the send.
     *
     * @param string|null $logId sent-mail log row id of a queued message
     */
    public function track(Message $message, ?Envelope $envelope = null, ?string $logId = null): ?TrackedEmail
    {
        try {
            return $this->prepare($message, $envelope, $logId);
        } catch (InvalidArgumentException $exception) {
            // Fail closed: a bad tracking.public_base_url never yields a pixel or a link; the mail goes out untracked.
            $this->logger?->critical('Mail tracking disabled: ' . $exception->getMessage(), ['bundle' => 'NowoMailKitBundle']);

            return null;
        } catch (Throwable $exception) {
            if (StorageConflicts::isConflict($exception)) {
                throw $exception;
            }
            $this->logger?->warning('Mail tracking skipped: the e-mail is sent untracked.', ['bundle' => 'NowoMailKitBundle', 'error' => $exception::class]);

            return null;
        }
    }

    /**
     * Tracks the bodies of a delegated-mailbox message (2.11.0, `MailboxSender`): the same rules, rewriter, filter,
     * credential detection, pixel and store as {@see track()}, for HTML the sender already sanitised. The send id is
     * derived from `$context` (mailbox id and idempotency key), so every attempt of one key stores one row at most.
     * Null when nothing is tracked: a never-track template, HTML over `tracking.max_html_bytes` or already holding this
     * application's pixel, a "no" of `$decide` (an exception counts as "no"; a row an earlier attempt stored is then
     * removed), a bad base URL or signer, or a store failure. Throws only a storage lock conflict (nothing was sent yet).
     *
     * @param Closure(): TrackingDecision $decide asks the host policy (called only when the template may be tracked)
     *
     * @internal
     */
    public function trackHtml(string $context, ?string $template, Closure $decide, string $html, ?string $text): ?TrackedBody
    {
        try {
            return $this->prepareHtml($context, $template, $decide, $html, $text);
        } catch (InvalidArgumentException $exception) {
            $this->logger?->critical('Mail tracking disabled: ' . $exception->getMessage(), ['bundle' => 'NowoMailKitBundle']);

            return null;
        } catch (Throwable $exception) {
            if (StorageConflicts::isConflict($exception)) {
                throw $exception;
            }
            $this->logger?->warning('Mail tracking skipped: the e-mail is sent untracked.', ['bundle' => 'NowoMailKitBundle', 'error' => $exception::class]);

            return null;
        }
    }

    /**
     * The tracking send id of a delegated-mailbox send when its row exists (2.11.0: the receipt of a replayed key),
     * else null. Never throws.
     *
     * @internal
     */
    public function trackedSendId(string $context): ?string
    {
        try {
            $signer = $this->signer instanceof Closure ? ($this->signer)() : $this->signer;
            // Audit ZFX-L3: a row an attempt stored under a secret that was rotated since is found too.
            foreach ($signer->sendIdsFor($context) as $sendId) {
                if ($this->store->find($sendId) instanceof OpenStats) {
                    return $sendId;
                }
            }
        } catch (Throwable) {
        }

        return null;
    }

    /**
     * Forgets the tracking row of a delegated-mailbox send that will never be sent (2.11.0, audit ZFX-L1: the key
     * failed for good), under every configured secret. Never throws (a failure is logged by the store).
     *
     * @internal
     */
    public function forgetMailboxSend(string $context): void
    {
        try {
            $signer = $this->signer instanceof Closure ? ($this->signer)() : $this->signer;
            foreach ($signer->sendIdsFor($context) as $sendId) {
                $this->store->discard($sendId);
            }
        } catch (Throwable $exception) {
            $this->logger?->warning('Mail tracking row of a failed mailbox send not removed; the tracking purge removes it.', ['bundle' => 'NowoMailKitBundle', 'error' => $exception::class]);
        }
    }

    /**
     * The distinct absolute http(s) URLs of a message (2.11.0, audit ZFX-V-M1: the candidates whose tracked links are
     * looked up), from its HTML (entities decoded) and its text; at most {@see self::MAX_LINK_CANDIDATES}, the first ones
     * of the message (a longer message keeps the tracked links found after them). 2.11.1 (audit ZGA-I5): a URL that ends
     * with sentence punctuation (`.`, `,`, `;`, `:`, `!`, `?`, closing brackets) is also looked up without it, so
     * "see https://app/s/TOKEN." in a text body is restored.
     *
     * @return list<string>
     *
     * @internal
     */
    public function linkCandidates(?string $html, string $text): array
    {
        preg_match_all('~https?://[^\s<>"\'`]+~i', html_entity_decode((string) $html, ENT_QUOTES | ENT_HTML5, 'UTF-8') . ' ' . $text, $matches);
        $urls = [];
        foreach ($matches[0] as $url) {
            $urls[] = $url;
            $urls[] = rtrim($url, self::TRAILING_PUNCTUATION);
        }

        return array_slice(array_values(array_unique($urls)), 0, self::MAX_LINK_CANDIDATES);
    }

    /**
     * Removes this application's tracking from a synced message (2.11.0, audit ZFX-M2 / V-M1: any message of a delegated
     * mailbox, e.g. its sent copy or a reply quoting it), so the team reading it never counts as the recipient: this
     * application's pixel is dropped wherever it is referenced ({@see OwnPixelStripper}, 2.11.1: quoted or unquoted,
     * `srcset`, `<picture><source>`, `data-*` attributes such as the blocked `data-mail-kit-remote-src`, CSS backgrounds,
     * proxy-wrapped URLs, any attribute of an image element; a linear scan that fails closed), and the tracked links of
     * `$links` get their original URL back in `href` attributes (quoted or not) and in the text. A link it cannot parse
     * is kept as it is.
     *
     * @param array<string, string> $links tracked URL => original URL
     *
     * @return array{html: string|null, text: string}
     *
     * @internal
     */
    public function untrack(?string $html, string $text, array $links): array
    {
        try {
            $base = strtolower($this->resolvedBase());
        } catch (InvalidArgumentException) {
            $base = null;
        }
        if ($html !== null) {
            // 2.11.1 (audit ZGA-L1): quoted or not, srcset, <picture><source>, CSS backgrounds, proxy-wrapped URLs.
            $html = $base === null ? $html : OwnPixelStripper::strip($html, $base);
            if ($links !== []) {
                $html = preg_replace_callback('~\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\'][^\s>]*))~i', static function (array $href) use ($links): string {
                    $url = trim(html_entity_decode($href[1] . ($href[2] ?? '') . ($href[3] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

                    return isset($links[$url]) ? 'href="' . htmlspecialchars($links[$url], ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8') . '"' : $href[0];
                }, $html) ?? $html;
            }
        }

        return ['html' => $html, 'text' => $links === [] ? $text : strtr($text, $links)];
    }

    /**
     * Forgets the send of a failed delivery.
     */
    public function discard(TrackedEmail $tracked): void
    {
        $this->store->discard($tracked->sendId);
    }

    /**
     * Links the send to its sent-mail log row.
     */
    public function attachLog(TrackedEmail $tracked, string $logId): void
    {
        $this->store->attachLog($tracked->sendId, $logId);
    }

    private function prepare(Message $message, ?Envelope $envelope, ?string $logId): ?TrackedEmail
    {
        if (!$message instanceof Email || $message->getHeaders()->has(MailHeaders::NO_TRACK)) {
            return null;
        }
        $template = MailHeaders::value($message, MailHeaders::TEMPLATE) ?? MailHeaders::value($message, MailHeaders::TAG);
        $secrets  = MailHeaders::secrets($message);
        if ($this->neverTracked($template) || ($this->skipRedacted && $secrets !== [])) {
            return null;
        }
        $recipients = ($envelope ?? Envelope::create($message))->getRecipients();
        if (count($recipients) !== 1) {
            return null;
        }
        $base = $this->resolvedBase();
        $this->renderer?->render($message);
        $html = $this->read($message->getHtmlBody());
        if (!is_string($html) || $html === '' || strlen($html) > $this->maxHtmlBytes || str_contains(strtolower($html), strtolower($base))) {
            return null;
        }

        try {
            $decision = $this->policy->decide(new TrackingCandidate(
                $template,
                strtolower($recipients[0]->getAddress()),
                MailHeaders::value($message, MailHeaders::RECIPIENT),
                MailHeaders::value($message, MailHeaders::TENANT),
            ));
        } catch (Throwable $exception) {
            if (StorageConflicts::isConflict($exception)) {
                throw $exception;
            }
            $this->logger?->warning('Mail tracking policy failed: the e-mail is sent untracked.', ['bundle' => 'NowoMailKitBundle', 'error' => $exception::class]);

            return null;
        }
        if (!$decision->tracks()) {
            return null;
        }
        try {
            $signer = $this->signer instanceof Closure ? ($this->signer)() : $this->signer;
        } catch (Throwable $exception) {
            $this->logger?->critical('Mail tracking signer unavailable (check nowo_mail_kit.tracking.secret): the e-mail is sent untracked.', ['bundle' => 'NowoMailKitBundle', 'error' => $exception::class]);

            return null;
        }
        $sendId = TrackingTokenSigner::newSendId();
        if (!$this->store->createSend($sendId, TrackingIds::template($template), $decision->recipientId, $decision->tenant, $logId)) {
            return null;
        }

        $copy = clone $message;
        if ($decision->links) {
            // @igor-ignore - The closure is an argument of a pure call, never stored: it lives only in this send.
            $result = $this->html->rewriteHtml($html, function (string $url, ?string $label, int $position) use ($sendId, $template, $decision, $secrets): ?string {
                return $this->rewrite(new TrackedLink($sendId, $url, $label, $position, $this->essential($url, $label), $template, $decision->recipientId, $decision->tenant), $secrets);
            });
            $html = $result['html'];
            $text = $result['map'] === [] ? null : $this->read($message->getTextBody());
            if (is_string($text)) {
                $copy->text($this->html->rewriteText($text, $result['map']), $message->getTextCharset() ?? 'utf-8');
            }
        }
        if ($decision->pixel) {
            $html = $this->html->injectPixel($html, $base . '/' . $signer->issue($sendId) . '.gif');
        }
        $copy->html($html, $message->getHtmlCharset() ?? 'utf-8');

        return new TrackedEmail($copy, $sendId);
    }

    /**
     * @param Closure(): TrackingDecision $decide
     */
    private function prepareHtml(string $context, ?string $template, Closure $decide, string $html, ?string $text): ?TrackedBody
    {
        if ($this->neverTracked($template)) {
            return null;
        }
        $base = $this->resolvedBase();
        if ($html === '' || strlen($html) > $this->maxHtmlBytes || str_contains(strtolower($html), strtolower($base))) {
            return null;
        }

        try {
            $decision = $decide();
        } catch (Throwable $exception) {
            if (StorageConflicts::isConflict($exception)) {
                throw $exception;
            }
            $this->logger?->warning('Mail tracking policy failed: the e-mail is sent untracked.', ['bundle' => 'NowoMailKitBundle', 'error' => $exception::class]);
            $decision = TrackingDecision::none();
        }
        try {
            $signer = $this->signer instanceof Closure ? ($this->signer)() : $this->signer;
        } catch (Throwable $exception) {
            $this->logger?->critical('Mail tracking signer unavailable (check nowo_mail_kit.tracking.secret): the e-mail is sent untracked.', ['bundle' => 'NowoMailKitBundle', 'error' => $exception::class]);

            return null;
        }
        $ids    = $signer->sendIdsFor($context);
        $sendId = $ids[0];
        if (!$decision->tracks()) {
            // An earlier attempt of the key may have stored the row under another decision (or another secret).
            foreach ($ids as $id) {
                $this->store->discard($id);
            }

            return null;
        }
        foreach (array_slice($ids, 1) as $previous) {
            // Audit ZFX-L3: a row an earlier attempt stored under a rotated secret would be left unopened forever.
            $this->store->discard($previous);
        }
        if (!$this->store->ensureSend($sendId, TrackingIds::template($template), $decision->recipientId, $decision->tenant)) {
            return null;
        }
        $tracked = null;
        $links   = [];
        if ($decision->links) {
            // @igor-ignore - The closure is an argument of a pure call, never stored: it lives only in this send.
            $result = $this->html->rewriteHtml($html, function (string $url, ?string $label, int $position) use ($sendId, $template, $decision, &$links): ?string {
                $new = $this->rewrite(new TrackedLink($sendId, $url, $label, $position, $this->essential($url, $label), $template, $decision->recipientId, $decision->tenant), []);
                if ($new !== null) {
                    $links[$new] = $url;
                }

                return $new;
            });
            $html    = $result['html'];
            $tracked = $result['map'] !== [] && $text !== null ? $this->html->rewriteText($text, $result['map']) : null;
        }
        if ($decision->pixel) {
            $html = $this->html->injectPixel($html, $base . '/' . $signer->issue($sendId) . '.gif');
        }

        return new TrackedBody($sendId, $html, $tracked, $links);
    }

    /**
     * Tracking URL of one link, or null to keep it.
     *
     * @param list<string> $secrets
     */
    private function rewrite(TrackedLink $link, array $secrets): ?string
    {
        if (str_starts_with(strtolower($link->url), strtolower($this->resolvedBase())) || preg_match('/[\x00-\x20\x7F]/', $link->url) === 1 || $this->credentials->isCredential($link->url, $secrets)) {
            return null;
        }
        try {
            if (!$this->filter->mayRewrite($link->url, $link->templateId)) {
                return null;
            }
            $new = $this->rewriter->rewrite($link);
        } catch (Throwable $exception) {
            if (StorageConflicts::isConflict($exception)) {
                throw $exception;
            }
            $this->logger?->warning('Mail link rewriter failed: the link is kept.', ['bundle' => 'NowoMailKitBundle', 'error' => $exception::class]);

            return null;
        }

        return $new !== null && $this->acceptable($new) ? $new : null;
    }

    /**
     * A body as a string (a stream is read from its start).
     */
    /**
     * @throws InvalidArgumentException when the configured base URL is not a valid absolute http(s) URL
     */
    private function resolvedBase(): string
    {
        $base = TrackingBaseUrl::normalize($this->pixelBase);

        // A host that sets the full pixel base (base + prefix) as the first argument keeps working: no second prefix.
        return $this->pathPrefix === '' || str_ends_with($base, $this->pathPrefix) ? $base : $base . $this->pathPrefix;
    }

    private function read(mixed $body): string|false|null
    {
        if (!is_resource($body)) {
            return is_string($body) ? $body : null;
        }
        if (stream_get_meta_data($body)['seekable']) {
            rewind($body);
        }

        return stream_get_contents($body);
    }

    private function acceptable(string $url): bool
    {
        if (mb_strlen($url) > self::MAX_URL || preg_match('~^https?://[^\s/?#]+~i', $url) !== 1 || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return false;
        }
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '';
    }

    private function essential(string $url, ?string $label): bool
    {
        $haystack = strtolower($url . ' ' . $label);
        foreach ($this->essentialPatterns as $pattern) {
            if (str_contains($haystack, strtolower($pattern))) {
                return true;
            }
        }

        return false;
    }

    private function neverTracked(?string $template): bool
    {
        if ($template === null) {
            return false;
        }
        foreach ([...self::SECURITY_TEMPLATES, ...$this->neverTrackTemplates] as $pattern) {
            if (fnmatch($pattern, $template, FNM_CASEFOLD)) {
                return true;
            }
        }

        return false;
    }
}
