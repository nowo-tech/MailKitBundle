<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tracking;

use function chr;
use function hexdec;
use function html_entity_decode;
use function htmlspecialchars;
use function in_array;
use function is_string;
use function min;
use function parse_url;
use function preg_replace;
use function preg_replace_callback;
use function rawurldecode;
use function str_contains;
use function str_ireplace;
use function str_replace;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpos;
use function strspn;
use function strtolower;
use function substr;
use function substr_compare;

use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const PHP_INT_MAX;
use const PHP_URL_SCHEME;

/**
 * Drops this application's open pixel from the HTML of a synced message (2.11.1, audit ZGA-L1), so a team member who
 * reads the message never counts as the recipient. Stateless (worker mode).
 *
 * The tags are read by a linear, hand-written HTML-like scanner (audit ZGM-L1: no regular expression, so no PCRE limit
 * can make it give up on a huge or hostile message and keep the pixel; audit ZGQ-M1: every tag is rebuilt in one
 * forward pass): quoted, single-quoted or unquoted attribute values, a `>` inside a quoted value, attributes without a
 * space between them; a tag or a quoted value left open runs to the end of the input. A comment (`<!--…-->`, also
 * `--!>`) is one unit whose content is cleaned on its own (MSO conditional comments), and the content of raw-text
 * elements (`style`, `script`, `textarea`, `title`, `xmp`, `iframe`, `noembed`, `noframes`) runs to their end tag
 * (audit ZGQ-L2), as in a browser. It is not a DOM: the rest of the message is kept byte for byte. The time is linear in
 * the length of the input.
 *
 * A value is compared after decoding character references (numeric ones also without `;`, audit ZGQ-L1; and CSS
 * escapes in CSS), removing the tab / line breaks a browser ignores in a URL, lower-casing and up to three rounds of
 * percent-decoding; it **names** the pixel when it contains the pixel base without its scheme (`host[:port]/path/`) not
 * preceded by a host character (letter, digit, `.`, `-`, `_`), so proxy-wrapped URLs (Gmail's
 * `https://…googleusercontent.com/…#https://app/…/TOKEN.gif`, `?url=app%2F…`) are recognised too. Over-stripping is by
 * design: a value that merely mentions the base (an `alt` text, a query parameter of another image) counts as well.
 * URLs are not normalised: a base written differently (trailing dot, default port, backslashes, dot segments, a
 * partial `<base href>`, full-width characters) is not recognised; see docs/SECURITY.md.
 *
 * - `img`, `image`, `source` (`<picture>`, `<video>`) and `input` elements that name the pixel in **any attribute**
 *   (`src`, `srcset`, `data-*-src`, `lowsrc`, `alt`, …) are removed;
 * - on any other element, each attribute naming the pixel is removed, except `style`: each CSS `url(…)` naming it
 *   becomes `none`, and the whole attribute is removed when the CSS still names it (`image-set('…')`, an unclosed
 *   `url(`; audit ZGM-L2);
 * - in `<style>` elements (also one left unterminated), each CSS `url(…)` naming it becomes `none`, and the content is
 *   emptied when it still names it, also once its character references are decoded (`@import "…"`, `image-set()`,
 *   `<svg><style>`; audits ZGM-L2, ZGQ-L1); other raw text naming it is emptied;
 * - a tag that still names the pixel after that (the base split across attribute names, …) is removed as a whole; one
 *   that holds markup (`<`, `-->`) only loses the plain occurrences of the base, so nothing after it is hidden, and is
 *   removed when the base is still there in another form. A raw-text start tag is replaced by a bare one.
 *
 * @internal
 */
