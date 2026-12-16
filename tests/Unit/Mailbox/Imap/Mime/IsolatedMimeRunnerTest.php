<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap\Mime;

use Nowo\MailKitBundle\Mailbox\Imap\ImapMessageParser;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeAborted;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\IsolatedMimeRunner;
use Nowo\MailKitBundle\Tests\Support\ImapMessages;
use PHPUnit\Framework\TestCase;

use function dirname;
use function function_exists;
use function glob;
use function hrtime;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * 2.12.0 audit ZLD-v3-H-1: the MIME parse in a real child process (skipped without proc_open()): same result as in
 * process, and every way a child can fail ends in {@see ImapMimeAborted}, with the exchange files removed.
 */
final class IsolatedMimeRunnerTest extends TestCase
{
    private string $children;

    private string $temp;

    protected function setUp(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open() is disabled.');
        }
        $this->children = dirname(__DIR__, 4) . '/Support/Imap/children';
        $this->temp     = sys_get_temp_dir();
    }

    public function testTheChildParsesLikeTheProcess(): void
    {
        // The detected wrapper (timeout / prlimit when present) and the bundle's own child script.
        $runner = new IsolatedMimeRunner(PHP_BINARY, 20, 268_435_456);
        self::assertEquals(ImapMessageParser::library(ImapMessages::rich()), $runner->run(ImapMessages::rich()));
        self::assertEquals(ImapMessageParser::library("Subject: x\r\n\r\nbody"), $runner->run("Subject: x\r\n\r\nbody"));
        $this->assertNoLeftovers();
    }

    public function testAChildOverItsTimeIsKilled(): void
    {
        $started = hrtime(true);
        $this->assertAborted(new IsolatedMimeRunner(PHP_BINARY, 1, 134_217_728, [], $this->children . '/sleeps.php'), 'exceeded its time');
        self::assertLessThan(10_000_000_000, hrtime(true) - $started, 'killed, not waited for');
    }

    public function testFailedChildren(): void
    {
        $this->assertAborted(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], $this->children . '/crashes.php'), 'exit 3');
        $this->assertAborted(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], $this->children . '/garbage.php'), 'no result');
        $this->assertAborted(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], $this->children . '/silent.php'), 'no result');
        // Spawned and failed (127), or refused by posix_spawn.
        $this->assertAborted(new IsolatedMimeRunner('/nonexistent/php', 5, 134_217_728, []), 'exit 127|could not start');
        $this->assertAborted(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], null, null, '/nonexistent/dir/null'), 'could not start');
        $this->assertAborted(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], null, '/nonexistent-mailkit-dir'), 'could not start');
        // A tiny memory limit: the real parse ends with a fatal error.
        $this->assertAborted(new IsolatedMimeRunner(PHP_BINARY, 5, 2_097_152, []), 'exit');
        $this->assertNoLeftovers();
    }

    public function testTheWrapper(): void
    {
        self::assertSame([], IsolatedMimeRunner::wrapper(3, 1024, '/nonexistent/timeout', '/nonexistent/prlimit'));
        self::assertSame([PHP_BINARY, '-s', 'KILL', '4s', PHP_BINARY, '--cpu=3', '--as=' . (1024 + 536_870_912)], IsolatedMimeRunner::wrapper(3, 1024, PHP_BINARY, PHP_BINARY));
    }

    private function assertAborted(IsolatedMimeRunner $runner, string $message): void
    {
        try {
            $runner->run(ImapMessages::rich());
            self::fail('The parse should have been stopped.');
        } catch (ImapMimeAborted $aborted) {
            self::assertMatchesRegularExpression('/' . $message . '/', $aborted->getMessage());
        }
    }

    private function assertNoLeftovers(): void
    {
        self::assertSame([], glob($this->temp . '/mailkit-imap-*') ?: []);
    }
}
