<?php

declare(strict_types=1);

namespace Yiisoft\Log\Tests\TestAsset;

use RuntimeException;

use function fopen;
use function in_array;
use function min;
use function stream_context_create;
use function stream_context_get_options;
use function stream_get_wrappers;
use function stream_wrapper_register;
use function strlen;
use function substr;

use const LOCK_UN;
use const PHP_INT_MAX;

/**
 * Emulates a stream that accepts only a part of the data passed to it, so that a single `fwrite()` call returns
 * a short count instead of the number of bytes in the whole payload.
 *
 * The stream accepts at most the given number of bytes per `stream_write()` call and stops accepting data when the
 * given total capacity is exhausted. The accepted data is accumulated in {@see PartialWriteStreamWrapper::$written}
 * of the {@see PartialWriteStreamWrapper::$lastOpened} wrapper instance. The capacity can be restored with
 * {@see PartialWriteStreamWrapper::refill()}, which emulates a stream that becomes writable again.
 *
 * By default, the stream reports accepting zero bytes when the capacity is exhausted or right after a short write.
 * The flags add the following failure modes:
 *
 * - {@see PartialWriteStreamWrapper::$failWithWriteError}: a write error, so that `fwrite()` returns `false`;
 * - {@see PartialWriteStreamWrapper::$failWithWriteException}: an exception from `stream_write()`, so that
 *   `fwrite()` throws;
 * - {@see PartialWriteStreamWrapper::$failWithWriteExceptionAfterShortWrite}: an exception from `stream_write()`
 *   on the write PHP repeats within the same `fwrite()` call after a short write, so that `fwrite()` throws
 *   without reporting the bytes it accepted before the throw;
 * - {@see PartialWriteStreamWrapper::$failWithUnlockException}: an exception from `stream_lock()` on unlocking,
 *   so that `flock()` throws on unlock.
 *
 * When {@see PartialWriteStreamWrapper::$beforeWrite} is set, the stream calls it at the start of every
 * `stream_write()` call, for example to emulate a stream wrapper that logs a message while it is written to.
 */
final class PartialWriteStreamWrapper
{
    public const SCHEME = 'partial-write';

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
     * @var bool Whether the stream reports a write error instead of accepting zero bytes when the capacity is
     * exhausted, so that `fwrite()` returns `false` instead of `0`.
     */
    public bool $failWithWriteError = false;

    /**
     * @var bool Whether the stream throws from `stream_write()` instead of accepting zero bytes when the capacity
     * is exhausted, so that `fwrite()` throws.
     */
    public bool $failWithWriteException = false;

    /**
     * @var bool Whether the stream throws from `stream_write()` on the write PHP repeats within the same
     * `fwrite()` call after a short write, so that `fwrite()` throws without reporting the bytes it accepted
     * before the throw.
     */
    public bool $failWithWriteExceptionAfterShortWrite = false;

    /**
     * @var bool Whether the stream throws from `stream_lock()` on unlocking instead of unlocking it, so that
     * `flock()` throws on unlock.
     */
    public bool $failWithUnlockException = false;

    /**
     * @var callable|null Called at the start of every `stream_write()` call, before the stream accepts or rejects
     * the data.
     */
    public $beforeWrite;

    /**
     * @var bool Whether the stream was closed.
     */
    public bool $closed = false;

    private int $maxBytesPerWrite = PHP_INT_MAX;
    private int $remainingCapacity = PHP_INT_MAX;
    private bool $lastWriteWasShort = false;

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
     * @param int $maxBytesPerWrite The maximum number of bytes the stream accepts per `fwrite()` call.
     * @param int $capacity The total number of bytes the stream accepts before failing all writes.
     *
     * @return resource The opened stream.
     */
    public static function open(int $maxBytesPerWrite = PHP_INT_MAX, int $capacity = PHP_INT_MAX)
    {
        self::$lastOpened = null;

        return fopen(self::uri(), 'wb', false, stream_context_create([
            self::SCHEME => ['maxBytesPerWrite' => $maxBytesPerWrite, 'capacity' => $capacity],
        ]));
    }

    /**
     * Restores the capacity of the stream, emulating a stream that becomes writable again after it stopped
     * accepting data.
     *
     * @param int $capacity The total number of bytes the stream accepts.
     */
    public function refill(int $capacity = PHP_INT_MAX): void
    {
        $this->remainingCapacity = $capacity;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        /** @var array{maxBytesPerWrite?: int, capacity?: int} $config */
        $config = stream_context_get_options($this->context)[self::SCHEME] ?? [];
        $this->maxBytesPerWrite = $config['maxBytesPerWrite'] ?? PHP_INT_MAX;
        $this->remainingCapacity = $config['capacity'] ?? PHP_INT_MAX;
        self::$lastOpened = $this;

        return true;
    }

    /**
     * @return int The number of accepted bytes, or `0` when the data is not accepted, as a non-blocking socket reports.
     */
    public function stream_write(string $data): int
    {
        if ($this->beforeWrite !== null) {
            ($this->beforeWrite)();
        }

        if ($this->lastWriteWasShort) {
            // PHP repeats the write of the remaining data within the same `fwrite()` call after a short write.
            $this->lastWriteWasShort = false;
            if ($this->failWithWriteExceptionAfterShortWrite) {
                throw new RuntimeException('The write failed.');
            }

            return 0;
        }

        if ($this->remainingCapacity === 0) {
            if ($this->failWithWriteException) {
                throw new RuntimeException('The write failed.');
            }

            if ($this->failWithWriteError) {
                return -1;
            }

            return 0;
        }

        $accepted = substr($data, 0, min($this->maxBytesPerWrite, $this->remainingCapacity));
        $this->written .= $accepted;
        $this->remainingCapacity -= strlen($accepted);
        $this->lastWriteWasShort = strlen($accepted) < strlen($data);

        return strlen($accepted);
    }

    public function stream_flush(): void
    {
        // The wrapper writes immediately and has nothing to flush.
    }

    public function stream_lock(int $operation): bool
    {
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