final readonly class OwnPixelStripper
{
    /** Elements that only load an image: removed when one of their attributes names the pixel. */
    private const IMAGE_ELEMENTS = ['img', 'image', 'source', 'input'];

    /** Elements whose content is raw text (or escapable raw text) up to their end tag. */
    private const RAW_TEXT = ['style', 'script', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes'];

    /** Hexadecimal digits. */
    private const HEX = '0123456789abcdefABCDEF';

    /** White space between attributes (as the regular expression `\s` of the first 2.11.1 tokenizer: vertical tab included). */
    private const SPACE = " \t\n\r\x0B\x0C";

    /** What ends the name of a raw-text end tag: no vertical tab, as in browsers (audit ZGR-L1). */
    private const RAW_END = "\t\n\x0C\r />";

    /** Between attributes. */
    private const BETWEEN = self::SPACE . '/';

    /** End of a tag name (and of an end-tag name). */
    private const TAG_NAME_END = self::SPACE . '/>';

    /** End of an attribute name. */
    private const NAME_END = self::SPACE . '/>=';

    /** End of an unquoted attribute value. */
    private const VALUE_END = self::SPACE . '>';

    /** First character of a tag name. */
    private const LETTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /** Characters that make the base part of another host name when they precede it. */
    private const HOST_CHARACTERS = 'abcdefghijklmnopqrstuvwxyz0123456789.-_';

    /** Characters that may hide the base from a plain search: character references, percent-encoding, CSS escapes, breaks. */
    private const ENCODED = "%&\\\t\n\r";

    /** A numeric character reference, with or without its `;` (audit ZGQ-L1). */
    private const NUMERIC_REFERENCE = '~&#([xX][0-9a-fA-F]++|[0-9]++);?+~';

    /** CSS `url()` with a quoted or unquoted argument. */
    private const CSS_URL = '~url\(\s*+(?:"[^"]*+"|\'[^\']*+\'|[^)]*+)\s*+\)~i';

    /**
     * The HTML without the pixel of `$base` (the normalised pixel base, path prefix included). The input comes back
     * unchanged when the base has no scheme. Linear in the length of the input.
     */
    public static function strip(string $html, string $base): string
    {
        $needle = self::needle($base);

        return $needle === null ? $html : self::scan($html, $needle, false);
    }

    /**
     * One forward pass over `$html`. Outside a comment (`$inComment` false), `<!--…-->` is read as one unit (audit
     * ZGQ-L2) and only its content is cleaned, once, so MSO conditional comments lose the pixel too; raw-text elements
     * (`style`, `script`, `textarea`, …) are read up to their end tag.
     */
    private static function scan(string $html, string $needle, bool $inComment): string
    {
        $length   = strlen($html);
        $lower    = strtolower($html);
        $next     = [-1, -1];
        $ends     = [-1, -1];
        $out      = '';
        $copied   = 0;
        $position = 0;
        while (($open = strpos($html, '<', $position)) !== false) {
            $position = $open + 1;
            if (!$inComment && substr($html, $position, 3) === '!--') {
                [$from, $to, $position] = self::comment($html, $open + 4, $ends);
                if (self::mayName($html, $lower, $needle, $from, $to, $next)) {
                    $content = substr($html, $from, $to - $from);
                    $clean   = self::scan($content, $needle, true);
                    if ($clean !== $content) {
                        $out .= substr($html, $copied, $from - $copied) . $clean;
                        $copied = $to;
                    }
                }

                continue;
            }
            if (strspn($html, self::LETTERS, $position, 1) === 0) {
                continue;
            }
            $nameLength = strcspn($html, self::TAG_NAME_END, $position);
            $name       = strtolower(substr($html, $position, $nameLength));
            $raw        = in_array($name, self::RAW_TEXT, true);
            // Fast path: a tag without quotes ends at its first `>`; skip it when it cannot name the pixel.
            $stop = $position + $nameLength + strcspn($html, '"\'>', $position + $nameLength);
            if ($stop < $length && $html[$stop] === '>' && !self::mayName($html, $lower, $needle, $open, $stop + 1, $next)) {
                [$end, $tag] = [$stop + 1, null];
            } else {
                [$end, $tag] = self::scanTag($html, $lower, $open, $position + $nameLength, $name, $needle, $next);
            }
            $position = $end;
            $content  = null;
            if ($raw) {
                // Never turn raw text into markup: a raw-text start tag that has to go is replaced by a bare one.
                $tag                  = $tag === '' ? '<' . $name . '>' : $tag;
                [$position, $content] = self::rawContent($html, $lower, $end, $name, $needle, $next);
            } elseif ($tag === null) {
                continue;
            }
            if ($content !== null || $tag !== null) {
                $out .= substr($html, $copied, $open - $copied) . ($tag ?? substr($html, $open, $end - $open)) . ($content ?? '');
                $copied = $content === null ? $end : $position;
            }
        }

        return $copied === 0 ? $html : $out . substr($html, $copied);
    }

    /**
     * The comment whose content starts at `$from` (after `<!--`): its content start and end and the position after it.
     * It ends at the first `-->` or `--!>` (`<!-->` and `<!--->` are empty), or at the end of the input. `$ends` caches
     * the next `-->` and the next `--!>` at or after an earlier comment, so that the input is read once (audit ZGR-M1).
     *
     * @param array{int, int} $ends
     *
     * @return array{int, int, int}
     */
    private static function comment(string $html, int $from, array &$ends): array
    {
        $length = strlen($html);
        if (($html[$from] ?? '') === '>') {
            return [$from, $from, $from + 1];
        }
        if (substr($html, $from, 2) === '->') {
            return [$from, $from, $from + 2];
        }
        foreach (['-->', '--!>'] as $index => $end) {
            if ($ends[$index] < $from) {
                $at           = strpos($html, $end, $from);
                $ends[$index] = $at === false ? PHP_INT_MAX : $at;
            }
        }
        if ($ends[1] < $ends[0]) {
            return [$from, $ends[1], $ends[1] + 4];
        }

        $close = min($ends[0], $length);

        return [$from, $close, min($close + 3, $length)];
    }

    /**
     * The needle (the base without its scheme, lower-cased, with a trailing `/`); null without a scheme.
     */
    private static function needle(string $base): ?string
    {
        $scheme = parse_url($base, PHP_URL_SCHEME);
        if (!is_string($scheme) || !str_starts_with($base, $scheme . '://')) {
            return null;
        }

        return strtolower(substr($base, strlen($scheme) + 3)) . '/';
    }

    /**
     * Reads the attributes of the tag opened at `$open`, from `$offset` to its `>` (or the end of the input), and returns
     * the position after the tag and the tag without the pixel (null when unchanged): '' for an image element naming it;
     * on another element, each attribute naming it removed, except `style`, which is cleaned ({@see cleanStyle()}).
     * Values that cannot name the pixel ({@see mayName()}) are skipped without decoding them.
     *
     * @param array{int, int} $next see {@see mayName()}
     *
     * @return array{int, string|null}
     */
    private static function scanTag(string $html, string $lower, int $open, int $offset, string $name, string $needle, array &$next): array
    {
        self::mayName($html, $lower, $needle, $open, $open, $next);
        [$tagEncoded, $tagNeedle] = $next;
        $length                   = strlen($html);
        $image                    = in_array($name, self::IMAGE_ELEMENTS, true);
        $drop                     = false;
        $edits                    = [];
        $end                      = $length;
        $at                       = $offset;
        while (true) {
            $at += strspn($html, self::BETWEEN, $at);
            if ($at >= $length) {
                break;
            }
            if ($html[$at] === '>') {
                $end = $at + 1;
                break;
            }
            $start = $at;
            $at += 1 + strcspn($html, self::NAME_END, $at + 1);
            $style = $at - $start === 5 && substr_compare($html, 'style', $start, 5, true) === 0;
            // White space is only looked for when the next byte may be some (every SPACE byte is <= ' ').
            $equals = ($html[$at] ?? '=') <= ' ' ? $at + strspn($html, self::SPACE, $at) : $at;
            if (($html[$equals] ?? '') !== '=') {
                continue;
            }
            $quote = $equals + 1;
            $quote += ($html[$quote] ?? '=') <= ' ' ? strspn($html, self::SPACE, $quote) : 0;
            $mark = $html[$quote] ?? '';
            if ($mark === '"' || $mark === "'") {
                $close = strpos($html, $mark, $quote + 1);
                $from  = $quote + 1;
                $to    = $close === false ? $length : $close;
                $at    = min($to + 1, $length);
            } else {
                $from = $quote;
                $to   = $quote + strcspn($html, self::VALUE_END, $quote);
                $at   = $to;
            }
            // The cached positions are checked inline first: most values are skipped without a call.
            if ($drop || ($next[0] >= $to && $next[1] >= $to) || !self::mayName($html, $lower, $needle, $from, $to, $next)) {
                continue;
            }
            $value = self::decode(substr($html, $from, $to - $from));
            if (!self::names($value, $needle, $style)) {
                continue;
            }
            $drop    = $image;
            $edits[] = [$start, $at - $start, $style ? self::cleanStyle($value, $needle) : ''];
        }
        if ($drop) {
            return [$end, ''];
        }
        if ($edits === [] && $tagEncoded >= $end && $tagNeedle >= $end) {
            return [$end, null];
        }
        // One forward pass over the edits (audit ZGQ-M1: rebuilding the tag per edit was quadratic).
        $tag  = '';
        $kept = $open;
        foreach ($edits as [$from, $span, $replacement]) {
            $tag .= substr($html, $kept, $from - $kept) . $replacement;
            $kept = $from + $span;
        }
        $tag .= substr($html, $kept, $end - $kept);
        if (!self::contains(self::decode($tag), $needle)) {
            return [$end, $edits === [] ? null : $tag];
        }
        // Fail closed (audit ZGM-L1): a tag that still names the pixel however it was split (`<a x=\"…\"https://app/…>`)
        // goes as a whole; one holding markup (`<`, `-->`) only loses the base, so no following markup is hidden
        // (audit ZGQ-L2), unless the base is still there in another form.
        if (strpos($tag, '<', 1) === false && !str_contains($tag, '-->')) {
            return [$end, ''];
        }
        $neutral = str_ireplace($needle, '', $tag);

        return [$end, self::contains(self::decode($neutral), $needle) ? '' : $neutral];
    }

    /**
     * Whether `$html` between `$from` and `$to` may name the pixel: it holds the needle (in `$lower`, the lower-cased
     * HTML) or a character that may hide it ({@see ENCODED}). `$next` caches the next such character and the next
     * needle at or after an earlier `$from`, so that the calls, made with a non-decreasing `$from`, read the input once.
     *
     * @param array{int, int} $next
     */
    private static function mayName(string $html, string $lower, string $needle, int $from, int $to, array &$next): bool
    {
        if ($next[0] < $from) {
            $next[0] = $from + strcspn($html, self::ENCODED, $from);
        }
        if ($next[1] < $from) {
            $at      = strpos($lower, $needle, $from);
            $next[1] = $at === false ? PHP_INT_MAX : $at;
        }

        return $next[0] < $to || $next[1] < $to;
    }

    /**
     * The cleaned `style` attribute: its CSS `url()` naming the pixel become `none`; '' (the attribute is removed) when
     * the CSS still names it (audit ZGM-L2).
     */
    private static function cleanStyle(string $css, string $needle): string
    {
        $css = self::cleanCss($css, $needle);

        return self::names($css, $needle, true) ? '' : 'style="' . htmlspecialchars($css, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8') . '"';
    }

    /**
     * The end of the content of the raw-text element `$name` starting at `$from` (its end tag, or the end of the input
     * when it is unterminated) and the cleaned content, or null when it does not name the pixel. In `<style>`, CSS
     * `url()` naming the pixel become `none` and the content is emptied when it still names it (audit ZGM-L2), also
     * once its character references are decoded (`<svg><style>`, audit ZGQ-L1); any other raw text naming the pixel is
     * emptied.
     *
     * @param array{int, int} $next see {@see mayName()}
     *
     * @return array{int, string|null}
     */
    private static function rawContent(string $html, string $lower, int $from, string $name, string $needle, array &$next): array
    {
        $length = strlen($html);
        $endTag = '</' . $name;
        $after  = strlen($endTag);
        $close  = $from;
        while (($close = strpos($lower, $endTag, $close)) !== false && $close + $after < $length && strspn($html, self::RAW_END, $close + $after, 1) === 0) {
            $close += $after;
        }
        $close = $close === false ? $length : $close;
        if (!self::mayName($html, $lower, $needle, $from, $close, $next)) {
            return [$close, null];
        }
        $content = substr($html, $from, $close - $from);
        $css     = $name === 'style';
        // CSS escapes are decoded in any raw text (audit ZGR-L2: svg `title` holding a `style` attribute).
        if (!self::names($content, $needle, true) && !self::names(self::decode($content), $needle, true)) {
            return [$close, null];
        }
        if (!$css) {
            return [$close, ''];
        }
        $clean = self::cleanCss($content, $needle);

        return [$close, self::names($clean, $needle, true) || self::names(self::decode($clean), $needle, true) ? '' : $clean];
    }

    /**
     * The CSS with each `url()` naming the pixel replaced by `none`; unchanged when the regular expression fails, which
     * the callers catch by checking that the result no longer names the pixel.
     */
    private static function cleanCss(string $css, string $needle): string
    {
        return preg_replace_callback(self::CSS_URL, static fn (array $url): string => self::names($url[0], $needle, true) ? 'none' : $url[0], $css) ?? $css;
    }

    /**
     * Whether a (character-reference decoded) value names the pixel; in CSS also once its escapes (`app\.example\.com`,
     * `\2e`) are decoded.
     */
    private static function names(string $value, string $needle, bool $css): bool
    {
        return self::contains($value, $needle) || ($css && str_contains($value, '\\') && self::contains(self::cssUnescape($value), $needle));
    }

    /**
     * Whether the value contains the needle not preceded by a host character, after removing tab / line breaks,
     * lower-casing and up to three rounds of percent-decoding.
     */
    private static function contains(string $value, string $needle): bool
    {
        $value = strtolower(str_replace(["\t", "\n", "\r"], '', $value));
        for ($round = 0;; ++$round) {
            for ($offset = 0; ($at = strpos($value, $needle, $offset)) !== false; $offset = $at + 1) {
                if ($at === 0 || strspn($value, self::HOST_CHARACTERS, $at - 1, 1) === 0) {
                    return true;
                }
            }
            $decoded = strtolower(rawurldecode($value));
            if ($round === 3 || $decoded === $value) {
                return false;
            }
            $value = $decoded;
        }
    }

    /**
     * The value with its character references decoded, also numeric ones without `;` (`&#47e`, `&#x2f`) and with
     * leading zeros, as browsers read them (audit ZGQ-L1), twice (a document in `srcdoc` is decoded again). Linear.
     */
    private static function decode(string $value, bool $again = true): string
    {
        if (!str_contains($value, '&')) {
            return $value;
        }
        // Each numeric reference gets its `;`, then PHP decodes it (leading zeros, `X`). Possessive and linear: no PCRE
        // limit can stop it (if it ever failed, only the references with `;` would be decoded).
        $value   = preg_replace(self::NUMERIC_REFERENCE, '&#$1;', $value) ?? $value;
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return $again ? self::decode($decoded, false) : $decoded;
    }

    /**
     * The UTF-8 character of a code point (an invalid one stays a character reference, which never names the pixel).
     */
    private static function character(int $code): string
    {
        return $code < 0x80 ? chr($code) : html_entity_decode('&#' . $code . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * The CSS with its escapes decoded: `\` and up to six hexadecimal digits (and one white space after them), `\` and any
     * other character, an escaped line break (removed). Linear.
     */
    private static function cssUnescape(string $css): string
    {
        $length = strlen($css);
        $out    = '';
        $offset = 0;
        while (($slash = strpos($css, '\\', $offset)) !== false) {
            $out .= substr($css, $offset, $slash - $offset);
            $hex = strspn($css, self::HEX, $slash + 1, 6);
            if ($hex > 0) {
                $code = (int) hexdec(substr($css, $slash + 1, $hex));
                $out .= self::character($code);
                $offset = $slash + 1 + $hex;
                $offset += strspn($css, self::SPACE, $offset, 1);
                continue;
            }
            $next = substr($css, $slash + 1, 1);
            $out .= in_array($next, ["\n", "\r", "\x0C"], true) ? '' : $next;
            $offset = min($slash + 2, $length);
        }

        return $out . substr($css, $offset);
    }
}
