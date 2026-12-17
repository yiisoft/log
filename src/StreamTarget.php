<?php

declare(strict_types=1);

namespace Yiisoft\Log;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Psr\Log\LogLevel;

use function error_get_last;
use function fclose;
use function fflush;
use function flock;
use function fopen;
use function fwrite;
use function get_resource_type;
use function is_resource;
use function is_string;
use function sprintf;
use function strlen;
use function substr;

use const LOCK_EX;
use const LOCK_UN;

/**
 * StreamTarget is the log target that writes to the specified output stream.
 */
final class StreamTarget extends Target
{
    /**
     * @var string The bytes of the formatted messages that a failed export has not written to the stream yet.
     * The next export writes them as is, so the bytes sent to the stream do not depend on what the format
     * callable returns for the messages they were formatted from.
     */
    private string $pendingPayload = '';

    /**
     * @var Throwable|null The error of the export that failed after the messages were formatted. Such an export
     * takes the messages from the buffer, because they are either written to the stream or kept as the bytes of
     * {@see StreamTarget::$pendingPayload}, so {@see StreamTarget::collect()} throws the error afterwards.
     */
    private ?Throwable $exportError = null;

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

    /**
     * Throws the error of the export that failed after the messages were formatted. By that time the messages are
     * already taken from the buffer: the bytes that were not written are written by the next export, and the final
     * call writes them even when there are no messages to export.
     *
     * @inheritdoc
     */
    public function collect(array $messages, bool $final): void
    {
        parent::collect($messages, $final);

        if ($final && $this->exportError === null && $this->pendingPayload !== '') {
            // The parent did not export because there were no messages, but the previous export left bytes unwritten.
            $this->export();
        }

        $exportError = $this->exportError;
        $this->exportError = null;

        if ($exportError !== null) {
            throw $exportError;
        }
    }

    protected function export(): void
    {
        $stream = $this->createStream();

        // Locking is best-effort: `flock()` returns `false` for streams that do not support locking and emits
        // a warning for user-space stream wrappers without `stream_lock()`, so the warning is suppressed.
        try {
            @flock($stream, LOCK_EX);
        } catch (Throwable $e) {
            try {
                $this->closeStream($stream);
            } catch (Throwable) {
                // The locking error is reported instead of the cleanup one.
            }

            throw $e;
        }

        try {
            $payload = $this->pendingPayload . $this->formatMessages("\n");
        } catch (Throwable $e) {
            try {
                $this->closeStream($stream);
            } catch (Throwable) {
                // The formatting error is reported instead of the cleanup one.
            }

            throw $e;
        }

        $this->exportError = null;
        try {
            $this->write($stream, $payload);
        } catch (Throwable $e) {
            $this->exportError = $e;
        }
        try {
            $this->closeStream($stream);
        } catch (Throwable $e) {
            $this->exportError ??= $e;
        }
    }

    /**
     * Writes the payload to the stream and flushes it. When the stream does not accept the whole payload, the
     * bytes that were not written are kept as the pending payload for the next export.
     *
     * @param resource $stream The stream to write to.
     * @param string $payload The bytes to write.
     *
     * @throws Throwable When the stream does not accept the whole payload or flushing fails.
     */
    private function write($stream, string $payload): void
    {
        $length = strlen($payload);
        $offset = 0;
        while ($offset < $length) {
            try {
                $written = fwrite($stream, $offset === 0 ? $payload : substr($payload, $offset, 8192));
            } catch (Throwable $e) {
                $this->pendingPayload = substr($payload, $offset);
                throw $e;
            }

            if ($written === 0) {
                $this->pendingPayload = substr($payload, $offset);
                throw new RuntimeException('Unable to export the log because the stream accepted zero bytes.');
            }
            if ($written === false) {
                $this->pendingPayload = substr($payload, $offset);
                throw new RuntimeException(sprintf(
                    'Unable to export the log because of an error writing to the stream: %s',
                    error_get_last()['message'] ?? '',
                ));
            }

            $offset += $written;
        }

        $this->pendingPayload = '';

        // Flushing is best-effort because user-space wrappers can flush without returning a value.
        fflush($stream);
    }

    /**
     * Unlocks the stream and closes it when the target opened the stream itself.
     *
     * @param resource $stream The stream to close.
     */
    private function closeStream($stream): void
    {
        try {
            // Locking is best-effort: `flock()` returns `false` for streams that do not support locking and emits
            // a warning for user-space stream wrappers without `stream_lock()`, so the warning is suppressed.
            @flock($stream, LOCK_UN);
        } finally {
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
