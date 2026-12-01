<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Tracking;

use Nowo\MailKitBundle\Tracking\OwnPixelStripper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function ini_get;
use function strlen;

/**
 * 2.11.1 (audit ZGA-L1): every way a synced message may reference this application's pixel.
 */
final class OwnPixelStripperTest extends TestCase
{
    private const BASE = 'https://app.example.com/e/o';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function references(): iterable
    {
        yield 'double-quoted' => ['<p>a<img src="https://app.example.com/e/o/T.gif">b</p>', '<p>ab</p>'];
        yield 'single-quoted' => ["<p>a<img src='https://app.example.com/e/o/T.gif'>b</p>", '<p>ab</p>'];
        yield 'unquoted' => ['<p>a<img src=https://app.example.com/e/o/T.gif width=1>b</p>', '<p>ab</p>'];
        yield 'mixed case' => ['<p>a<IMG Src="HTTPS://APP.Example.COM/E/O/T.GIF">b</p>', '<p>ab</p>'];
        yield 'entity-encoded' => ['<p>a<img src="https&#x3A;&#47;&#47;app.example.com&sol;e/o/T.gif">b</p>', '<p>ab</p>'];
        yield 'percent-encoded proxy' => ['<p>a<img src="https://proxy.example/?url=https%253A%252F%252Fapp.example.com%252Fe%252Fo%252FT.gif">b</p>', '<p>ab</p>'];
        yield 'gmail proxy' => ['<p>a<img src="https://ci3.googleusercontent.com/meips/AB=s0-d-e1-ft#https://app.example.com/e/o/T.gif">b</p>', '<p>ab</p>'];
        yield 'path-style proxy' => ["<p>a<img src='https://images.example/app.example.com/e/o/T.gif'>b</p>", '<p>ab</p>'];
        yield 'scheme changed by a proxy' => ['<p>a<img src="http://app.example.com/e/o/T.gif">b</p>', '<p>ab</p>'];
        yield 'line break in the URL' => ["<p>a<img src=\"https://app.example.com/e/\n/o/T.gif\"><img src=\"https://app.example.com/e/o\n/T.gif\">b</p>", "<p>a<img src=\"https://app.example.com/e/\n/o/T.gif\">b</p>"];
        yield 'blocked remote image' => ['<p>a<img alt="" data-mail-kit-remote-src="https://app.example.com/e/o/T.gif">b</p>', '<p>ab</p>'];
        yield 'lazy data attribute' => ['<p>a<img src="data:image/gif;base64,R0lG" data-lazy-src="https://app.example.com/e/o/T.gif">b</p>', '<p>ab</p>'];
        yield 'srcset' => ['<p>a<img src="https://cdn.example/x.png" srcset="https://cdn.example/x2.png 2x, https://app.example.com/e/o/T.gif 1x">b</p>', '<p>ab</p>'];
        yield 'picture source' => ['<picture><source srcset="https://app.example.com/e/o/T.gif" type="image/gif"><img src="https://cdn.example/x.png"></picture>', '<picture><img src="https://cdn.example/x.png"></picture>'];
        yield 'greater-than inside a quoted value' => ['<p>a<img alt="a > b" src="https://app.example.com/e/o/T.gif">b</p>', '<p>ab</p>'];
        yield 'no space between attributes' => ['<p>a<img alt="x"src="https://app.example.com/e/o/T.gif"/>b</p>', '<p>ab</p>'];
        yield 'background attribute' => ['<table background="https://app.example.com/e/o/T.gif" width="1"><tr><td BACKGROUND=https://app.example.com/e/o/T.gif>x</td></tr></table>', '<table  width="1"><tr><td >x</td></tr></table>'];
        yield 'style attribute' => ['<div style="color:red;background:url(\'https://app.example.com/e/o/T.gif\') no-repeat, url(https://cdn.example/x.png)">x</div>', '<div style="color:red;background:none no-repeat, url(https://cdn.example/x.png)">x</div>'];
        yield 'style element' => ['<style>.a{background-image:url("https://app.example.com/e/o/T.gif")}.b{background:url(https://cdn.example/x.png)}</style><p>x</p>', '<style>.a{background-image:none}.b{background:url(https://cdn.example/x.png)}</style><p>x</p>'];
        // ZGM-L2: CSS the url() clean-up does not reach drops the style attribute or empties the <style> element.
        yield 'image-set in a style attribute' => ['<div class="x" style="background-image:image-set(\'https://app.example.com/e/o/T.gif\' 1x)">x</div>', '<div class="x" >x</div>'];
        yield 'unclosed url( in a style attribute' => ['<div style="background:url(https://app.example.com/e/o/T.gif">x</div>', '<div >x</div>'];
        yield 'entity-encoded style attribute' => ['<div style="background:url(&quot;https://app.example.com/e/o/T.gif&quot;);color:red">x</div>', '<div style="background:none;color:red">x</div>'];
        yield 'CSS escapes in a style attribute' => ['<div style="background:url(https://app\\.example\\.com/e/o/T.gif)">x</div>', '<div style="background:none">x</div>'];
        yield 'CSS hex escapes in a style attribute' => ['<div style="background:image-set(\'https://app\\2e example\\2E com\\/e/o/T.gif\' 1x)">x</div>', '<div >x</div>'];
        yield 'CSS escapes in a style element' => ['<style>.a{background:url(https://app\\.example\\.com/e/o/T.gif)}</style>', '<style>.a{background:none}</style>'];
        yield 'import in a style element' => ['<style>@import "https://app.example.com/e/o/T.gif";.b{color:red}</style><p>x</p>', '<style></style><p>x</p>'];
        yield 'image-set in a style element' => ["<style>.a{background:image-set('https://app.example.com/e/o/T.gif' 1x)}</STYLE >x", '<style></STYLE >x'];
        yield 'unclosed url( in a style element' => ['<style>.a{background:url(https://app.example.com/e/o/T.gif}</style>x', '<style></style>x'];
        yield 'unterminated style element' => ['<p>x</p><style>.a{background:url(https://app.example.com/e/o/T.gif)}', '<p>x</p><style>.a{background:none}'];
        yield 'unterminated style element with an import' => ['<style>@import "https://app.example.com/e/o/T.gif";', '<style>'];
        yield 'look-alike end tag inside a style element' => ['<style>.a{content:"</styles"}.b{background:url(https://app.example.com/e/o/T.gif)}</style>', '<style>.a{content:"</styles"}.b{background:none}</style>'];
        yield 'end tag at the end of the input' => ['<style>@import "https://app.example.com/e/o/T.gif";</style', '<style></style'];
        yield 'style element without the pixel' => ['<style>.b{color:red}</style><p>a<img src="https://app.example.com/e/o/T.gif">b</p>', '<style>.b{color:red}</style><p>ab</p>'];
        yield 'pixel markup inside a style element' => ['<style><img src="https://app.example.com/e/o/T.gif"></style>x', '<style></style>x'];
        yield 'style attribute on an image element' => ['<p><img style="background:url(https://app\\.example\\.com/e/o/T.gif)" src="x.png"></p>', '<p></p>'];
        // ZGM-L1: tokenizer edge cases fail closed.
        yield 'unterminated quoted value' => ['<p>a<img alt="x" src="https://app.example.com/e/o/T.gif', '<p>a'];
        yield 'unterminated tag' => ['<p>a<img src=https://app.example.com/e/o/T.gif', '<p>a'];
        yield 'attribute after the pixel' => ['<img src="https://app.example.com/e/o/T.gif" alt="b" width=1 hidden>c', 'c'];
        yield 'pixel split across attribute names' => ['<a x="<img src="https://app.example.com/e/o/T.gif">b</a>', 'b</a>'];
        yield 'base split by an entity in an attribute name' => ['<a https://app.example.com&sol;e/o/T.gif>b</a>', 'b</a>'];
        yield 'equals sign at the end of the input' => ['<p>a<img src=', '<p>a<img src='];
    }

