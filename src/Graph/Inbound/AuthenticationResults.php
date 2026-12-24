<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound;

use Nowo\MailKitBundle\Mailbox\Address\MailboxParser;

use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function preg_match;
use function preg_replace;
use function str_contains;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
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
     *   strips from incoming mail. A value over {@see MAX_HEADER} bytes, or one whose quoted strings or comments are
     *   not closed, is not believed.
     * - The value is read per RFC 8601: results are split on `;` only outside quoted strings and RFC 5322 comments
     *   (comments are dropped, a quote inside a comment is plain text); a result is `method[/version]=result` at the
     *   start of its clause, then `ptype.property=value` pairs whose values are never read as results.
     * - More than one `dmarc` or `spf` result, two different `dkim` results for one domain, or a result whose
     *   properties cannot be read, is ambiguous (a receiver writes one of each per check; a second one was smuggled
     *   into a value). Ambiguity only ever cancels a pass: an ambiguous value with a `dmarc=fail` (or, without any
     *   DMARC result, an SPF / DKIM `fail`) fails; otherwise it is none.
     * - `dmarc=pass` passes only with a `header.from` equal to the From domain; `dmarc=fail` fails; another DMARC result
     *   is none.
     * - Without a DMARC result, an SPF (`smtp.mailfrom` / `smtp.helo`) or DKIM (`header.d`, else the domain of
     *   `header.i`) pass whose domain is aligned with the From domain ({@see self::domainsAligned()}) passes; passes for
     *   other domains only, or a failed check, fail. With `$requireDmarc`, only a DMARC pass passes: without a DMARC
     *   result the verdict is fail (a failed check) or none.
     *
     * @param list<string> $headers every `Authentication-Results` value, topmost first
     * @param list<string> $trustedAuthservIds authserv-ids of your receiving servers
     * @param string $fromDomain domain of the single From mailbox ({@see MailboxParser::domainOf()}; '' when none)
     * @param OrganizationalDomainInterface|null $organizationalDomains relaxed alignment (null: strict, the same domain)
     * @param bool $requireDmarc pass only on a DMARC pass, never on an SPF / DKIM pass alone (default false)
     */
    public static function fromTrusted(array $headers, array $trustedAuthservIds, string $fromDomain, ?OrganizationalDomainInterface $organizationalDomains = null, bool $requireDmarc = false): SenderVerdict
    {
        $trusted = array_values(array_filter(
            array_map(static fn (string $id): string => strtolower(trim($id)), $trustedAuthservIds),
            static fn (string $id): bool => $id !== '',
        ));
        $header = $headers[0] ?? null;
        if ($trusted === [] || $header === null || strlen($header) > self::MAX_HEADER) {
            return SenderVerdict::None;
        }
        $clauses = self::clauses($header);
        if ($clauses === null) {
            return SenderVerdict::None;
        }
        $authservId = strtolower(trim($clauses[0]));
        $authservId = (string) preg_replace('/\s.*$/sD', '', $authservId);

        return in_array($authservId, $trusted, true)
            ? self::verdictOf(array_slice($clauses, 1), strtolower(trim($fromDomain, " \t.@")), $organizationalDomains, $requireDmarc)
            : SenderVerdict::None;
    }

    /**
     * A receiver's own SPF / DKIM results (a webhook provider's verdict fields): passes when one passing domain is
     * aligned with the From domain ({@see self::domainsAligned()}), fails when none is, none when nothing passed.
     *
     * @param list<string> $passingDomains domains an SPF or DKIM check passed for
     * @param OrganizationalDomainInterface|null $organizationalDomains relaxed alignment (null: strict, the same domain)
     */
    public static function fromPassingDomains(array $passingDomains, string $fromDomain, ?OrganizationalDomainInterface $organizationalDomains = null): SenderVerdict
    {
        foreach ($passingDomains as $domain) {
            if (self::domainsAligned($fromDomain, $domain, $organizationalDomains)) {
                return SenderVerdict::Pass;
            }
        }

        return $passingDomains === [] ? SenderVerdict::None : SenderVerdict::Fail;
    }

    /**
     * Identifier alignment (RFC 7489 §3.1). Without `$organizationalDomains` it is **strict**: the same domain only
     * (MailKit ships no Public Suffix List, and "one a subdomain of the other" would align `attacker.eu.org` with
     * `eu.org`). With it, relaxed: both domains have the same organizational domain. A domain without a dot aligns with
     * nothing.
     *
     * @param OrganizationalDomainInterface|null $organizationalDomains relaxed alignment (null: strict)
     */
    public static function domainsAligned(string $fromDomain, string $authDomain, ?OrganizationalDomainInterface $organizationalDomains = null): bool
    {
        $from = strtolower(trim($fromDomain, " \t.@"));
        $auth = strtolower(trim($authDomain, " \t.@"));
        if ($from === '' || $auth === '' || !str_contains($from, '.') || !str_contains($auth, '.')) {
            return false;
        }
        if ($from === $auth) {
            return true;
        }
        if (!$organizationalDomains instanceof OrganizationalDomainInterface) {
            return false;
        }
        $organizational = $organizationalDomains->organizationalDomain($from);

        return $organizational !== null && $organizational !== '' && strtolower($organizational) === strtolower((string) $organizationalDomains->organizationalDomain($auth));
    }

    /**
     * True when SPF or DKIM passed and DMARC did not fail (a coarse signal; the host decides).
     */
    public function aligned(): bool
    {
        return ($this->spf === 'pass' || $this->dkim === 'pass') && $this->dmarc !== 'fail';
    }

    /**
     * The `;`-separated clauses of a value, split outside quoted strings and RFC 5322 comments (nested included;
     * comments become a space, a quote inside a comment is plain text); null when a quoted string or a comment is not
     * closed.
     *
     * @return list<string>|null
     */
    private static function clauses(string $value): ?array
    {
        $clauses = [];
        $current = '';
        $depth   = 0;
        $quoted  = false;
        $length  = strlen($value);
        for ($i = 0; $i < $length; ++$i) {
            $char = $value[$i];
            if ($depth > 0) {
                if ($char === '\\') {
                    ++$i;
                } elseif ($char === '(') {
                    ++$depth;
                } elseif ($char === ')' && --$depth === 0) {
                    $current .= ' ';
                }

                continue;
            }
            if ($quoted) {
                $current .= $char;
                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $value[++$i];
                } elseif ($char === '"') {
                    $quoted = false;
                }

                continue;
            }
            if ($char === '(') {
                $depth = 1;
            } elseif ($char === ';') {
                $clauses[] = $current;
                $current   = '';
            } else {
                $quoted = $char === '"';
                $current .= $char;
            }
        }
        if ($depth > 0 || $quoted) {
            return null;
        }
        $clauses[] = $current;

        return $clauses;
    }

    /**
     * The properties of a result clause after `method=result` (`ptype.property=value`, `reason=value`), names lower
     * case, quoted values unquoted; null when the rest is not a list of properties.
     *
     * @return array<string, string>|null
     */
    private static function properties(string $rest): ?array
    {
        $properties = [];
        $offset     = 0;
        while (preg_match('/\G\s*([A-Za-z0-9_\-]+(?:\.[A-Za-z0-9_\-]+)?)\s*=\s*((?:"(?:[^"\\\\]|\\\\.)*"|[^\s"])*)/s', $rest, $match, 0, $offset) === 1) {
            $properties[strtolower($match[1])] ??= (string) preg_replace(['/"((?:[^"\\\\]|\\\\.)*)"/s', '/\\\\(.)/s'], ['$1', '$1'], $match[2]);
            $offset += strlen($match[0]);
        }

        return trim(substr($rest, $offset)) === '' ? $properties : null;
    }

    /**
     * The domain of a property value (`example.com`, `user@example.com`, `@example.com`), or null.
     */
    private static function domainOf(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $at     = strrpos($value, '@');
        $domain = strtolower(trim($at === false ? $value : substr($value, $at + 1), " \t."));

        return preg_match('/^[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)+$/D', $domain) === 1 ? $domain : null;
    }

    /**
     * @param list<string> $clauses the result clauses (after the authserv-id)
     */
    private static function verdictOf(array $clauses, string $fromDomain, ?OrganizationalDomainInterface $organizationalDomains, bool $requireDmarc): SenderVerdict
    {
        $results   = ['dmarc' => [], 'spf' => [], 'dkim' => []];
        $ambiguous = false;
        foreach ($clauses as $clause) {
            if (preg_match('/^\s*(dmarc|spf|dkim)(?:\s*\/\s*\d+)?\s*=\s*([a-z]+)(.*)$/isD', $clause, $match) !== 1) {
                continue; // another method, `none`, or no result at all
            }
            $properties                       = self::properties($match[3]);
            $ambiguous                        = $ambiguous || $properties === null;
            $results[strtolower($match[1])][] = [strtolower($match[2]), $properties ?? []];
        }
        $dkim = [];
        foreach ($results['dkim'] as [$result, $properties]) {
            $domain = self::domainOf($properties['header.d'] ?? null) ?? self::domainOf($properties['header.i'] ?? null);
            if ($domain !== null) {
                $ambiguous     = $ambiguous || (isset($dkim[$domain]) && $dkim[$domain] !== $result); // two results, one signer
                $dkim[$domain] = $result;
            }
        }
        $ambiguous = $ambiguous || count($results['dmarc']) > 1 || count($results['spf']) > 1;
        // A failed check is believed even when the value is ambiguous: ambiguity only ever cancels a pass.
        $failed = $results['dmarc'] !== []
            ? self::anyFailed($results['dmarc'])
            : self::anyFailed($results['spf']) || self::anyFailed($results['dkim']);
        if ($ambiguous) {
            return $failed ? SenderVerdict::Fail : SenderVerdict::None;
        }
        if ($results['dmarc'] !== []) {
            [$result, $properties] = $results['dmarc'][0];
            // The DMARC result is about the `header.from` the receiver saw: it must be the From this parser read.
            $from = self::domainOf($properties['header.from'] ?? null);

            return match ($result) {
                'pass'  => $fromDomain !== '' && $from === $fromDomain ? SenderVerdict::Pass : SenderVerdict::None,
                'fail'  => SenderVerdict::Fail,
                default => SenderVerdict::None,
            };
        }
        $passing = [];
        foreach ($dkim as $domain => $result) {
            if ($result === 'pass') {
                $passing[] = $domain;
            }
        }
        foreach ($results['spf'] as [$result, $properties]) {
            $domain = self::domainOf($properties['smtp.mailfrom'] ?? null) ?? self::domainOf($properties['smtp.helo'] ?? null);
            if ($result === 'pass' && $domain !== null) {
                $passing[] = $domain;
            }
        }
        if ($passing !== [] && !$requireDmarc) {
            return self::fromPassingDomains($passing, $fromDomain, $organizationalDomains);
        }

        return $failed ? SenderVerdict::Fail : SenderVerdict::None;
    }

    /**
     * @param list<array{0: string, 1: array<string, string>}> $results
     */
    private static function anyFailed(array $results): bool
    {
        foreach ($results as [$result]) {
            if ($result === 'fail') {
                return true;
            }
        }

        return false;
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
