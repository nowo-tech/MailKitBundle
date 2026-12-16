<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap\Mime;

use Nowo\MailKitBundle\Mailbox\Imap\ImapMessageParser;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeAborted;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeChild;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeRunners;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeUnavailable;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\IsolatedMimeRunner;
use Nowo\MailKitBundle\Tests\Support\ImapMessages;
use PHPUnit\Framework\TestCase;

use function base64_encode;
use function bin2hex;
use function chunk_split;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function glob;
use function hrtime;
use function is_executable;
use function is_string;
use function json_decode;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sort;
use function str_repeat;
use function strlen;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function time;
use function touch;
use function unlink;

use const E_ERROR;
use const E_WARNING;
use const PHP_BINARY;

/**
 * 2.12.0 audits ZLD-v3-H-1 and ZLD-v4: the MIME parse in a real child process (skipped without proc_open()): same
 * result as in process; a stop caused by the message ends in {@see ImapMimeAborted} (with its reason), a failure of the
 * machine in {@see ImapMimeUnavailable}; no process survives the deadline; the exchange files are removed.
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
        $this->assertAborted(new IsolatedMimeRunner(PHP_BINARY, 1, 134_217_728, [], $this->children . '/sleeps.php'), 'exceeded its time', ImapMimeAborted::TIME);
        self::assertLessThan(10_000_000_000, hrtime(true) - $started, 'killed, not waited for');
    }

    public function testFailedChildren(): void
    {
        // The message's doing: headers only, acknowledged.
        $this->assertAborted(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], $this->children . '/crashes.php'), 'exit 5', ImapMimeAborted::CRASH);
        $this->assertAborted(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], $this->children . '/garbage.php'), 'no result', ImapMimeAborted::CRASH);
        $this->assertAborted(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], $this->children . '/timed.php'), 'exit 4', ImapMimeAborted::TIME);
        $this->assertAborted(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], $this->children . '/killed.php'), 'exit 137', ImapMimeAborted::TIME);
        // Audit ZLD-v4-L-2, the machine's doing: retried later, never acknowledged.
        $this->assertUnavailable(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], $this->children . '/silent.php'), 'no result');
        $this->assertUnavailable(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], $this->children . '/fails.php'), 'exchange its files');
        $this->assertUnavailable(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], $this->children . '/usage.php'), 'exit 2');
        // Spawned and failed (127), or refused by posix_spawn.
        $this->assertUnavailable(new IsolatedMimeRunner('/nonexistent/php', 5, 134_217_728, []), 'exit 127|could not start');
        $this->assertUnavailable(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], null, null, '/nonexistent/dir/null'), 'could not start');
        $this->assertUnavailable(new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], null, '/nonexistent-mailkit-dir'), 'not written');
        $this->assertNoLeftovers();
    }

    public function testAChildOutOfMemoryIsReportedAsSuch(): void
    {
        // Audit ZLD-v4-M-1: the bundle's child script turns an out-of-memory end into its own exit code.
        $raw = "Subject: big\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b\"\r\n\r\n--b\r\nContent-Type: text/plain\r\n\r\nx\r\n--b\r\nContent-Type: application/octet-stream; name=\"a.bin\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"a.bin\"\r\n\r\n" . chunk_split(base64_encode(str_repeat('a', 6_291_456))) . "--b--\r\n";

        try {
            (new IsolatedMimeRunner(PHP_BINARY, 20, 16_777_216, []))->run($raw);
            self::fail('16 MiB cannot parse a 6 MiB attachment.');
        } catch (ImapMimeAborted $aborted) {
            self::assertSame(ImapMimeAborted::MEMORY, $aborted->reason, $aborted->getMessage());
        }
        self::assertSame(ImapMimeChild::EXIT_MEMORY, ImapMimeChild::exitCode(['type' => E_ERROR, 'message' => 'Out of memory (allocated 2097152)', 'file' => 'x', 'line' => 1]));
        self::assertSame(ImapMimeChild::EXIT_TIME, ImapMimeChild::exitCode(['type' => E_ERROR, 'message' => 'Maximum execution time of 10 seconds exceeded', 'file' => 'x', 'line' => 1]));
        self::assertNull(ImapMimeChild::exitCode(['type' => E_ERROR, 'message' => 'Call to undefined function x()', 'file' => 'x', 'line' => 1]));
        self::assertNull(ImapMimeChild::exitCode(['type' => E_WARNING, 'message' => 'Allowed memory size', 'file' => 'x', 'line' => 1]));
        self::assertNull(ImapMimeChild::exitCode(null));
    }

    public function testAMessageAtTheCapParsesWithinTheChildMemory(): void
    {
        // Audit ZLD-v4-M-1, scaled: a message at a 2 MiB cap, its attachment inside a forwarded message (the library
        // holds several copies of it), parses in a child given ImapMimeRunners' memory (10 x cap + 64 MiB).
        $cap   = 2_097_152;
        $inner = "Subject: inner\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"i\"\r\n\r\n--i\r\nContent-Type: text/plain\r\n\r\ninner\r\n--i\r\nContent-Type: application/octet-stream; name=\"a.bin\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"a.bin\"\r\n\r\n" . chunk_split(base64_encode(str_repeat('a', 1_400_000))) . "--i--\r\n";
        $raw   = "Subject: outer\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"o\"\r\n\r\n--o\r\nContent-Type: text/plain\r\n\r\nouter\r\n--o\r\nContent-Type: message/rfc822\r\nContent-Disposition: attachment; filename=\"fwd.eml\"\r\n\r\n" . $inner . "\r\n--o--\r\n";
        self::assertLessThan($cap, strlen($raw));
        $runner = new IsolatedMimeRunner(PHP_BINARY, 30, ImapMimeRunners::MEMORY_FACTOR * $cap + ImapMimeRunners::MEMORY_BASE, []);
        $result = $runner->run($raw);
        self::assertNotNull($result);
        self::assertNotSame([], $result->attachments);
    }

    public function testNoProcessOfTheChildSurvivesTheDeadline(): void
    {
        // Audit ZLD-v4-L-1: its own process group (setsid), SIGTERM then SIGKILL to the whole group.
        if (!function_exists('posix_kill') || !is_executable('/usr/bin/setsid')) {
            self::markTestSkipped('Needs ext-posix and setsid.');
        }
        $temp = $this->temp . '/mk-group-' . bin2hex(random_bytes(4));
        mkdir($temp);
        $this->assertAborted(new IsolatedMimeRunner(PHP_BINARY, 2, 134_217_728, ['/usr/bin/setsid'], $this->children . '/orphan.php', $temp), 'exceeded its time', ImapMimeAborted::TIME);
        /** @var array{pids: list<int>, env: list<string>} $report */
        $report = json_decode((string) file_get_contents($temp . '/report.json'), true);
        unlink($temp . '/report.json');
        rmdir($temp);
        foreach ($report['pids'] as $pid) {
            self::assertFalse($this->alive($pid), 'process ' . $pid . ' survived');
        }
        // Audit ZLD-v4-I-1c: nothing of this process's environment but PATH, LANG and TMPDIR.
        $env = $report['env'];
        sort($env);
        self::assertSame(['LANG', 'PATH', 'TMPDIR'], $env);
    }

    public function testOrphanDirectoriesAreSweptWhenARunnerIsBuilt(): void
    {
        // Audit ZLD-v4-I-1d: left by a killed worker; a recent one (in use) is kept.
        $temp = $this->temp . '/mk-sweep-' . bin2hex(random_bytes(4));
        mkdir($temp);
        foreach (['old', 'new'] as $name) {
            mkdir($temp . '/mailkit-imap-' . $name);
            file_put_contents($temp . '/mailkit-imap-' . $name . '/message', 'x');
            file_put_contents($temp . '/mailkit-imap-' . $name . '/result', 'x');
        }
        touch($temp . '/mailkit-imap-old', time() - IsolatedMimeRunner::ORPHAN_SECONDS - 60);
        new IsolatedMimeRunner(PHP_BINARY, 5, 134_217_728, [], null, $temp);
        self::assertDirectoryDoesNotExist($temp . '/mailkit-imap-old');
        self::assertDirectoryExists($temp . '/mailkit-imap-new');
        IsolatedMimeRunner::sweep($temp, time() + 60);
        self::assertDirectoryDoesNotExist($temp . '/mailkit-imap-new');
        IsolatedMimeRunner::sweep($temp . '/nonexistent', time());
        rmdir($temp);
    }

    public function testTheWrapper(): void
    {
        self::assertSame([], IsolatedMimeRunner::wrapper(3, 1024, '/nonexistent/timeout', '/nonexistent/prlimit', '/nonexistent/setsid'));
        self::assertSame([PHP_BINARY, PHP_BINARY, '-s', 'KILL', '4s', PHP_BINARY, '--cpu=3', '--as=' . (1024 + 536_870_912)], IsolatedMimeRunner::wrapper(3, 1024, PHP_BINARY, PHP_BINARY, PHP_BINARY));
    }

    private function alive(int $pid): bool
    {
        // A zombie (an orphan nobody reaped in a container without init) is not running.
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        if (!is_string($stat)) {
            return false;
        }
        $state = substr($stat, (int) strrpos($stat, ')') + 2, 1);

        return $state !== 'Z' && $state !== 'X';
    }

    private function assertAborted(IsolatedMimeRunner $runner, string $message, string $reason): void
    {
        try {
            $runner->run(ImapMessages::rich());
            self::fail('The parse should have been stopped.');
        } catch (ImapMimeAborted $aborted) {
            self::assertMatchesRegularExpression('/' . $message . '/', $aborted->getMessage());
            self::assertSame($reason, $aborted->reason);
        }
    }

    private function assertUnavailable(IsolatedMimeRunner $runner, string $message): void
    {
        try {
            $runner->run(ImapMessages::rich());
            self::fail('The parse should have been unavailable.');
        } catch (ImapMimeUnavailable $unavailable) {
            self::assertMatchesRegularExpression('/' . $message . '/', $unavailable->getMessage());
        }
    }

    private function assertNoLeftovers(): void
    {
        self::assertSame([], glob($this->temp . '/mailkit-imap-*') ?: []);
    }
}
