<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Mime;

use Psr\Log\LoggerInterface;

use function explode;
use function function_exists;
use function getenv;
use function is_executable;
use function is_string;
use function max;
use function str_contains;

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
    public const MEMORY_FACTOR = 4;

    /** … plus this much for PHP itself and the library's classes. */
    public const MEMORY_BASE = 67_108_864;

    /**
     * @param bool $isolation `imap.parse_isolation`
     * @param string|null $phpBinary `imap.php_binary` (null: found, see {@see phpBinary()})
     * @param int $timeout `imap.parse_timeout` seconds
     * @param int $maxParseBytes `imap.max_parse_bytes`
     * @param bool|null $procOpen whether `proc_open()` can be used (tests; null: detected)
     */
    public static function create(bool $isolation, ?string $phpBinary, int $timeout, int $maxParseBytes, ?LoggerInterface $logger = null, ?bool $procOpen = null): ImapMimeRunnerInterface
    {
        if (!$isolation) {
            return new InProcessMimeRunner();
        }
        $php = self::phpBinary($phpBinary);
        if (!($procOpen ?? function_exists('proc_open')) || $php === null) {
            $logger?->warning('MailKit IMAP: the MIME parse runs in process (no proc_open() or no PHP CLI binary); only the pre-scan bounds its cost.');

            return new InProcessMimeRunner();
        }

        return new IsolatedMimeRunner($php, $timeout, self::MEMORY_FACTOR * max(1, $maxParseBytes) + self::MEMORY_BASE);
    }

    /**
     * The PHP CLI binary: the configured one, this binary under the CLI, else `php` on the `PATH`; null when none is
     * executable (FrankenPHP, PHP-FPM without a CLI on the path).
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
            if ($dir !== '' && !str_contains($dir, "\0") && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
