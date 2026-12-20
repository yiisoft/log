<?php

declare(strict_types=1);

namespace Yiisoft\Log\Tests\TestAsset;

use RuntimeException;

use function fopen;
use function in_array;
use function stream_context_create;
use function stream_context_get_options;
use function stream_get_wrappers;
use function stream_wrapper_register;
use function strlen;
use function substr;

use const LOCK_UN;
use const PHP_INT_MAX;

/**
 * Emulates a stream that keeps the accepted data in a buffer until the stream is flushed and stops accepting data
 * when the given capacity is exhausted, so that a single `fwrite()` call returns a short count and the next one
 * returns zero.
 *
 * The buffer is moved to the destination by `stream_flush()` only, as in a wrapper that writes to the destination on
 * flush only. The data flushed by the moment the stream was unlocked for the last time is recorded in
 * {@see BufferedStreamWrapper::$flushedWhenUnlocked}, so a test can tell whether the data was flushed before the
 * lock was released. The number of flush attempts, including those that threw, is recorded in
 * {@see BufferedStreamWrapper::$flushAttempts}.
 *
 * The capacity is taken from the `capacity` context option and is three when the option is not set, for example in
 * a stream opened with {@see BufferedStreamWrapper::uri()}, so that the stream accepts `fir` of `first\n`.
 */
final class BufferedStreamWrapper
{
    public const SCHEME = 'buffered';

    /**
     * @var resource|null The stream context. Assigned by PHP before the stream is opened.
     */
    public $context;

    /**
     * @var self|null The wrapper instance of the most recently opened stream.
     */
    public static ?self $lastOpened = null;

    /**
     * @var string The data the stream accepted and did not flush yet.
     */
    public string $buffered = '';

    /**
     * @var string The data the stream flushed to the destination.
     */
    public string $flushed = '';

    /**
     * @var string The data flushed by the moment the stream was unlocked for the last time.
     */
    public string $flushedWhenUnlocked = '';

    /**
     * @var int The number of flush attempts, including those that threw.
     */
    public int $flushAttempts = 0;

    /**
     * @var bool Whether the stream throws from `stream_flush()` instead of flushing the buffer, so that `fflush()`
     * and `fclose()` throw.
     */
    public bool $failWithFlushException = false;

    private int $remainingCapacity = PHP_INT_MAX;

    /**
     * @param int $capacity The total number of bytes the stream accepts before it stops accepting data.
     *
     * @return resource The opened stream.
     */
    public static function open(int $capacity)
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }

        self::$lastOpened = null;

        return fopen(self::SCHEME . '://stream', 'wb', false, stream_context_create([
            self::SCHEME => ['capacity' => $capacity],
        ]));
    }

    /**
     * Registers the stream wrapper, when it is not registered yet, and returns the URI to open a stream that accepts
     * three bytes.
     */
    public static function uri(): string
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }

        return self::SCHEME . '://stream';
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        /** @var array{capacity?: int} $config */
        $config = stream_context_get_options($this->context)[self::SCHEME] ?? [];
        $this->remainingCapacity = $config['capacity'] ?? 3;
        self::$lastOpened = $this;

        return true;
    }

    public function stream_write(string $data): int
    {
        $accepted = substr($data, 0, $this->remainingCapacity);
        $this->buffered .= $accepted;
        $this->remainingCapacity -= strlen($accepted);

        return strlen($accepted);
    }

    public function stream_flush(): bool
    {
        $this->flushAttempts++;

        if ($this->failWithFlushException) {
            throw new RuntimeException('The flush failed.');
        }

        $this->flushed .= $this->buffered;
        $this->buffered = '';

        return true;
    }

    public function stream_lock(int $operation): bool
    {
        if ($operation === LOCK_UN) {
            $this->flushedWhenUnlocked = $this->flushed;
        }

        return true;
    }
}
