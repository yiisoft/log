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

use const LOCK_UN;

/**
 * Emulates a stream that throws from `stream_lock()` the given number of times when the stream is unlocked, so that
 * `flock()` throws after the stream has already accepted the data. The accepted data is accumulated in
 * {@see ThrowingUnlockStreamWrapper::$written} of the {@see ThrowingUnlockStreamWrapper::$lastOpened} wrapper
 * instance.
 */
final class ThrowingUnlockStreamWrapper
{
    public const SCHEME = 'throwing-unlock';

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

    private int $remainingUnlockExceptions = 0;

    /**
     * @param int $unlockExceptions The number of times the unlock throws before it succeeds.
     *
     * @return resource The opened stream.
     */
    public static function open(int $unlockExceptions)
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }

        self::$lastOpened = null;

        return fopen(self::SCHEME . '://stream', 'wb', false, stream_context_create([
            self::SCHEME => ['unlockExceptions' => $unlockExceptions],
        ]));
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        /** @var array{unlockExceptions?: int} $config */
        $config = stream_context_get_options($this->context)[self::SCHEME] ?? [];
        $this->remainingUnlockExceptions = $config['unlockExceptions'] ?? 0;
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
        if ($operation === LOCK_UN && $this->remainingUnlockExceptions > 0) {
            $this->remainingUnlockExceptions--;
            throw new RuntimeException('The unlock failed.');
        }

        return true;
    }

    public function stream_close(): void {}
}
