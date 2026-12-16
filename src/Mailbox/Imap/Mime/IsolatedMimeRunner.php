<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Mime;

use Composer\Autoload\ClassLoader;
use ReflectionClass;

use function bin2hex;
use function chmod;
use function clearstatcache;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getenv;
use function glob;
use function hrtime;
use function in_array;
use function is_array;
use function is_executable;
use function is_file;
use function is_link;
use function is_string;
use function lstat;
use function mkdir;
use function posix_geteuid;
use function posix_kill;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function rmdir;
use function rtrim;
use function strlen;
use function sys_get_temp_dir;
use function time;
use function unlink;
use function usleep;

use const GLOB_NOSORT;

/**
 * Runs the MIME library's parse in a child PHP process with hard limits (2.12.0, audits ZLD-v3-H-1 and ZLD-v4).
 *
 * The library's cost depends on the message in ways a pre-scan cannot fully model, so the parse runs where it can be
 * stopped: `php -d memory_limit=… -d max_execution_time=…` (CPU time on Linux), in its own process group (`setsid`),
 * wrapped in `prlimit --cpu --as` and `timeout -s KILL` when those exist, with only `PATH`, `LANG` and `TMPDIR` in its
 * environment. At the deadline (wall clock) the whole group gets `SIGTERM`, then `SIGKILL` after a short grace: no
 * process is left behind. The message goes to the child through a file in a new private directory (0700, file 0600)
 * and the result comes back the same way (plain arrays, see {@see ImapMimeChild}); both are deleted afterwards, and
 * directories left by a killed worker are swept when a runner is built.
 *
 * A timeout, an out-of-memory end or a crash (the message's doing) throws {@see ImapMimeAborted}; a failure of the
 * machine (directory or file not written, child not started, a binary missing or not a PHP CLI, a result not read
 * back) throws {@see ImapMimeUnavailable}, so the message is retried later.
 *
 * Stateless: every call starts its own child (worker mode safe).
 *
 * @internal
 */