    #[DataProvider('references')]
    public function testThePixelIsRemoved(string $html, string $expected): void
    {
        self::assertSame($expected, OwnPixelStripper::strip($html, self::BASE));
    }

    public function testEverythingElseIsKeptByteForByte(): void
    {
        $html = "<!doctype html><p class=x>Hi <b>there</b> & <img src=\"https://myapp.example.com/e/o/T.gif\"><img src=\"https://app.example.com/e/other.gif\"><a href=\"https://app.example.com/s/x\">a</a><div style=\"color:red\">x</div>\n<p>1 < 2 and 3 > 2</p><img src=\"unterminated";

        self::assertSame($html, OwnPixelStripper::strip($html, self::BASE), 'other hosts, other paths, the click links and a broken tag are left alone');
        self::assertSame('<img src="https://app.example.com/e/o/T.gif">', OwnPixelStripper::strip('<img src="https://app.example.com/e/o/T.gif">', 'app.example.com/e/o'), 'no scheme: nothing is recognised');
        self::assertSame('<img src="https://my_app.example.com/e/o/T.gif">', OwnPixelStripper::strip('<img src="https://my_app.example.com/e/o/T.gif">', self::BASE), 'ZGM-I2: an underscore makes it another host');
        $escapes = "<p style=\"a\\\\b\\c\\e9 x\\\nd\\\">";
        self::assertSame($escapes, OwnPixelStripper::strip($escapes, self::BASE), 'CSS escapes that do not name the pixel are kept');
        self::assertSame('<p title="%25252525252570">', OwnPixelStripper::strip('<p title="%25252525252570">', self::BASE), 'percent-decoding stops after three rounds');
        self::assertSame('<a style="background:none" >x</a>', OwnPixelStripper::strip('<a style="background:url(https://app.example.com/e/o/T.gif)" href="https://app.example.com/e/o/T.gif">x</a>', self::BASE), 'on other elements every attribute naming the pixel goes, style is cleaned');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hugeMessages(): iterable
    {
        $pixel = '<img src="https://app.example.com/e/o/T.gif">';
        $mb    = 1 << 20;
        foreach (['0', '1'] as $jit) {
            yield 'one 1 MB tag, jit ' . $jit => [$jit, '<p ' . str_repeat('a=b ', intdiv($mb, 4)) . 'style="background:url(https://app.example.com/e/o/T.gif)">x</p>' . $pixel];
            yield 'a 1 MB "<a " tail without ">", jit ' . $jit => [$jit, $pixel . str_repeat('<a ', intdiv($mb, 3)) . $pixel];
            yield 'a 1 MB "<a " tail before a quote, jit ' . $jit => [$jit, str_repeat('<a ', intdiv($mb, 3)) . 'x=">"' . $pixel];
            yield 'an open quote over 1 MB, jit ' . $jit => [$jit, '<a x="' . str_repeat('<a y=', intdiv($mb, 5)) . '>' . $pixel];
            yield '<img a=b …> with 1 MB of attributes, jit ' . $jit => [$jit, '<img ' . str_repeat('a=b ', intdiv($mb, 4)) . 'src="https://app.example.com/e/o/T.gif">' . $pixel];
            yield '1 MB of <img a=b c=d> tags, jit ' . $jit => [$jit, str_repeat('<img a=b c=d>', intdiv($mb, 13) + 1) . $pixel];
            yield '1 MB of unclosed style elements, jit ' . $jit => [$jit, str_repeat('<style>', intdiv($mb, 7)) . $pixel];
            yield '1 MB of unclosed url( in a style element, jit ' . $jit => [$jit, '<style>' . str_repeat('url(', intdiv($mb, 4)) . 'https://app.example.com/e/o/T.gif</style>' . $pixel];
            yield '1 MB of unclosed url( in a style attribute, jit ' . $jit => [$jit, '<p style="' . str_repeat('url(', intdiv($mb, 4)) . 'url(https://app.example.com/e/o/T.gif)">'];
            yield '1 MB of percent signs, jit ' . $jit => [$jit, '<img alt="' . str_repeat('%25', intdiv($mb, 3)) . '">' . $pixel];
        }
    }

    /**
     * ZGM-L1: no PCRE limit makes the clean-up give up and keep the pixel; linear time.
     */
    #[DataProvider('hugeMessages')]
    public function testHugeMessagesNeverKeepThePixel(string $jit, string $html): void
    {
        $previous = ini_get('pcre.jit');
        ini_set('pcre.jit', $jit);
        try {
            $start = microtime(true);
            $clean = OwnPixelStripper::strip($html, self::BASE);
            $time  = microtime(true) - $start;
        } finally {
            ini_set('pcre.jit', (string) $previous);
        }

        self::assertGreaterThanOrEqual(1 << 20, strlen($html));
        self::assertStringNotContainsStringIgnoringCase('app.example.com/e/o/', $clean);
        self::assertLessThan(1.0, $time, 'linear in the length of the message');
    }
}
