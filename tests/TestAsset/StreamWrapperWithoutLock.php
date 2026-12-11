<?php

declare(strict_types=1);

namespace Yiisoft\Log\Tests\TestAsset;

use function fopen;
use function in_array;
use function stream_get_wrappers;
use function stream_wrapper_register;
use function strlen;

/**
 * A user-space stream wrapper that accumulates the written data in memory and deliberately does not implement
 * {@see https://www.php.net/manual/en/streamwrapper.stream-lock.php stream_lock()}, so that `flock()` on its streams
 * emits an `E_WARNING`.
 */
final class StreamWrapperWithoutLock
{
    public const SCHEME = 'stream-without-lock';

    /**
     * @var resource|null The stream context. Assigned by PHP before the stream is opened.
     */
    public $context;

    /**
     * @var self|null The wrapper instance of the most recently opened stream.
     */
    public static ?self $lastOpened = null;

    /**
     * @var string The data written to the stream.
     */
    public string $written = '';

    /**
     * @return resource The opened stream.
     */
    public static function open()
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }

        self::$lastOpened = null;

        return fopen(self::SCHEME . '://stream', 'wb');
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
}