final readonly class IsolatedMimeRunner implements ImapMimeRunnerInterface
{
    /** Poll interval while waiting for the child, in microseconds. */
    private const POLL_MICROSECONDS = 10_000;

    /** Grace between `SIGTERM` and `SIGKILL`, in nanoseconds. */
    private const GRACE_NANOSECONDS = 500_000_000;

    /** Exchange directories older than this (seconds) are left over by a killed process and swept. */
    public const ORPHAN_SECONDS = 1800;

    /**
     * Exit codes of a child that never ran the parse: `timeout`'s own failure, "cannot run" / "not found", wrong use
     * (a `setsid` / `prlimit` that cannot start ends with one of these or 1, also "the machine").
     */
    private const NOT_STARTED = [125, 126, 127, ImapMimeChild::EXIT_USAGE];

    /** Exit codes of `timeout` and of a child killed for its CPU time (`SIGKILL` / `SIGXCPU` as 128 + signal). */
    private const TIMED_OUT = [124, 137, 152, ImapMimeChild::EXIT_TIME];

    /** @var list<string> */
    private array $wrapper;

    private string $script;

    private string $autoload;

    private string $dir;

    /**
     * @param string $php the PHP CLI binary
     * @param int $timeout seconds of CPU time (and of wall clock) the parse may take
     * @param int $memoryLimit bytes of `memory_limit` of the child
     * @param list<string>|null $wrapper command prefix (null: `setsid` / `timeout` / `prlimit` when found, see
     *                                   {@see wrapper()})
     * @param string|null $script child entry point (tests; null: the bundle's `bin/mailkit-imap-mime-child.php`)
     * @param string|null $tempDir parent of the private exchange directories (null: the system temporary directory)
     * @param string $devNull the child's standard input and outputs (tests)
     */
    public function __construct(
        private string $php,
        private int $timeout = 10,
        private int $memoryLimit = 134_217_728,
        ?array $wrapper = null,
        ?string $script = null,
        ?string $tempDir = null,
        private string $devNull = '/dev/null',
    ) {
        $this->wrapper  = $wrapper ?? self::wrapper($timeout, $memoryLimit);
        $this->script   = $script ?? dirname(__DIR__, 4) . '/bin/mailkit-imap-mime-child.php';
        $this->autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php';
        $this->dir      = rtrim($tempDir ?? sys_get_temp_dir(), '/');
        self::sweep($this->dir, time() - self::ORPHAN_SECONDS);
    }

    /**
     * The command prefix limiting the child: `setsid` (its own process group, killed as a whole), `timeout -s KILL`
     * (wall clock) and `prlimit --cpu --as` (CPU seconds and address space) when those binaries exist.
     *
     * @return list<string>
     */
    public static function wrapper(int $timeout, int $memoryLimit, string $timeoutBinary = '/usr/bin/timeout', string $prlimitBinary = '/usr/bin/prlimit', string $setsidBinary = '/usr/bin/setsid'): array
    {
        $wrapper = is_executable($setsidBinary) ? [$setsidBinary] : [];
        if (is_executable($timeoutBinary)) {
            $wrapper = [...$wrapper, $timeoutBinary, '-s', 'KILL', ($timeout + 1) . 's'];
        }
        if (is_executable($prlimitBinary)) {
            // Address space: the memory limit plus room for the PHP binary, its extensions and allocator slack.
            $wrapper = [...$wrapper, $prlimitBinary, '--cpu=' . $timeout, '--as=' . ($memoryLimit + 536_870_912)];
        }

        return $wrapper;
    }

    /**
     * The child's whole environment (audits ZLD-v4-I-1c, ZLD-v5-M-1): `PATH`, `LANG=C`, `TMPDIR` (its exchange
     * directory) and, when this process has them, `PHPRC` and `PHP_INI_SCAN_DIR` (hosts that load extensions through
     * them); nothing else of this process (no secret) reaches it.
     *
     * @return array<string, string>
     */
    public static function environment(string $tempDir): array
    {
        $path = getenv('PATH');
        $env  = ['PATH' => is_string($path) && $path !== '' ? $path : '/usr/bin:/bin', 'LANG' => 'C', 'TMPDIR' => $tempDir];
        foreach (['PHPRC', 'PHP_INI_SCAN_DIR'] as $name) {
            $value = getenv($name);
            if (is_string($value)) {
                $env[$name] = $value;
            }
        }

        return $env;
    }

    /**
     * Removes the exchange directories (`mailkit-imap-*`) older than `$before` (a Unix time) and their two files. Only
     * real directories (no symbolic link) owned by this process's user with mode 0700, as {@see run()} makes them, are
     * touched; nothing is swept without ext-posix (the owner cannot be checked).
     */
    public static function sweep(string $parent, int $before): void
    {
        // Without ext-posix no owner matches (-1): nothing is swept.
        $user  = function_exists('posix_geteuid') ? posix_geteuid() : -1;
        $found = glob($parent . '/mailkit-imap-*', GLOB_NOSORT);
        foreach (is_array($found) ? $found : [] as $dir) {
            clearstatcache(true, $dir);
            $stat = @lstat($dir);
            // A directory (lstat: never a link's target), ours, 0700, old enough.
            if ($stat === false || ($stat['mode'] & 0o170777) !== 0o040700 || $stat['uid'] !== $user || $stat['mtime'] >= $before) {
                continue;
            }
            foreach (['message', 'result'] as $file) {
                if (is_file($dir . '/' . $file) && !is_link($dir . '/' . $file)) {
                    @unlink($dir . '/' . $file);
                }
            }
            @rmdir($dir);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function run(string $raw): ?ImapMimeResult
    {
        $dir    = $this->dir . '/mailkit-imap-' . bin2hex(random_bytes(12));
        $input  = $dir . '/message';
        $output = $dir . '/result';

        try {
            // Directory, then message (a full disk, a missing or read-only directory): the machine, not the message.
            if (!@mkdir($dir, 0o700) || @file_put_contents($input, $raw) !== strlen($raw)) {
                throw new ImapMimeUnavailable('The MIME parse could not start (exchange files not written).');
            }
            @chmod($input, 0o600);
            $this->child($dir, $input, $output);
            $data = is_file($output) ? @file_get_contents($output) : false;
            if (!is_string($data)) {
                // The child answered 0 but its result cannot be read: the machine, not the message.
                throw new ImapMimeUnavailable('The MIME parse answered no result.');
            }

            return ImapMimeChild::decode($data);
        } finally {
            foreach ([$input, $output] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($dir);
        }
    }

    /**
     * Runs the child to its end or stops its process group at the deadline.
     *
     * @throws ImapMimeAborted
     * @throws ImapMimeUnavailable
     */
    private function child(string $dir, string $input, string $output): void
    {
        $command = [
            ...$this->wrapper,
            $this->php,
            '-d', 'memory_limit=' . $this->memoryLimit,
            '-d', 'max_execution_time=' . $this->timeout,
            '-d', 'display_errors=0',
            '-d', 'log_errors=0',
            '-d', 'opcache.enable_cli=0',
            $this->script,
            $this->autoload,
            $input,
            $output,
        ];
        $null = ['file', $this->devNull, 'w'];
        $env  = self::environment($dir);
        // Bounded below: polled against the deadline and killed there (plus timeout / prlimit / max_execution_time).
        $process = @proc_open($command, [0 => ['file', $this->devNull, 'r'], 1 => $null, 2 => $null], $pipes, null, $env); // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout
        if ($process === false) {
            throw new ImapMimeUnavailable('The MIME parse could not start.');
        }
        $deadline = (int) hrtime(true) + $this->timeout * 1_000_000_000;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if ((int) hrtime(true) > $deadline) {
                $this->stop($process, $status['pid']);

                throw new ImapMimeAborted('The MIME parse exceeded its time.', ImapMimeAborted::TIME);
            }
            usleep(self::POLL_MICROSECONDS); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (bounded wait for the child, at most the parse timeout)
        }
        proc_close($process);
        $code = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
        if ($code === 0) {
            return;
        }
        if (in_array($code, self::NOT_STARTED, true)) {
            throw new ImapMimeUnavailable('The MIME parse could not start (exit ' . $code . ').');
        }
        if ($code === ImapMimeChild::EXIT_MEMORY) {
            throw new ImapMimeAborted('The MIME parse ran out of memory.', ImapMimeAborted::MEMORY);
        }
        if (in_array($code, self::TIMED_OUT, true)) {
            throw new ImapMimeAborted('The MIME parse exceeded its time (exit ' . $code . ').', ImapMimeAborted::TIME);
        }
        if ($code === 1) {
            // The child could not read its message or write its result: the machine, not the message.
            throw new ImapMimeUnavailable('The MIME parse could not exchange its files.');
        }

        throw new ImapMimeAborted('The MIME parse ended with an error (exit ' . $code . ').');
    }

    /**
     * `SIGTERM` to the child's process group (or the child: `timeout` forwards it), a short grace, then `SIGKILL`.
     *
     * @param resource $process
     */
    private function stop($process, int $pid): void
    {
        // Without a group of its own (no setsid) or without ext-posix, the child itself.
        if (!$this->signalGroup($pid, 15)) {
            proc_terminate($process, 15);
        }
        $grace = (int) hrtime(true) + self::GRACE_NANOSECONDS;
        while (proc_get_status($process)['running'] && (int) hrtime(true) < $grace) {
            usleep(self::POLL_MICROSECONDS); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (bounded grace, at most half a second)
        }
        // The whole group, even when its leader is gone (a child left by a wrapper).
        if (!$this->signalGroup($pid, 9)) {
            proc_terminate($process, 9);
        }
        proc_close($process);
    }

    /**
     * Sends `$signal` to the process group led by `$pid`; false when there is none or ext-posix is missing.
     */
    private function signalGroup(int $pid, int $signal): bool
    {
        // Only the process group of the parse's own child (started by setsid), never this process or its group.
        return function_exists('posix_kill') && @posix_kill(-$pid, $signal); // @phpstan-ignore frankenphp.hardening.noPosixProcessControl
    }
}
