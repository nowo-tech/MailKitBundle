<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tracking;

use function html_entity_decode;
use function htmlspecialchars;
use function in_array;
use function is_string;
use function parse_url;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function preg_replace_callback;
use function rawurldecode;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const PHP_URL_SCHEME;

/**
 * Drops this application's open pixel from the HTML of a synced message (2.11.1, audit ZGA-L1), so a team member who
 * reads the message never counts as the recipient. Stateless (worker mode).
 *
 * The tags are read with an HTML-like tokenizer (quoted, single-quoted or unquoted attribute values, a `>` inside a
 * quoted value, attributes without a space between them), not a DOM: the rest of the message is kept byte for byte.
 * A value is compared after decoding character references, removing the tab / line breaks a browser ignores in a URL,
 * lower-casing and up to three rounds of percent-decoding; it is this application's when it **contains** the pixel base
 * without its scheme (`host[:port]/path/`) not preceded by a host character, so proxy-wrapped URLs (Gmail's
 * `https://…googleusercontent.com/…#https://app/…/TOKEN.gif`, `?url=app%2F…`) are recognised too.
 *
 * - `img`, `image`, `source` (`<picture>`, `<video>`) and `input` elements with such a value in any attribute (`src`,
 *   `srcset`, `data-*-src`, `lowsrc`, …) are removed;
 * - on any other element, a `background` attribute with such a value is removed and each CSS `url(…)` with such a value
 *   in a `style` attribute becomes `none`;
 * - in `<style>` elements, each CSS `url(…)` with such a value becomes `none`.
 *
 * @internal
 */
final readonly class OwnPixelStripper
{
    /** Elements that only load an image: removed when one of their attributes names the pixel. */
    private const IMAGE_ELEMENTS = ['img', 'image', 'source', 'input'];

    /** One attribute: name, then an optional double-quoted, single-quoted or unquoted value. */
    private const ATTRIBUTE = '(?<name>[^\s/>][^\s/>=]*+)(?:\s*+=\s*+(?:"(?<double>[^"]*+)"|\'(?<single>[^\']*+)\'|(?<bare>[^\s>]++)))?';

    /** CSS `url()` with a quoted or unquoted argument. */
    private const CSS_URL = '~url\(\s*+(?:"[^"]*+"|\'[^\']*+\'|[^)]*+)\s*+\)~i';

    /**
     * The HTML without the pixel of `$base` (the normalised pixel base, path prefix included). The input comes back
     * unchanged when the base has no scheme or a regular expression fails.
     */
    public static function strip(string $html, string $base): string
    {
        $needle = self::needle($base);
        if ($needle === null) {
            return $html;
        }
        $html = preg_replace_callback(
            '~(<style\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>)(.*?)(</style\s*+>)~is',
            static fn (array $style): string => $style[1] . self::cleanCss($style[2], $needle) . $style[3],
            $html,
        ) ?? $html;

        return preg_replace_callback(
            '~<(?<tag>[a-z][^\s/>]*+)(?<attributes>(?:[\s/]++|' . self::ATTRIBUTE . ')*+)>~i',
            static fn (array $tag): string => self::cleanTag($tag[0], $tag['tag'], $tag['attributes'], $needle),
            $html,
        ) ?? $html;
    }

    /**
     * The regular expression that finds the base in a decoded, lower-cased value; null without a scheme.
     */
    private static function needle(string $base): ?string
    {
        $scheme = parse_url($base, PHP_URL_SCHEME);
        if (!is_string($scheme) || !str_starts_with($base, $scheme . '://')) {
            return null;
        }

        return '~(?<![a-z0-9.\-])' . preg_quote(strtolower(substr($base, strlen($scheme) + 3)) . '/', '~') . '~';
    }

    /**
     * The tag without the pixel: an image element naming it is removed; on another element, each attribute naming it is
     * removed, except `style`, whose CSS `url()` naming it become `none`.
     */
    private static function cleanTag(string $tag, string $name, string $attributes, string $needle): string
    {
        $image = in_array(strtolower($name), self::IMAGE_ELEMENTS, true);
        $drop  = false;
        $clean = preg_replace_callback('~' . self::ATTRIBUTE . '~', static function (array $attribute) use ($needle, $image, &$drop): string {
            $value = html_entity_decode(($attribute['double'] ?? '') . ($attribute['single'] ?? '') . ($attribute['bare'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!self::names($value, $needle)) {
                return $attribute[0];
            }
            $drop = $drop || $image;
            if (strtolower($attribute['name']) !== 'style') {
                return '';
            }

            return 'style="' . htmlspecialchars(self::cleanCss($value, $needle), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }, $attributes);
        if ($drop) {
            return '';
        }

        return $clean === null || $clean === $attributes ? $tag : '<' . $name . $clean . '>';
    }

    /**
     * The CSS with each `url()` naming the pixel replaced by `none`.
     */
    private static function cleanCss(string $css, string $needle): string
    {
        return preg_replace_callback(self::CSS_URL, static fn (array $url): string => self::names($url[0], $needle) ? 'none' : $url[0], $css) ?? $css;
    }

    /**
     * Whether a (character-reference decoded) value names the pixel, also percent-encoded up to three times.
     */
    private static function names(string $value, string $needle): bool
    {
        $value = strtolower((string) preg_replace('~[\t\n\r]~', '', $value));
        for ($round = 0; $round < 3 && preg_match($needle, $value) !== 1; ++$round) {
            $value = rawurldecode($value);
        }

        return preg_match($needle, $value) === 1;
    }
}
