<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Tracking;

use Nowo\MailKitBundle\Tracking\OwnPixelStripper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
        self::assertSame('<a style="background:none" >x</a>', OwnPixelStripper::strip('<a style="background:url(https://app.example.com/e/o/T.gif)" href="https://app.example.com/e/o/T.gif">x</a>', self::BASE), 'on other elements every attribute naming the pixel goes, style is cleaned');
    }
}
