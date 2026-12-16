<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Mime;

use Composer\Autoload\ClassLoader;
use ReflectionClass;

use function bin2hex;
use function chmod;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function hrtime;
use function is_executable;
use function is_file;
use function is_string;
use function mkdir;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function rmdir;
use function rtrim;
use function sys_get_temp_dir;
use function unlink;
use function usleep;

/**
 * Runs the MIME library's parse in a child PHP process with hard limits (2.12.0, audit ZLD-v3-H-1).
 *
 * The library's cost depends on the message in ways a pre-scan cannot fully model, so the parse runs where it can be
 * stopped: `php -d memory_limit=… -d max_execution_time=…` (CPU time on Linux), wrapped in `prlimit --cpu --as` and
 * `timeout -s KILL` when those exist, and killed by this process at the deadline (wall clock). The message goes to the
 * child through a file in a new private directory (0700, file 0600) and the result comes back the same way (plain
 * arrays, see {@see ImapMimeChild}); both are deleted afterwards. A timeout, an out-of-memory end, a crash, a non-zero
 * exit or an unreadable result throws {@see ImapMimeAborted}.
 *
 * Stateless: every call starts its own child (worker mode safe).
 *
 * @internal
 */
final readonly class IsolatedMimeRunner implements ImapMimeRunnerInterface
{
    /** Poll interval while waiting for the child, in microseconds. */
    private const POLL_MICROSECONDS = 10_000;

    /** @var list<string> */
    private array $wrapper;

    private string $script;

    private string $autoload;

    /**
     * @param string $php the PHP CLI binary
     * @param int $timeout seconds of CPU time (and of wall clock) the parse may take
     * @param int $memoryLimit bytes of `memory_limit` of the child
     * @param list<string>|null $wrapper command prefix (null: `timeout` / `prlimit` when found, see {@see wrapper()})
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
        private ?string $tempDir = null,
        private string $devNull = '/dev/null',
    ) {
        $this->wrapper  = $wrapper ?? self::wrapper($timeout, $memoryLimit);
        $this->script   = $script ?? dirname(__DIR__, 4) . '/bin/mailkit-imap-mime-child.php';
        $this->autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php';
    }

    /**
     * The command prefix limiting the child: `timeout -s KILL` (wall clock) and `prlimit --cpu --as` (CPU seconds and
     * address space) when those binaries exist.
     *
     * @return list<string>
     */
    public static function wrapper(int $timeout, int $memoryLimit, string $timeoutBinary = '/usr/bin/timeout', string $prlimitBinary = '/usr/bin/prlimit'): array
    {
        $wrapper = [];
        if (is_executable($timeoutBinary)) {
            $wrapper = [$timeoutBinary, '-s', 'KILL', ($timeout + 1) . 's'];
        }
        if (is_executable($prlimitBinary)) {
            // Address space: the memory limit plus room for the PHP binary, its extensions and allocator slack.
            $wrapper = [...$wrapper, $prlimitBinary, '--cpu=' . $timeout, '--as=' . ($memoryLimit + 536_870_912)];
        }

        return $wrapper;
    }

    /**
     * {@inheritDoc}
     */
    public function run(string $raw): ?ImapMimeResult
    {
        $dir = rtrim($this->tempDir ?? sys_get_temp_dir(), '/') . '/mailkit-imap-' . bin2hex(random_bytes(12));
        if (!@mkdir($dir, 0o700)) {
            throw new ImapMimeAborted('The MIME parse could not start.');
        }
        $input  = $dir . '/message';
        $output = $dir . '/result';

        try {
            // A failed write leaves the child without input: it then exits with an error.
            @file_put_contents($input, $raw);
            @chmod($input, 0o600);
            $this->child($input, $output);
            $data = is_file($output) ? file_get_contents($output) : false;
            if (!is_string($data)) {
                throw new ImapMimeAborted('The MIME parse answered no result.');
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
     * Runs the child to its end or kills it at the deadline.
     *
     * @throws ImapMimeAborted
     */
    private function child(string $input, string $output): void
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
        // Bounded below: polled against the deadline and killed there (plus timeout / prlimit / max_execution_time).
        $process = @proc_open($command, [0 => ['file', $this->devNull, 'r'], 1 => $null, 2 => $null], $pipes); // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout
        if ($process === false) {
            throw new ImapMimeAborted('The MIME parse could not start.');
        }
        $deadline = (int) hrtime(true) + $this->timeout * 1_000_000_000;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if ((int) hrtime(true) > $deadline) {
                proc_terminate($process, 9);
                proc_close($process);

                throw new ImapMimeAborted('The MIME parse exceeded its time.');
            }
            usleep(self::POLL_MICROSECONDS); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (bounded wait for the child, at most the parse timeout)
        }
        proc_close($process);
        if ($status['exitcode'] !== 0) {
            throw new ImapMimeAborted('The MIME parse ended with an error (exit ' . $status['exitcode'] . ').');
        }
    }
}
