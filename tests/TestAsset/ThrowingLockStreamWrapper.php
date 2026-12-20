<?php

declare(strict_types=1);

namespace Yiisoft\Log\Tests\TestAsset;

use RuntimeException;

use function fopen;
use function in_array;
use function stream_get_wrappers;
use function stream_wrapper_register;
use function strlen;

use const LOCK_EX;
use const LOCK_UN;

/**
 * Emulates a stream that throws from `stream_lock()` on locking, so that `flock()` throws before anything is
 * written to the stream. When {@see ThrowingLockStreamWrapper::$failWithUnlockException} is enabled, the stream
 * throws on unlocking too, so that the cleanup after the failed locking fails as well.
 *
 * The accepted data is accumulated in {@see ThrowingLockStreamWrapper::$written} and the closing is recorded in
 * {@see ThrowingLockStreamWrapper::$closed} of the {@see ThrowingLockStreamWrapper::$lastOpened} wrapper instance.
 */
final class ThrowingLockStreamWrapper
{
    public const SCHEME = 'throwing-lock';

    /**
     * @var resource|null The stream context. Assigned by PHP before the stream is opened.
     */
    public $context;

    /**
     * @var self|null The wrapper instance of the most recently opened stream.
     */
    public static ?self $lastOpened = null;

    /**
     * @var string The data accepted by the stream.
     */
    public string $written = '';

    /**
     * @var bool Whether the stream throws from `stream_lock()` on unlocking as well, so that `flock()` throws on
     * unlock too.
     */
    public bool $failWithUnlockException = false;

    /**
     * @var bool Whether the stream was closed.
     */
    public bool $closed = false;

    /**
     * Registers the stream wrapper, when it is not registered yet, and returns the URI to open a stream with it.
     */
    public static function uri(): string
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }

        return self::SCHEME . '://stream';
    }

    /**
     * @return resource The opened stream.
     */
    public static function open()
    {
        self::$lastOpened = null;

        return fopen(self::uri(), 'wb');
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$lastOpened = $this;

        return true;
    }

    public function stream_write(string $data): int
    {
        $this->written .= $data;

        return strlen($data);
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_lock(int $operation): bool
    {
        if ($operation === LOCK_EX) {
            throw new RuntimeException('The lock failed.');
        }

        if ($operation === LOCK_UN && $this->failWithUnlockException) {
            throw new RuntimeException('The unlock failed.');
        }

        return true;
    }

    public function stream_close(): void
    {
        $this->closed = true;
    }
}
