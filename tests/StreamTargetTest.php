<?php

declare(strict_types=1);

namespace Yiisoft\Log\Tests;

use PHPUnit\Framework\TestCase;
use InvalidArgumentException;
use Psr\Log\LogLevel;
use RuntimeException;
use Yiisoft\Log\Logger;
use Yiisoft\Log\Message;
use Yiisoft\Log\StreamTarget;
use Yiisoft\Log\Tests\TestAsset\BufferedStreamWrapper;
use Yiisoft\Log\Tests\TestAsset\PartialWriteStreamWrapper;
use Yiisoft\Log\Tests\TestAsset\StreamWrapperWithoutLock;
use Yiisoft\Log\Tests\TestAsset\ThrowingFlushStreamWrapper;
use Yiisoft\Log\Tests\TestAsset\ThrowingLockStreamWrapper;
use Yiisoft\Log\Tests\TestAsset\ThrowingUnlockStreamWrapper;

use function fclose;
use function file_get_contents;
use function fopen;
use function inflate_add;
use function inflate_init;
use function is_resource;
use function mkdir;
use function rename;
use function rewind;
use function rmdir;
use function stream_filter_append;
use function stream_get_contents;
use function stream_get_meta_data;
use function stream_socket_pair;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const PHP_OS_FAMILY;
use const STREAM_FILTER_WRITE;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_INET;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use const ZLIB_ENCODING_RAW;

final class StreamTargetTest extends TestCase
{
    public function testExportWithStringStreamIdentifier(): void
    {
        $target = $this->createStreamTarget('php://output');
        $this->exportStreamTarget($target);
        $this->expectOutputString("[info] message-1\n[debug] message-2\n[error] message-3\n");
    }

    public function testExportWithStreamResource(): void
    {
        $target = $this->createStreamTarget(fopen('php://output', 'w'));
        $this->exportStreamTarget($target);
        $this->expectOutputString("[info] message-1\n[debug] message-2\n[error] message-3\n");
    }

    public function testExportWithStreamWithoutUri(): void
    {
        // `stream_socket_pair()` supports only `STREAM_PF_INET` on Windows and only `STREAM_PF_UNIX` on other platforms.
        $domain = PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX;
        [$stream, $peer] = stream_socket_pair($domain, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertArrayNotHasKey('uri', stream_get_meta_data($stream));
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => "[{$message->level()}] {$message->message()}",
        );
        $messages = [
            new Message(LogLevel::INFO, 'message-1', ['foo' => 'bar']),
            new Message(LogLevel::DEBUG, 'message-2', ['foo' => true]),
            new Message(LogLevel::ERROR, 'message-3', ['foo' => 1]),
        ];

        $target->collect($messages, true);
        $this->assertIsResource($stream, 'The target must not close the stream resource it was given.');
        $target->collect($messages, true);

        $expected = "[info] message-1\n[debug] message-2\n[error] message-3\n";
        fclose($stream);
        $this->assertSame($expected . $expected, stream_get_contents($peer));
        fclose($peer);
    }

    public function testExportFlushesBufferedOutput(): void
    {
        $stream = tmpfile();
        stream_filter_append($stream, 'zlib.deflate', STREAM_FILTER_WRITE, ['window' => -15]);
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => "[{$message->level()}] {$message->message()}",
        );
        $this->exportStreamTarget($target);

