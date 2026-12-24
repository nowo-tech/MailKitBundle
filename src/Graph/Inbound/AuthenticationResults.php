<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound;

use Nowo\MailKitBundle\Mailbox\Address\MailboxParser;

use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function explode;
use function in_array;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function strlen;
use function strtolower;
use function trim;

/**
 * SPF / DKIM / DMARC verdicts of an inbound message (1.9), read from the **first** (topmost) `Authentication-Results`
 * header — the one added by Exchange Online when it received the message; headers further down were written by
 * other hops or by the sender and are ignored. A verdict is one of {@see VERDICTS}, or null when absent.
 *
 * Trusted only for mail Exchange received from outside the organization (`X-MS-Exchange-Organization-AuthAs:
 * Anonymous`, audit NQ-L4); internal mail, or a message without that marker, has null verdicts. These are a coarse
 * spam / spoofing signal — never a user authentication (neither is a plus-address tag).
 *
 * For mail from any other receiver (an inbound webhook provider, an IMAP mailbox), {@see self::fromTrusted()} (2.14.0)
 * gives a {@see SenderVerdict} from the topmost header only when its authserv-id is one you trust.
 */
final class AuthenticationResults
{
    /** Accepted verdict values (RFC 8601 plus Exchange's `bestguesspass`). */
    public const VERDICTS = ['pass', 'fail', 'softfail', 'neutral', 'none', 'temperror', 'permerror', 'policy', 'bestguesspass'];

    /** Longest `Authentication-Results` value {@see self::fromTrusted()} reads (a longer one is not believed). */
    public const MAX_HEADER = 16384;

    /**
     * @param string|null $spf SPF verdict
     * @param string|null $dkim DKIM verdict
     * @param string|null $dmarc DMARC verdict
     */
    public function __construct(
        public readonly ?string $spf = null,
        public readonly ?string $dkim = null,
        public readonly ?string $dmarc = null,
    ) {
    }

    /**
     * Parses an `Authentication-Results` value (null = header absent).
     */
    public static function fromHeader(?string $value): self
    {
        if ($value === null) {
            return new self();
        }

        return new self(self::verdict($value, 'spf'), self::verdict($value, 'dkim'), self::verdict($value, 'dmarc'));
    }

    /**
     * Verdicts of the first `Authentication-Results` value, only when Exchange marked the message as received from
     * outside (`X-MS-Exchange-Organization-AuthAs: Anonymous`); otherwise none.
     */
    public static function fromExchange(?string $authenticationResults, ?string $authAs): self
    {
        return strtolower(trim((string) $authAs)) === 'anonymous' ? self::fromHeader($authenticationResults) : new self();
    }

    /**
     * The sender verdict of a message received by a server you trust (2.14.0, MK-RAW-MIME), for any receiver.
     *
     * - Only the **topmost** `Authentication-Results` value is read (the receiving server prepends its own; anything
     *   below may have been written by the sender), and only when its authserv-id is in `$trustedAuthservIds`
     *   (case-insensitive). There is no built-in trusted id: trust only an id you checked your provider writes, and
     *   strips from incoming mail.
     * - RFC 5322 comments are ignored.
     * - `dmarc=pass` passes only when its `header.from` (when given) is the From domain; `dmarc=fail` fails; another
     *   DMARC result is none.
     * - Without a DMARC result, an SPF (`smtp.mailfrom` / `smtp.helo`) or DKIM (`header.d`) pass whose domain is
     *   aligned with the From domain (relaxed alignment, RFC 7489 §3.1) passes; passes for other domains only, or a
     *   failed check, fail.
     *
     * @param list<string> $headers every `Authentication-Results` value, topmost first
     * @param list<string> $trustedAuthservIds authserv-ids of your receiving servers
     * @param string $fromDomain domain of the single From mailbox ({@see MailboxParser::domainOf()}; '' when none)
     */
    public static function fromTrusted(array $headers, array $trustedAuthservIds, string $fromDomain): SenderVerdict
    {
        $trusted = array_values(array_filter(
            array_map(static fn (string $id): string => strtolower(trim($id)), $trustedAuthservIds),
            static fn (string $id): bool => $id !== '',
        ));
        $header = $headers[0] ?? null;
        if ($trusted === [] || $header === null || strlen($header) > self::MAX_HEADER) {
            return SenderVerdict::None;
        }
        $header     = self::withoutComments($header);
        $authservId = strtolower(trim(explode(';', $header, 2)[0]));
        $authservId = trim(explode(' ', $authservId, 2)[0]);

        return in_array($authservId, $trusted, true) ? self::verdictOf($header, strtolower(trim($fromDomain, " \t.@"))) : SenderVerdict::None;
    }

