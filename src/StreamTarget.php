<?php

declare(strict_types=1);

namespace Yiisoft\Log;

use InvalidArgumentException;
use RuntimeException;
use Psr\Log\LogLevel;

use function error_get_last;
use function fclose;
use function fflush;
use function flock;
use function fopen;
use function fwrite;
use function get_resource_type;
use function is_callable;
use function is_object;
use function is_resource;
use function sprintf;
use function stream_get_meta_data;
use function strlen;
use function substr;

use function is_string;

use const LOCK_EX;
use const LOCK_UN;

/**
 * StreamTarget is the log target that writes to the specified output stream.
 */
final class StreamTarget extends Target
{
    /**
     * @param resource|string $stream A string stream identifier or a stream resource. The identifier is reopened
     * on every export, while the resource is left open and is reused for every export. A resource shared between
     * processes must have a single writer.
     * @param string[] $levels The {@see LogLevel log message levels} that this target is interested in.
     * @param string[] $categories The log message categories that this target is interested in.
     * @param string[] $exceptCategories The log message categories that this target is NOT interested in.
     * @param callable|null $format A PHP callable that returns a string representation of the log message.
     * @param callable|null $prefix A PHP callable that returns a string to be prefixed to every exported message.
     * @param string|null $timestampFormat The date format for the log timestamp.
     * @param int $exportInterval How many messages should be accumulated before they are exported.
     * @param bool|callable $enabled Whether this target is enabled, or a PHP callable that returns a boolean.
     */
    public function __construct(
        private $stream = 'php://stdout',
        array $levels = [],
        array $categories = [],
        array $exceptCategories = [],
        ?callable $format = null,
        ?callable $prefix = null,
        ?string $timestampFormat = null,
        int $exportInterval = self::DEFAULT_EXPORT_INTERVAL,
        bool|callable $enabled = true,
    ) {
        parent::__construct($levels, $categories, $exceptCategories, $format, $prefix, $timestampFormat, $exportInterval, $enabled);
    }

    protected function export(): void
    {
        $stream = $this->createStream();

        // Locking is best-effort: `flock()` returns `false` for streams that do not support locking and emits
        // a warning for user-space stream wrappers without `stream_lock()`, so the warning is suppressed.
        @flock($stream, LOCK_EX);

        try {
            $payload = $this->formatMessages("\n");
            $length = strlen($payload);
            $offset = 0;
            while ($offset < $length) {
                $written = fwrite($stream, $offset === 0 ? $payload : substr($payload, $offset, 8192));
                if ($written === 0) {
                    throw new RuntimeException('Unable to export the log because the stream accepted zero bytes.');
                }
                if ($written === false) {
                    throw new RuntimeException(sprintf(
                        'Unable to export the log because of an error writing to the stream: %s',
                        error_get_last()['message'] ?? '',
                    ));
                }

                $offset += $written;
            }

            // The stream accepted the full batch. A flush failure leaves delivery uncertain.
            $this->clearExportedMessages();
            if (!fflush($stream)) {
                // Reading metadata can warn when a write-only wrapper omits stream_eof().
                $metadata = @stream_get_meta_data($stream);
                $wrapper = $metadata['wrapper_data'] ?? null;
                // PHP also returns false for user-space wrappers that omit the optional stream_flush() method.
                if (!is_object($wrapper) || is_callable([$wrapper, 'stream_flush'])) {
                    throw new RuntimeException('Unable to flush the log stream.');
                }
            }
        } finally {
            @flock($stream, LOCK_UN);

            // Close only the stream opened by the target itself.
            if (is_string($this->stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Check and create a stream resource.
     *
     * @throws RuntimeException if the stream cannot be opened.
     * @throws InvalidArgumentException if the stream is invalid.
     *
     * @return resource The stream resource.
     */
    private function createStream()
    {
        $stream = $this->stream;

        if (is_string($stream)) {
            $stream = @fopen($stream, 'ab');
            if ($stream === false) {
                throw new RuntimeException(sprintf(
                    'The "%s" stream cannot be opened.',
                    (string) $this->stream,
                ));
            }
        }

        /** @psalm-suppress DocblockTypeContradiction */
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException(sprintf(
                'Invalid stream provided. It must be a string stream identifier or a stream resource, "%s" received.',
                get_debug_type($stream),
            ));
        }

        return $stream;
    }
}