        $data = file_get_contents(stream_get_meta_data($stream)['uri']);
        $this->assertSame(
            "[info] message-1\n[debug] message-2\n[error] message-3\n",
            inflate_add(inflate_init(ZLIB_ENCODING_RAW), $data),
        );
        fclose($stream);
    }

    public function testExportIntervalIsRestoredAfterExportThrows(): void
    {
        $stream = fopen('php://memory', 'w+');
        $formattingFails = true;
        $target = new StreamTarget(
            $stream,
            format: static function (Message $message) use (&$formattingFails): string {
                if ($formattingFails) {
                    throw new RuntimeException('Formatting failed.');
                }
                return $message->message();
            },
            exportInterval: 1,
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], false);
            self::fail('Expected formatting to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('Formatting failed.', $exception->getMessage());
        }

        $formattingFails = false;
        $target->collect([new Message(LogLevel::INFO, 'second')], false);
        rewind($stream);
        self::assertSame("first\nsecond\n", stream_get_contents($stream));
        fclose($stream);
    }

    public function testExportClosesStreamWhenFormattingFails(): void
    {
        $target = new StreamTarget(
            PartialWriteStreamWrapper::uri(),
            format: static fn() => throw new RuntimeException('Formatting failed.'),
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected formatting to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('Formatting failed.', $exception->getMessage());
        }

        self::assertTrue(
            PartialWriteStreamWrapper::$lastOpened->closed,
            'The target must close the stream it opened even when the export fails.',
        );
    }

    public function testExportClosesStreamWhenLockFails(): void
    {
        $target = new StreamTarget(
            ThrowingLockStreamWrapper::uri(),
            format: static fn(Message $message) => $message->message(),
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the lock to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('The lock failed.', $exception->getMessage());
        }

        self::assertSame('', ThrowingLockStreamWrapper::$lastOpened->written);
        self::assertTrue(
            ThrowingLockStreamWrapper::$lastOpened->closed,
            'The target must close the stream it opened even when the lock fails.',
        );
    }

    public function testExportReportsLockErrorWhenCleanupFailsToo(): void
    {
        $target = new StreamTarget(
            ThrowingLockStreamWrapper::open(),
            format: static fn(Message $message) => $message->message(),
        );
        ThrowingLockStreamWrapper::$lastOpened->failWithUnlockException = true;

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the lock to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The lock failed.',
                $exception->getMessage(),
                'The locking error must be reported, not the cleanup error that followed it.',
            );
        }

        self::assertSame('', ThrowingLockStreamWrapper::$lastOpened->written);
    }

    public function testExportClosesStreamWhenUnlockFails(): void
    {
        $target = new StreamTarget(
            ThrowingUnlockStreamWrapper::uri(),
            format: static fn(Message $message) => $message->message(),
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the unlock to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('The unlock failed.', $exception->getMessage());
        }

        self::assertSame("first\n", ThrowingUnlockStreamWrapper::$lastOpened->written);
        self::assertTrue(
            ThrowingUnlockStreamWrapper::$lastOpened->closed,
            'The target must close the stream it opened even when the unlock fails.',
        );
    }

    public function testExportReportsFormattingErrorWhenCleanupFailsToo(): void
    {
        $formattingFails = true;
        $target = new StreamTarget(
            PartialWriteStreamWrapper::open(),
            format: static function (Message $message) use (&$formattingFails): string {
                if ($formattingFails) {
                    throw new RuntimeException('Formatting failed.');
                }
                return $message->message();
            },
        );
        PartialWriteStreamWrapper::$lastOpened->failWithUnlockException = true;

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected formatting to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Formatting failed.',
                $exception->getMessage(),
                'The formatting error must be reported, not the cleanup error that followed it.',
            );
        }

        self::assertSame('', PartialWriteStreamWrapper::$lastOpened->written);

        $formattingFails = false;
        PartialWriteStreamWrapper::$lastOpened->failWithUnlockException = false;

        $target->collect([new Message(LogLevel::INFO, 'second')], true);

        self::assertSame(
            "first\nsecond\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'The messages must stay buffered for the next export when formatting fails.',
        );
    }

    public function testExportToStreamWrapperWithoutLock(): void
    {
        $target = new StreamTarget(
            StreamWrapperWithoutLock::open(),
            format: static fn(Message $message) => "[{$message->level()}] {$message->message()}",
        );

        $target->collect(
            [
                new Message(LogLevel::INFO, 'message-1', ['foo' => 'bar']),
                new Message(LogLevel::DEBUG, 'message-2', ['foo' => true]),
                new Message(LogLevel::ERROR, 'message-3', ['foo' => 1]),
            ],
            true,
        );

        $this->assertSame(
            "[info] message-1\n[debug] message-2\n[error] message-3\n",
            StreamWrapperWithoutLock::$lastOpened->written,
        );
    }

    public function testExportWithReopenedStream(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('yiisoft-log-');
        mkdir($directory);
        $logFile = $directory . DIRECTORY_SEPARATOR . 'app.log';
        $rotatedLogFile = $directory . DIRECTORY_SEPARATOR . 'app.log.1';
        $target = new StreamTarget(
            $logFile,
            format: static fn(Message $message) => "[{$message->level()}] {$message->message()}",
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            // Emulate external log rotation.
            rename($logFile, $rotatedLogFile);
            $target->collect([new Message(LogLevel::INFO, 'second')], true);

            $this->assertSame("[info] first\n", file_get_contents($rotatedLogFile));
            $this->assertSame("[info] second\n", file_get_contents($logFile));
        } finally {
            @unlink($logFile);
            @unlink($rotatedLogFile);
            @rmdir($directory);
        }
    }

    public static function dataStreamResourceThatCannotBeReopened(): array
    {
        return [
            'memory' => ['php://memory'],
            'temp' => ['php://temp'],
        ];
    }

    /**
     * @dataProvider dataStreamResourceThatCannotBeReopened
     */
    public function testExportWithStreamResourceThatCannotBeReopened(string $uri): void
    {
        $stream = fopen($uri, 'w+');
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => "[{$message->level()}] {$message->message()}",
        );
        $messages = [
            new Message(LogLevel::INFO, 'message-1', ['foo' => 'bar']),
            new Message(LogLevel::DEBUG, 'message-2', ['foo' => true]),
            new Message(LogLevel::ERROR, 'message-3', ['foo' => 1]),
        ];
        $expected = "[info] message-1\n[debug] message-2\n[error] message-3\n";

        $target->collect($messages, true);
        $target->collect($messages, true);

        $this->assertTrue(is_resource($stream), 'The target must not close the stream resource it was given.');
        rewind($stream);
        $this->assertSame($expected . $expected, stream_get_contents($stream));
    }

    public function testExportThrowExceptionForStreamCannotBeOpened(): void
    {
        $target = $this->createStreamTarget('invalid://uri');
        $this->expectException(RuntimeException::class);
        $this->exportStreamTarget($target);
    }

    public function testExportThrowExceptionForClosedStreamResource(): void
    {
        $stream = fopen('php://output', 'w');
        fclose($stream);
        $target = $this->createStreamTarget($stream);
        $this->expectException(InvalidArgumentException::class);
        $this->exportStreamTarget($target);
    }

    public function errorWritingProvider(): array
    {
        return [
            'input-string' => ['php://input'],
            'input-resource' => [fopen('php://input', 'w')],
            'temp-not-writable' => [fopen('php://temp', 'r')],
            'memory-not-writable' => [fopen('php://memory', 'r')],
        ];
    }

    /**
     * @dataProvider errorWritingProvider
     *
     * @param resource|string $stream
     */
    public function testExportThrowExceptionForErrorWritingToStream($stream): void
    {
        $target = $this->createStreamTarget($stream);
        $this->expectException(RuntimeException::class);
        $this->exportStreamTarget($target);
    }

    public function testExportWithStreamAcceptingPartOfTheDataPerWrite(): void
    {
        $target = new StreamTarget(
            PartialWriteStreamWrapper::open(maxBytesPerWrite: 10),
            format: static fn(Message $message) => "[{$message->level()}] {$message->message()}",
        );

        $target->collect(
            [
                new Message(LogLevel::INFO, 'message-1', ['foo' => 'bar']),
                new Message(LogLevel::DEBUG, 'message-2', ['foo' => true]),
                new Message(LogLevel::ERROR, 'message-3', ['foo' => 1]),
            ],
            true,
        );

        $this->assertSame(
            "[info] message-1\n[debug] message-2\n[error] message-3\n",
            PartialWriteStreamWrapper::$lastOpened->written,
        );
    }

    public function testExportThrowExceptionWhenStreamStopsAcceptingData(): void
    {
        $target = new StreamTarget(
            PartialWriteStreamWrapper::open(maxBytesPerWrite: 10, capacity: 10),
            format: static fn(Message $message) => "[{$message->level()}] {$message->message()}",
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to export the log because the stream accepted zero bytes.');
        $target->collect(
            [
                new Message(LogLevel::INFO, 'message-1', ['foo' => 'bar']),
                new Message(LogLevel::DEBUG, 'message-2', ['foo' => true]),
                new Message(LogLevel::ERROR, 'message-3', ['foo' => 1]),
            ],
            true,
        );
    }

    public function testExportWritesOnlyRemainingBytesAfterPartialWriteFailure(): void
    {
        $stream = PartialWriteStreamWrapper::open(capacity: 3);
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => $message->message(),
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the export to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unable to export the log because the stream accepted zero bytes.',
                $exception->getMessage(),
            );
        }

        self::assertSame('fir', PartialWriteStreamWrapper::$lastOpened->written);

        PartialWriteStreamWrapper::$lastOpened->refill();

        $target->collect([new Message(LogLevel::INFO, 'second')], true);

        self::assertSame(
            "first\nsecond\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'The bytes already written before the failed export must not be written again.',
        );
    }

    public function testExportWritesOnlyRemainingBytesAfterWriteError(): void
    {
        $stream = PartialWriteStreamWrapper::open(capacity: 3);
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => $message->message(),
        );
        PartialWriteStreamWrapper::$lastOpened->failWithWriteError = true;

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the export to fail.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith(
                'Unable to export the log because of an error writing to the stream',
                $exception->getMessage(),
            );
        }

        self::assertSame('fir', PartialWriteStreamWrapper::$lastOpened->written);

        PartialWriteStreamWrapper::$lastOpened->failWithWriteError = false;
        PartialWriteStreamWrapper::$lastOpened->refill();

        $target->collect([new Message(LogLevel::INFO, 'second')], true);

        self::assertSame(
            "first\nsecond\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'The bytes already written before the failed export must not be written again.',
        );
    }

    public function testExportWritesOnlyRemainingBytesAfterWriteException(): void
    {
        $stream = PartialWriteStreamWrapper::open(capacity: 3);
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => $message->message(),
        );
        PartialWriteStreamWrapper::$lastOpened->failWithWriteException = true;

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the export to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('The write failed.', $exception->getMessage());
        }

        self::assertSame('fir', PartialWriteStreamWrapper::$lastOpened->written);

        PartialWriteStreamWrapper::$lastOpened->failWithWriteException = false;
        PartialWriteStreamWrapper::$lastOpened->refill();

        $target->collect([new Message(LogLevel::INFO, 'second')], true);

        self::assertSame(
            "first\nsecond\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'The bytes already written before the failed export must not be written again.',
        );
    }

    /**
     * PHP repeats the write of the remaining data within the same `fwrite()` call after a short write. When the
     * stream throws on that repeat, `fwrite()` throws without reporting the bytes it accepted before, so the target
     * continues from the offset known before the call and writes those bytes again. The repeat is the price of never
     * skipping bytes, because the target cannot know where to continue from.
     */
    public function testExportRepeatsBytesWhenFwriteThrowsAfterShortWrite(): void
    {
        $stream = PartialWriteStreamWrapper::open(capacity: 3);
        PartialWriteStreamWrapper::$lastOpened->failWithWriteExceptionAfterShortWrite = true;
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => $message->message(),
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the export to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('The write failed.', $exception->getMessage());
        }

        self::assertSame('fir', PartialWriteStreamWrapper::$lastOpened->written);

        PartialWriteStreamWrapper::$lastOpened->failWithWriteExceptionAfterShortWrite = false;
        PartialWriteStreamWrapper::$lastOpened->refill();

        $target->collect([new Message(LogLevel::INFO, 'second')], true);

        self::assertSame(
            "firfirst\nsecond\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'fwrite() does not report the bytes it accepted before the throw, so the target cannot skip them.',
        );
    }

    /**
     * @testWith
     * [false, false, "Unable to export the log because the stream accepted zero bytes."]
     * [true, false, "Unable to export the log because of an error writing to the stream"]
     * [false, true, "The write failed."]
     */
    public function testExportWritesPendingBytesOnFinalCallWithoutNewMessages(
        bool $failWithWriteError,
        bool $failWithWriteException,
        string $expectedMessage,
    ): void {
        $stream = PartialWriteStreamWrapper::open(capacity: 3);
        PartialWriteStreamWrapper::$lastOpened->failWithWriteError = $failWithWriteError;
        PartialWriteStreamWrapper::$lastOpened->failWithWriteException = $failWithWriteException;
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => $message->message(),
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the export to fail.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith($expectedMessage, $exception->getMessage());
        }

        self::assertSame('fir', PartialWriteStreamWrapper::$lastOpened->written);

        PartialWriteStreamWrapper::$lastOpened->refill();

        $target->collect([], true);

        self::assertSame(
            "first\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'The final call must write the bytes left by the failed export even when there are no new messages.',
        );
    }

    public function testExportDoesNotTriggerNestedExportWhenMessageIsLoggedDuringRetryOnFinalCall(): void
    {
        $stream = PartialWriteStreamWrapper::open(capacity: 3);
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => $message->message(),
            exportInterval: 1,
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], false);
            self::fail('Expected the export to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unable to export the log because the stream accepted zero bytes.',
                $exception->getMessage(),
            );
        }

        self::assertSame('fir', PartialWriteStreamWrapper::$lastOpened->written);

        PartialWriteStreamWrapper::$lastOpened->refill();

        // The stream logs a message to the target once, while the retry writes the bytes left by the failed export.
        $logged = false;
        PartialWriteStreamWrapper::$lastOpened->beforeWrite = static function () use ($target, &$logged): void {
            if ($logged) {
                return;
            }

            $logged = true;
            $target->collect([new Message(LogLevel::INFO, 'nested')], false);
        };

        $target->collect([], true);

        self::assertSame(
            "first\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'The retry must write the bytes left by the failed export without exporting the message logged during it.',
        );

        $target->collect([], true);

        self::assertSame(
            "first\nnested\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'The message logged during the retry must stay buffered until the next export.',
        );
    }

    public function testExportThrowsAgainWhenFinalCallFailsToWritePendingBytes(): void
    {
        $stream = PartialWriteStreamWrapper::open(capacity: 3);
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => $message->message(),
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the export to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unable to export the log because the stream accepted zero bytes.',
                $exception->getMessage(),
            );
        }

        self::assertSame('fir', PartialWriteStreamWrapper::$lastOpened->written);

        // The stream still accepts nothing, so the final call fails again.
        try {
            $target->collect([], true);
            self::fail('Expected the export to fail again.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unable to export the log because the stream accepted zero bytes.',
                $exception->getMessage(),
            );
        }

        self::assertSame(
            'fir',
            PartialWriteStreamWrapper::$lastOpened->written,
            'The final call must not write anything when the stream still accepts no bytes.',
        );

        PartialWriteStreamWrapper::$lastOpened->refill();

        $target->collect([], true);

        self::assertSame(
            "first\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'The bytes left by the failed exports must stay pending until they are written.',
        );
    }

    public function testExportDoesNotRetryPendingBytesOnNonFinalCallWithoutNewMessages(): void
    {
        $stream = PartialWriteStreamWrapper::open(capacity: 3);
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => $message->message(),
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the export to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unable to export the log because the stream accepted zero bytes.',
                $exception->getMessage(),
            );
        }

        self::assertSame('fir', PartialWriteStreamWrapper::$lastOpened->written);

        PartialWriteStreamWrapper::$lastOpened->refill();

        $target->collect([], false);

        self::assertSame(
            'fir',
            PartialWriteStreamWrapper::$lastOpened->written,
            'A non-final call must not retry the bytes left by the failed export when there are no new messages.',
        );

        $target->collect([], true);

        self::assertSame(
            "first\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'The bytes left by the failed export must be kept until the final call.',
        );
    }

    /**
     * The logger disables a target that throws and does not call it again until the target is enabled, so the bytes
     * left by the failed export stay unwritten that long.
     */
    public function testLoggerDoesNotRetryPendingBytesUntilTargetIsEnabledAgain(): void
    {
        $stream = PartialWriteStreamWrapper::open(capacity: 3);
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => $message->message(),
            exportInterval: 1,
        );
        $logger = new Logger([$target]);

        $logger->info('first');
        $logger->flush();

        self::assertSame('fir', PartialWriteStreamWrapper::$lastOpened->written);
        self::assertFalse($target->isEnabled(), 'The logger must disable the target after the failed export.');

        // The stream accepts data again, but the logger does not call the disabled target.
        PartialWriteStreamWrapper::$lastOpened->refill();
        $logger->flush(true);

        self::assertSame(
            'fir',
            PartialWriteStreamWrapper::$lastOpened->written,
            'The logger must not retry the bytes left by the failed export while the target is disabled.',
        );

        $target->enable();
        $logger->flush(true);

        self::assertSame(
            "first\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'The logger must write the bytes left by the failed export after the target is enabled again.',
        );
    }

    /**
     * The alternative to enabling the target: a direct call to the target does not depend on the target being
     * enabled, because only the logger checks it.
     */
    public function testExportWritesPendingBytesOnFinalCallOfTargetDisabledByLogger(): void
    {
        $stream = PartialWriteStreamWrapper::open(capacity: 3);
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => $message->message(),
            exportInterval: 1,
        );
        $logger = new Logger([$target]);

        $logger->info('first');
        $logger->flush();

        self::assertFalse($target->isEnabled(), 'The logger must disable the target after the failed export.');

        PartialWriteStreamWrapper::$lastOpened->refill();

        $target->collect([], true);

        self::assertSame(
            "first\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'A direct final call must write the bytes left by the failed export while the target is disabled.',
        );
    }

    /**
     * @testWith
     * [false, false, "Unable to export the log because the stream accepted zero bytes."]
     * [true, false, "Unable to export the log because of an error writing to the stream"]
     * [false, true, "The write failed."]
     */
    public function testExportWritesPendingBytesOnNonFinalCallWithNewMessages(
        bool $failWithWriteError,
        bool $failWithWriteException,
        string $expectedMessage,
    ): void {
        $stream = PartialWriteStreamWrapper::open(capacity: 3);
        PartialWriteStreamWrapper::$lastOpened->failWithWriteError = $failWithWriteError;
        PartialWriteStreamWrapper::$lastOpened->failWithWriteException = $failWithWriteException;
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => $message->message(),
            exportInterval: 1,
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], false);
            self::fail('Expected the export to fail.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith($expectedMessage, $exception->getMessage());
        }

        self::assertSame('fir', PartialWriteStreamWrapper::$lastOpened->written);

        PartialWriteStreamWrapper::$lastOpened->refill();

        $target->collect([new Message(LogLevel::INFO, 'second')], false);

        self::assertSame(
            "first\nsecond\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'The export triggered by the interval must write the bytes left by the failed export before new messages.',
        );
    }

    public function testExportUsesTheFirstFormattingAfterPartialWriteFailure(): void
    {
        $stream = PartialWriteStreamWrapper::open(capacity: 3);
        $formatCounts = [];
        $target = new StreamTarget(
            $stream,
            format: static function (Message $message) use (&$formatCounts): string {
                $key = $message->message();
                $formatCounts[$key] = ($formatCounts[$key] ?? 0) + 1;
                return $key . '-' . $formatCounts[$key];
            },
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the export to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unable to export the log because the stream accepted zero bytes.',
                $exception->getMessage(),
            );
        }

        self::assertSame('fir', PartialWriteStreamWrapper::$lastOpened->written);

        PartialWriteStreamWrapper::$lastOpened->refill();

        $target->collect([new Message(LogLevel::INFO, 'second')], true);

        self::assertSame(
            "first-1\nsecond-1\n",
            PartialWriteStreamWrapper::$lastOpened->written,
            'The retry must write the remaining bytes of the first formatting instead of re-formatting the messages.',
        );
        self::assertSame(
            ['first' => 1, 'second' => 1],
            $formatCounts,
            'The retry must not format the message written before the failed export again.',
        );
    }

    public function testExportWritesOnlyNewMessagesAfterFlushFailure(): void
    {
        $target = new StreamTarget(
            ThrowingFlushStreamWrapper::open(flushExceptions: 1),
            format: static fn(Message $message) => $message->message(),
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the flush to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('The flush failed.', $exception->getMessage());
        }

        self::assertSame("first\n", ThrowingFlushStreamWrapper::$lastOpened->written);

        $target->collect([new Message(LogLevel::INFO, 'second')], true);

        self::assertSame(
            "first\nsecond\n",
            ThrowingFlushStreamWrapper::$lastOpened->written,
            'The message written before the failed flush must not be written again.',
        );
    }

    public function testExportUsesTheFirstFormattingAfterFlushFailure(): void
    {
        $formatCounts = [];
        $target = new StreamTarget(
            ThrowingFlushStreamWrapper::open(flushExceptions: 1),
            format: static function (Message $message) use (&$formatCounts): string {
                $key = $message->message();
                $formatCounts[$key] = ($formatCounts[$key] ?? 0) + 1;
                return $key . '-' . $formatCounts[$key];
            },
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the flush to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('The flush failed.', $exception->getMessage());
        }

        self::assertSame("first-1\n", ThrowingFlushStreamWrapper::$lastOpened->written);

        $target->collect([new Message(LogLevel::INFO, 'second')], true);

        self::assertSame(
            "first-1\nsecond-1\n",
            ThrowingFlushStreamWrapper::$lastOpened->written,
            'The retry must not send a new formatting of the message written before the failed flush.',
        );
        self::assertSame(
            ['first' => 1, 'second' => 1],
            $formatCounts,
            'The retry must not format the message written before the failed flush again.',
        );
    }

    public function testExportWritesOnlyNewMessagesAfterUnlockFailure(): void
    {
        $target = new StreamTarget(
            ThrowingUnlockStreamWrapper::open(unlockExceptions: 1),
            format: static fn(Message $message) => $message->message(),
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the unlock to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('The unlock failed.', $exception->getMessage());
        }

        self::assertSame("first\n", ThrowingUnlockStreamWrapper::$lastOpened->written);

        $target->collect([new Message(LogLevel::INFO, 'second')], true);

        self::assertSame(
            "first\nsecond\n",
            ThrowingUnlockStreamWrapper::$lastOpened->written,
            'The message written before the failed unlock must not be written again.',
        );
    }

    public function testExportReportsWriteErrorWhenCleanupFailsToo(): void
    {
        $target = new StreamTarget(
            PartialWriteStreamWrapper::open(capacity: 3),
            format: static fn(Message $message) => $message->message(),
        );
        PartialWriteStreamWrapper::$lastOpened->failWithUnlockException = true;

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the export to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unable to export the log because the stream accepted zero bytes.',
                $exception->getMessage(),
                'The write error must be reported, not the cleanup error that followed it.',
            );
        }

        self::assertSame('fir', PartialWriteStreamWrapper::$lastOpened->written);
    }

    /**
     * @testWith
     * [true]
     * [false]
     */
    public function testExportFlushesBeforeUnlockWhenWriteFails(bool $targetOpensStream): void
    {
        $stream = $targetOpensStream ? BufferedStreamWrapper::uri() : BufferedStreamWrapper::open(capacity: 3);
        $target = new StreamTarget(
            $stream,
            format: static fn(Message $message) => $message->message(),
        );

        try {
            $target->collect([new Message(LogLevel::INFO, 'first')], true);
            self::fail('Expected the export to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unable to export the log because the stream accepted zero bytes.',
                $exception->getMessage(),
            );
        }

        $wrapper = BufferedStreamWrapper::$lastOpened;
        self::assertSame(
            'fir',
            $wrapper->flushed,
            'The data the stream accepted before the write failed must be flushed.',
        );
        self::assertSame(
            'fir',
            $wrapper->flushedWhenUnlocked,
            'The data the stream accepted before the write failed must be flushed before the stream is unlocked.',
        );
    }

    public function testExportReportsWriteErrorWhenFlushFailsToo(): void
    {
        $target = new StreamTarget(
            BufferedStreamWrapper::open(capacity: 3),
            format: static fn(Message $message) => $message->message(),
        );
        BufferedStreamWrapper::$lastOpened->failWithFlushException = true;

        try {
            try {
                $target->collect([new Message(LogLevel::INFO, 'first')], true);
                self::fail('Expected the export to fail.');
            } catch (RuntimeException $exception) {
                self::assertSame(
                    'Unable to export the log because the stream accepted zero bytes.',
                    $exception->getMessage(),
                    'The write error must be reported, not the flush error that followed it.',
                );
            }

            self::assertSame(
                1,
                BufferedStreamWrapper::$lastOpened->flushAttempts,
                'The target must try to flush the data the stream accepted before the write failed.',
            );
            self::assertSame(
                'fir',
                BufferedStreamWrapper::$lastOpened->buffered,
                'The data the stream accepted must stay in its buffer because the flush failed.',
            );
        } finally {
            BufferedStreamWrapper::$lastOpened->failWithFlushException = false;
        }
    }

    public function testSetLevelsViaConstructor(): void
    {
        $target = new StreamTarget('php://output', [LogLevel::ERROR, LogLevel::INFO]);
        $target->setFormat(static fn(Message $message) => "[{$message->level()}] {$message->message()}");

        $target->collect(
            [
                new Message(LogLevel::INFO, 'message-1', ['foo' => 'bar']),
                new Message(LogLevel::DEBUG, 'message-2', ['foo' => true]),
                new Message(LogLevel::ERROR, 'message-3', ['foo' => 1]),
            ],
            true,
        );

        $this->expectOutputString("[info] message-1\n[error] message-3\n");
    }

    /**
     * @param resource|string $stream
     */
    private function createStreamTarget($stream): StreamTarget
    {
        $target = new StreamTarget($stream);
        $target->setFormat(static fn(Message $message) => "[{$message->level()}] {$message->message()}");
        return $target;
    }

    private function exportStreamTarget(StreamTarget $target): void
    {
        $target->collect(
            [
                new Message(LogLevel::INFO, 'message-1', ['foo' => 'bar']),
                new Message(LogLevel::DEBUG, 'message-2', ['foo' => true]),
                new Message(LogLevel::ERROR, 'message-3', ['foo' => 1]),
            ],
            true,
        );
    }
}
