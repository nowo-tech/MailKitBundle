<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support;

use Closure;

use function fclose;
use function feof;
use function fopen;
use function fread;
use function fseek;
use function fstat;
use function ftell;
use function fwrite;
use function is_resource;
use function min;
use function str_starts_with;
use function stream_wrapper_register;
use function stream_wrapper_restore;
use function stream_wrapper_unregister;
use function strlen;
use function substr;

use const SEEK_SET;

/**
 * Stands in for `php://` while {@see during()} runs: the temporary files of MailKit's attachments ({@see FILES}) take only
 * `$room` bytes in all, then no more, like a full disk. Every other `php://` stream works as usual.
 */
final class FullTemporaryDisk
{
    /** Start of the temporary streams of attachments, read or to send. */
    public const FILES = 'php://temp/maxmemory:';

    /** Attachment files opened and not closed yet. */
    public static int $open = 0; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test stream wrapper: PHP creates its instances)

    /** Attachment files opened since the last {@see during()} began. */
    public static int $opened = 0; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test stream wrapper: PHP creates its instances)

    private static int $room = 0; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test stream wrapper: PHP creates its instances)

    /** @var resource|null */
    public $context;

    /** @var resource|null */
    private mixed $inner = null;

    private bool $limited = false;

    /**
     * Runs `$call` with `$room` bytes left for attachments.
     *
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return T
     */
    public static function during(int $room, Closure $call): mixed
    {
        self::$room   = $room; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test stream wrapper: PHP creates its instances)
        self::$open   = 0; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test stream wrapper: PHP creates its instances)
        self::$opened = 0; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test stream wrapper: PHP creates its instances)
        self::take();

        try {
            return $call();
        } finally {
            stream_wrapper_restore('php');
        }
    }

    private static function take(): void
    {
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', self::class);
    }

    public function stream_open(string $path, string $mode): bool
    {
        stream_wrapper_restore('php');

        try {
            $inner = fopen($path, $mode);
        } finally {
            self::take();
        }
        if (!is_resource($inner)) {
            return false;
        }
        $this->inner   = $inner;
        $this->limited = str_starts_with($path, self::FILES);
        if ($this->limited) {
            ++self::$open; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test stream wrapper: PHP creates its instances)
            ++self::$opened; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test stream wrapper: PHP creates its instances)
        }

        return true;
    }

    public function stream_write(string $data): int
    {
        if ($this->limited) {
            $data = substr($data, 0, min(self::$room, strlen($data)));
            self::$room -= strlen($data); // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test stream wrapper: PHP creates its instances)
        }

        return $data === '' || !is_resource($this->inner) ? 0 : (int) fwrite($this->inner, $data);
    }

    public function stream_read(int $count): string
    {
        return is_resource($this->inner) && $count > 0 ? (string) fread($this->inner, $count) : '';
    }

    public function stream_eof(): bool
    {
        return !is_resource($this->inner) || feof($this->inner);
    }

    public function stream_tell(): int
    {
        return is_resource($this->inner) ? (int) ftell($this->inner) : 0;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        return is_resource($this->inner) && fseek($this->inner, $offset, $whence) === 0;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        return is_resource($this->inner) ? fstat($this->inner) : false;
    }

    public function stream_close(): void
    {
        if (is_resource($this->inner)) {
            fclose($this->inner);
        }
        if ($this->limited) {
            --self::$open; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test stream wrapper: PHP creates its instances)
        }
    }
}
