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
use function is_resource;
use function sprintf;
use function strlen;
use function count;
use function is_string;
use function substr;

use function array_slice;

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
     * @var int The number of the buffered messages covered by the bytes already written to the stream and by
     * {@see StreamTarget::$pendingPayload}. The messages after them are formatted and written by the next export.
     */
    private int $coveredMessages = 0;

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
            $payload = $this->pendingPayload . $this->formatNewMessages();
            $length = strlen($payload);
            $offset = 0;
            while ($offset < $length) {
                $written = fwrite($stream, $offset === 0 ? $payload : substr($payload, $offset, 8192));
                if ($written === 0) {
                    $this->rememberUnwritten($payload, $offset);
                    throw new RuntimeException('Unable to export the log because the stream accepted zero bytes.');
                }
                if ($written === false) {
                    $this->rememberUnwritten($payload, $offset);
                    throw new RuntimeException(sprintf(
                        'Unable to export the log because of an error writing to the stream: %s',
                        error_get_last()['message'] ?? '',
                    ));
                }

                $offset += $written;
            }

            $this->pendingPayload = '';
            $this->coveredMessages = count($this->getMessages());

            // Flushing is best-effort because user-space wrappers can flush without returning a value.
            fflush($stream);

            $this->coveredMessages = 0;
        } finally {
            @flock($stream, LOCK_UN);

            // Close only the stream opened by the target itself.
            if (is_string($this->stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Remembers the bytes that the failed export has not written to the stream yet and the number of the
     * buffered messages covered by the bytes it has written, so the next export resumes from there.
     *
     * @param string $payload The payload the failed export was writing.
     * @param int $offset The number of the payload bytes written before the failure.
     */
    private function rememberUnwritten(string $payload, int $offset): void
    {
        $this->pendingPayload = substr($payload, $offset);
        $this->coveredMessages = count($this->getMessages());
    }

    /**
     * Formats the messages buffered after the failed export, i.e. the messages that are not covered by the
     * bytes already written to the stream and by {@see StreamTarget::$pendingPayload}.
     *
     * @return string The formatted messages, each followed by a line feed.
     */
    private function formatNewMessages(): string
    {
        $formatted = '';

        foreach (array_slice($this->getFormattedMessages(), $this->coveredMessages) as $message) {
            $formatted .= $message . "\n";
        }

        return $formatted;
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
