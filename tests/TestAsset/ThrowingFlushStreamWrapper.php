<?php

declare(strict_types=1);

namespace Yiisoft\Log\Tests\TestAsset;

use RuntimeException;

use function fopen;
use function in_array;
use function strlen;
use function stream_context_create;
use function stream_context_get_options;
use function stream_get_wrappers;
use function stream_wrapper_register;

/**
 * Emulates a stream that throws from `stream_flush()` the given number of times, so that `fflush()` throws
 * after the stream has already accepted the data. The accepted data is accumulated in
 * {@see ThrowingFlushStreamWrapper::$written} of the {@see ThrowingFlushStreamWrapper::$lastOpened} wrapper
 * instance.
 */
final class ThrowingFlushStreamWrapper
{
    public const SCHEME = 'throwing-flush';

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

    private int $remainingFlushExceptions = 0;

    /**
     * @param int $flushExceptions The number of times the flush throws before it succeeds.
     *
     * @return resource The opened stream.
     */
    public static function open(int $flushExceptions)
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }

        self::$lastOpened = null;

        return fopen(self::SCHEME . '://stream', 'wb', false, stream_context_create([
            self::SCHEME => ['flushExceptions' => $flushExceptions],
        ]));
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        /** @var array{flushExceptions?: int} $config */
        $config = stream_context_get_options($this->context)[self::SCHEME] ?? [];
        $this->remainingFlushExceptions = $config['flushExceptions'] ?? 0;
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
        if ($this->remainingFlushExceptions > 0) {
            $this->remainingFlushExceptions--;
            throw new RuntimeException('The flush failed.');
        }

        return true;
    }

    public function stream_lock(int $operation): bool
    {
        return true;
    }

    public function stream_close(): void {}
}
