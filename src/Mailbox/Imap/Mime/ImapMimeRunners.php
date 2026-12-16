<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Mime;

use Closure;
use Psr\Log\LoggerInterface;

use function explode;
use function fclose;
use function function_exists;
use function getenv;
use function hrtime;
use function is_executable;
use function is_string;
use function max;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function str_contains;
use function str_starts_with;
use function stream_get_contents;
use function usleep;

use const PATH_SEPARATOR;
use const PHP_BINARY;
use const PHP_SAPI;

/**
 * Chooses the MIME runner (2.12.0): {@see IsolatedMimeRunner} when `imap.parse_isolation` is on, `proc_open()` is
 * enabled and a PHP CLI binary is found; otherwise {@see InProcessMimeRunner}, with one warning logged (the factory
 * runs once per container).
 *
 * @internal
 */
final class ImapMimeRunners
{
    /** Child `memory_limit`: this many times the parse cap … */
    public const MEMORY_FACTOR = 10;

    /** … plus this much for PHP itself and the library's classes. */
    public const MEMORY_BASE = 67_108_864;

    /**
     * @param bool $isolation `imap.parse_isolation`
     * @param string|null $phpBinary `imap.php_binary` (null: found, see {@see phpBinary()})
     * @param int $timeout `imap.parse_timeout` seconds
     * @param int $maxParseBytes `imap.max_parse_bytes`
     * @param bool|null $procOpen whether `proc_open()` can be used (tests; null: detected)
     * @param (Closure(string): bool)|null $probe whether a binary is a PHP CLI (tests; null: {@see isCli()})
     */
    public static function create(bool $isolation, ?string $phpBinary, int $timeout, int $maxParseBytes, ?LoggerInterface $logger = null, ?bool $procOpen = null, ?Closure $probe = null): ImapMimeRunnerInterface
    {
        if (!$isolation) {
            return new InProcessMimeRunner();
        }
        $php = self::phpBinary($phpBinary);
        if (!($procOpen ?? function_exists('proc_open')) || $php === null) {
            $logger?->warning('MailKit IMAP: the MIME parse runs in process (no proc_open() or no PHP CLI binary); only the pre-scan bounds its cost.');

            return new InProcessMimeRunner();
        }
        // Audit ZLD-v4-L-2: checked once, here; a binary that is not a PHP CLI would fail every parse.
        if (!($probe ?? self::isCli(...))($php)) {
            $logger?->warning('MailKit IMAP: the MIME parse runs in process (the PHP binary is not a PHP CLI); only the pre-scan bounds its cost.');

            return new InProcessMimeRunner();
        }

        return new IsolatedMimeRunner($php, $timeout, self::MEMORY_FACTOR * max(1, $maxParseBytes) + self::MEMORY_BASE);
    }

    /**
     * True when `$php -r 'echo PHP_SAPI;'` prints `cli` within `$timeout` seconds (never FrankenPHP's or FPM's binary).
     *
     * @param string $devNull the binary's standard input and error output (tests)
     */
    public static function isCli(string $php, int $timeout = 5, string $devNull = '/dev/null'): bool
    {
        $process = @proc_open([$php, '-r', 'echo PHP_SAPI;'], [0 => ['file', $devNull, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $devNull, 'w']], $pipes); // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout
        if ($process === false) {
            return false;
        }
        $deadline = (int) hrtime(true) + $timeout * 1_000_000_000;
        while (($status = proc_get_status($process))['running'] && (int) hrtime(true) < $deadline) {
            usleep(10_000); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (once per container build, at most $timeout seconds)
        }
        if ($status['running']) {
            proc_terminate($process, 9);
        }
        // A few bytes: never more than the pipe holds, read once the binary ended.
        $output = $status['running'] ? '' : (string) stream_get_contents($pipes[1], 64);
        fclose($pipes[1]);
        proc_close($process);

        return !$status['running'] && $status['exitcode'] === 0 && $output === 'cli';
    }

    /**
     * The PHP CLI binary: the configured one, this binary under the CLI, else `php` in an absolute directory of the
     * `PATH`; null when none is executable (FrankenPHP, PHP-FPM without a CLI on the path).
     */
    public static function phpBinary(?string $configured, string $sapi = PHP_SAPI, string $binary = PHP_BINARY, ?string $path = null): ?string
    {
        if ($configured !== null) {
            return is_executable($configured) ? $configured : null;
        }
        if ($sapi === 'cli' && $binary !== '' && is_executable($binary)) {
            return $binary;
        }
        $path ??= getenv('PATH');
        foreach (is_string($path) && $path !== '' ? explode(PATH_SEPARATOR, $path) : [] as $dir) {
            $candidate = $dir . '/php';
            // A relative entry ("", ".", "bin") would resolve against the current directory: ignored.
            if (str_starts_with($dir, '/') && !str_contains($dir, "\0") && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