    /**
     * A receiver's own SPF / DKIM results (a webhook provider's verdict fields): passes when one passing domain is
     * aligned with the From domain, fails when none is, none when nothing passed.
     *
     * @param list<string> $passingDomains domains an SPF or DKIM check passed for
     */
    public static function fromPassingDomains(array $passingDomains, string $fromDomain): SenderVerdict
    {
        foreach ($passingDomains as $domain) {
            if (self::domainsAligned($fromDomain, $domain)) {
                return SenderVerdict::Pass;
            }
        }

        return $passingDomains === [] ? SenderVerdict::None : SenderVerdict::Fail;
    }

    /**
     * Relaxed alignment (RFC 7489 §3.1): the same domain, or one a subdomain of the other (a bare top-level domain
     * aligns with nothing).
     */
    public static function domainsAligned(string $fromDomain, string $authDomain): bool
    {
        $from = strtolower(trim($fromDomain, " \t.@"));
        $auth = strtolower(trim($authDomain, " \t.@"));
        if ($from === '' || $auth === '' || !str_contains($from, '.') || !str_contains($auth, '.')) {
            return false;
        }

        return $from === $auth || str_ends_with($from, '.' . $auth) || str_ends_with($auth, '.' . $from);
    }

    /**
     * True when SPF or DKIM passed and DMARC did not fail (a coarse signal; the host decides).
     */
    public function aligned(): bool
    {
        return ($this->spf === 'pass' || $this->dkim === 'pass') && $this->dmarc !== 'fail';
    }

    /**
     * The header with its RFC 5322 comments (nested included) replaced by a space; quoted strings are kept.
     */
    private static function withoutComments(string $value): string
    {
        $out    = '';
        $depth  = 0;
        $quoted = false;
        $length = strlen($value);
        for ($i = 0; $i < $length; ++$i) {
            $char = $value[$i];
            if ($char === '\\' && ($quoted || $depth > 0)) {
                ++$i;

                continue;
            }
            if ($depth === 0 && $char === '"') {
                $quoted = !$quoted;
            } elseif (!$quoted && $char === '(') {
                ++$depth;

                continue;
            } elseif (!$quoted && $char === ')' && $depth > 0) {
                --$depth;
                $out .= $depth === 0 ? ' ' : '';

                continue;
            }
            if ($depth === 0) {
                $out .= $char;
            }
        }

        return $out;
    }

    private static function verdictOf(string $header, string $fromDomain): SenderVerdict
    {
        $results = [];
        foreach (array_slice(explode(';', $header), 1) as $clause) {
            if (preg_match('/^\s*(dmarc|spf|dkim)\s*=\s*([a-z]+)(.*)$/isD', $clause, $match) === 1) {
                $results[] = [strtolower($match[1]), strtolower($match[2]), $match[3]];
            }
        }
        foreach ($results as [$method, $result, $properties]) {
            if ($method !== 'dmarc') {
                continue;
            }
            // The DMARC result is about the `header.from` the receiver saw: a pass for another domain than the From
            // this parser read (two From fields read differently, a forged field) vouches for nothing.
            if ($result === 'pass' && preg_match('/\bheader\.from\s*=\s*([^\s;]+)/i', $properties, $from) === 1
                && strtolower(trim($from[1], '"')) !== $fromDomain) {
                return SenderVerdict::None;
            }

            return match ($result) {
                'pass'  => $fromDomain === '' ? SenderVerdict::None : SenderVerdict::Pass,
                'fail'  => SenderVerdict::Fail,
                default => SenderVerdict::None,
            };
        }
        $passing = [];
        foreach ($results as [$method, $result, $properties]) {
            $pattern = $method === 'dkim' ? '/\bheader\.d\s*=\s*([^\s;]+)/i' : '/\bsmtp\.(?:mailfrom|helo)\s*=\s*([^\s;]+)/i';
            if ($result === 'pass' && preg_match($pattern, $properties, $domain) === 1) {
                $passing[] = str_contains($domain[1], '@') ? MailboxParser::domainOf($domain[1]) : strtolower(trim($domain[1], '"'));
            }
        }
        if ($passing !== []) {
            return self::fromPassingDomains($passing, $fromDomain);
        }
        foreach ($results as [, $result]) {
            if ($result === 'fail') {
                return SenderVerdict::Fail;
            }
        }

        return SenderVerdict::None;
    }

    private static function verdict(string $value, string $method): ?string
    {
        if (preg_match('/(?:^|[\s;])' . $method . '\s*=\s*([A-Za-z]+)/i', $value, $match) !== 1) {
            return null;
        }
        $verdict = strtolower($match[1]);

        return in_array($verdict, self::VERDICTS, true) ? $verdict : null;
    }
}
