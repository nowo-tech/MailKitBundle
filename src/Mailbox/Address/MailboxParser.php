<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Address;

use function count;
use function preg_match;
use function preg_replace;
use function preg_split;
use function str_contains;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

/**
 * The mailboxes of an address header (2.14.0, MK-RAW-MIME; RFC 5322 §3.4), read the way a receiving server reads them:
 * quoted display names and comments are removed **before** the angle-addr is looked for, so
 * `"victim@example.com <victim@example.com>" <attacker@evil.test>` is `attacker@evil.test`, never an address written in
 * the display name.
 *
 * - {@see self::single()} / {@see self::fromHeaders()} are for From: exactly one mailbox or '' (several mailboxes, several
 *   From fields, none, or a malformed value match no account);
 * - {@see self::all()} lists every mailbox of an address list (groups flattened, malformed entries skipped);
 * - {@see self::recipients()} / {@see self::recipient()} keep the local part **as written** (a `reply+<token>` local part
 *   may carry a case-sensitive token) and lower-case the domain only.
 *
 * Pass the header value as written (RFC 2047 words not decoded). Stateless; no regular expression runs over more than
 * {@see self::MAX_VALUE} bytes.
 */
final class MailboxParser
{
    /** Header values longer than this are not read (an address list is never this long). */
    public const MAX_VALUE = 16384;

    /**
     * A local part without white space, control bytes or specials, then a domain of LDH labels (no empty label: no
     * `..`, no leading or trailing dot), 253 characters at most.
     */
    private const ADDR_SPEC = '/^[^\x00-\x20\x7F@<>(),;:"\[\]\\\\]+@(?=[^@]{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)*$/D';

    /**
     * The single mailbox of a From-like value, lower case; '' when there is none, several, or it is malformed.
     */
    public static function single(string $value): string
    {
        $all = self::all($value);

        return count($all) === 1 ? $all[0] : '';
    }

    /**
     * The single mailbox of the From fields of a message: '' unless there is exactly one From field holding exactly
     * one mailbox.
     *
     * @param list<string> $values every value of the field, topmost first
     */
    public static function fromHeaders(array $values): string
    {
        return count($values) === 1 ? self::single($values[0]) : '';
    }

    /**
     * Every mailbox of an address list, lower case, in order.
     *
     * @return list<string>
     */
    public static function all(string $value): array
    {
        return self::parse($value, true);
    }

    /**
     * Every mailbox of a recipient list, in order, local part as written and domain in lower case.
     *
     * @return list<string>
     */
    public static function recipients(string $value): array
    {
        return self::parse($value, false);
    }

    /**
     * The single mailbox of a recipient value ({@see self::recipients()}); '' when there is none, several, or it is
     * malformed.
     */
    public static function recipient(string $value): string
    {
        $all = self::recipients($value);

        return count($all) === 1 ? $all[0] : '';
    }

    /**
     * The domain of a mailbox (`a@b.c`, or the angle-addr of `Name <a@b.c>`), lower case; '' when there is none.
     */
    public static function domainOf(string $address): string
    {
        if (str_contains($address, '<') || str_contains($address, '"') || str_contains($address, '(')) {
            $address = self::single($address);
        }
        $at = strrpos($address, '@');

        return $at === false ? '' : strtolower(trim(substr($address, $at + 1), " \t>."));
    }

    /**
     * @return list<string>
     */
    private static function parse(string $value, bool $lowerLocalPart): array
    {
        if (trim($value) === '' || strlen($value) > self::MAX_VALUE) {
            return [];
        }
        $value = self::withoutQuotedAndComments($value);
        if ($value === null) {
            return [];
        }
        // Groups (`team: a@x, b@y;`): the display name before the colon is not an address.
        $value     = (string) preg_replace('/[^,<>;:]*:/', ',', $value);
        $addresses = [];
        foreach (preg_split('/[,;]/', $value) ?: [] as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (str_contains($entry, '<') || str_contains($entry, '>')) {
                if (preg_match('/^[^<>]*<([^<>]*)>\s*$/D', $entry, $match) !== 1) {
                    continue; // more than one angle-addr, or an unbalanced one
                }
                $entry = trim($match[1]);
            }
            $at    = strrpos($entry, '@');
            $entry = $lowerLocalPart || $at === false ? strtolower($entry) : substr($entry, 0, $at) . strtolower(substr($entry, $at));
            if (preg_match(self::ADDR_SPEC, $entry) === 1) {
                $addresses[] = $entry;
            }
        }

        return $addresses;
    }

    /**
     * The value with quoted strings blanked and comments removed; null when they are unbalanced.
     */
    private static function withoutQuotedAndComments(string $value): ?string
    {
        $out    = '';
        $depth  = 0;
        $quoted = false;
        $length = strlen($value);
        for ($i = 0; $i < $length; ++$i) {
            $char = $value[$i];
            if ($char === '\\' && ($quoted || $depth > 0)) {
                ++$i; // quoted-pair: skip the escaped character

                continue;
            }
            if ($quoted) {
                if ($char === '"') {
                    $quoted = false;
                    $out .= ' ';
                }

                continue;
            }
            if ($char === '(') {
                ++$depth;

                continue;
            }
            if ($char === ')') {
                if ($depth === 0) {
                    return null;
                }
                --$depth;

                continue;
            }
            if ($depth > 0) {
                continue;
            }
            if ($char === '"') {
                $quoted = true;

                continue;
            }
            $out .= $char;
        }

        return $quoted || $depth > 0 ? null : $out;
    }
}
