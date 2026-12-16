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
use function in_array;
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
use function sys_get_temp_dir;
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

    /** SAPIs that build services for every request: the binary probe (a process start) is skipped there. */
    private const PER_REQUEST_SAPIS = ['fpm-fcgi', 'cgi-fcgi', 'apache2handler'];

    /** What the probe prints for a usable binary: the CLI SAPI, then mbstring and iconv loaded (webklex's parse). */
    private const PROBE_ANSWER = 'cli11';

    /**
     * @param bool $isolation `imap.parse_isolation`
     * @param string|null $phpBinary `imap.php_binary` (null: found, see {@see phpBinary()})
     * @param int $timeout `imap.parse_timeout` seconds
     * @param int $maxParseBytes `imap.max_parse_bytes`
     * @param bool|null $procOpen whether `proc_open()` can be used (tests; null: detected)
     * @param (Closure(string): bool)|null $probe whether a binary is a PHP CLI the child can use (tests; null:
     *                                            {@see isCli()})
     * @param string $sapi this process's SAPI: under PHP-FPM / CGI (services built per request) the binary is not
     *                     probed, `imap.php_binary` is trusted (documented)
     */
    public static function create(bool $isolation, ?string $phpBinary, int $timeout, int $maxParseBytes, ?LoggerInterface $logger = null, ?bool $procOpen = null, ?Closure $probe = null, string $sapi = PHP_SAPI): ImapMimeRunnerInterface
    {
        if (!$isolation) {
            return new InProcessMimeRunner();
        }
        $php = self::phpBinary($phpBinary);
        if (!($procOpen ?? function_exists('proc_open')) || $php === null) {
            $logger?->warning('MailKit IMAP: the MIME parse runs in process (no proc_open() or no PHP CLI binary); only the pre-scan bounds its cost.');

            return new InProcessMimeRunner();
        }
        // Audits ZLD-v4-L-2, ZLD-v5-M-1: checked once (per worker / container build), here, in the child's own
        // environment; a binary that is not a PHP CLI with the extensions the parse needs would fail every parse.
        if (!in_array($sapi, self::PER_REQUEST_SAPIS, true) && !($probe ?? self::isCli(...))($php)) {
            $logger?->warning('MailKit IMAP: the MIME parse runs in process (the PHP binary is not a PHP CLI with mbstring and iconv); only the pre-scan bounds its cost.');

            return new InProcessMimeRunner();
        }

        return new IsolatedMimeRunner($php, $timeout, self::MEMORY_FACTOR * max(1, $maxParseBytes) + self::MEMORY_BASE);
    }

    /**
     * True when `$php`, started with the child's environment ({@see IsolatedMimeRunner::environment()}), is a PHP CLI
     * with the extensions the library's parse needs (mbstring, iconv) within `$timeout` seconds: never FrankenPHP's or
     * FPM's binary, never a CLI that only finds its extensions through a variable the child would not get.
     *
     * @param string $devNull the binary's standard input and error output (tests)
     */
    public static function isCli(string $php, int $timeout = 5, string $devNull = '/dev/null'): bool
    {
        $code    = 'echo PHP_SAPI, extension_loaded("mbstring") ? 1 : 0, extension_loaded("iconv") ? 1 : 0;';
        $process = @proc_open([$php, '-r', $code], [0 => ['file', $devNull, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $devNull, 'w']], $pipes, null, IsolatedMimeRunner::environment(sys_get_temp_dir())); // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout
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

        return !$status['running'] && $status['exitcode'] === 0 && $output === self::PROBE_ANSWER;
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
