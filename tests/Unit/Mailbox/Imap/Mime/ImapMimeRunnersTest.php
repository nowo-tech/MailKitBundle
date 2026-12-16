<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap\Mime;

use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeRunners;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\InProcessMimeRunner;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\IsolatedMimeRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

use function chdir;
use function chmod;
use function file_put_contents;
use function getcwd;
use function hrtime;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const PATH_SEPARATOR;
use const PHP_BINARY;

/**
 * 2.12.0: isolation when it can run, in process (one warning) otherwise; the PHP CLI binary lookup.
 */
final class ImapMimeRunnersTest extends TestCase
{
    public function testTheRunnerChoice(): void
    {
        self::assertInstanceOf(InProcessMimeRunner::class, ImapMimeRunners::create(false, null, 10, 1024));
        self::assertInstanceOf(IsolatedMimeRunner::class, ImapMimeRunners::create(true, PHP_BINARY, 10, 1024, null, true));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(3))->method('warning')->with(self::stringContains('in process'));
        self::assertInstanceOf(InProcessMimeRunner::class, ImapMimeRunners::create(true, PHP_BINARY, 10, 1024, $logger, false));
        self::assertInstanceOf(InProcessMimeRunner::class, ImapMimeRunners::create(true, '/nonexistent/php', 10, 1024, $logger, true));
        // Audit ZLD-v4-L-2: a binary that is not a PHP CLI (FrankenPHP's, FPM's) is never used.
        self::assertInstanceOf(InProcessMimeRunner::class, ImapMimeRunners::create(true, PHP_BINARY, 10, 1024, $logger, true, static fn (string $php): bool => false));
        // Audit ZLD-v5-I-1: under PHP-FPM (services built per request) no process is started to probe; documented.
        self::assertInstanceOf(IsolatedMimeRunner::class, ImapMimeRunners::create(true, PHP_BINARY, 10, 1024, $logger, true, static fn (string $php): bool => false, 'fpm-fcgi'));
    }

    public function testTheCliProbe(): void
    {
        // Audit ZLD-v5-M-1: in the child's environment, a CLI with mbstring and iconv (the library's parse).
        self::assertTrue(ImapMimeRunners::isCli(PHP_BINARY));
        self::assertFalse(ImapMimeRunners::isCli(PHP_BINARY . '-not-there'));
        self::assertFalse(ImapMimeRunners::isCli('/bin/sh'), 'not PHP: no "cli" printed');
        self::assertFalse(ImapMimeRunners::isCli(PHP_BINARY, 5, '/nonexistent/dir/null'), 'not started');
        $dir = sys_get_temp_dir() . '/mk-probe-' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/slow', "#!/bin/sh\nsleep 10\n");
        chmod($dir . '/slow', 0o755);
        $started = hrtime(true);
        self::assertFalse(ImapMimeRunners::isCli($dir . '/slow', 1), 'over its time');
        self::assertLessThan(5_000_000_000, hrtime(true) - $started);
        unlink($dir . '/slow');
        rmdir($dir);
    }

    public function testThePhpBinary(): void
    {
        self::assertSame(PHP_BINARY, ImapMimeRunners::phpBinary(PHP_BINARY));
        self::assertNull(ImapMimeRunners::phpBinary('/nonexistent/php'));
        self::assertSame(PHP_BINARY, ImapMimeRunners::phpBinary(null, 'cli', PHP_BINARY));
        self::assertNotNull(ImapMimeRunners::phpBinary(null), 'the test runner is a CLI');

        $dir = sys_get_temp_dir() . '/mk-php-' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/php', "#!/bin/sh\n");
        chmod($dir . '/php', 0o755);
        self::assertSame($dir . '/php', ImapMimeRunners::phpBinary(null, 'frankenphp', '', '' . PATH_SEPARATOR . '/nonexistent' . PATH_SEPARATOR . $dir));
        self::assertNull(ImapMimeRunners::phpBinary(null, 'fpm-fcgi', '', '/nonexistent'));
        self::assertNull(ImapMimeRunners::phpBinary(null, 'fpm-fcgi', '', ''));
        // Audit ZLD-v4-I-1e: a relative entry resolves against the current directory, never used.
        $cwd = (string) getcwd();
        chdir($dir); // @phpstan-ignore frankenphp.worker.noChdir (a test, restored below)
        self::assertNull(ImapMimeRunners::phpBinary(null, 'fpm-fcgi', '', '.' . PATH_SEPARATOR . 'bin'));
        chdir($cwd); // @phpstan-ignore frankenphp.worker.noChdir (a test, restoring the directory)
        unlink($dir . '/php');
        rmdir($dir);
    }
}
