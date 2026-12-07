<?php

declare(strict_types=1);

namespace Yiisoft\Log\Tests;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use ReflectionClass;
use RuntimeException;
use Yiisoft\Log\Logger;
use Yiisoft\Log\Message;
use Yiisoft\Log\Target;

use function count;
use function is_float;

final class LoggerDestructorTest extends TestCase
{
    private ?Logger $logger = null;

    /**
     * @covers \Yiisoft\Log\Logger::dispatch()
     * @covers \Yiisoft\Log\Logger::__destruct()
     */
    public function testDispatchWithFakeTarget2ThrowExceptionWhenCollect(): void
    {
        $exception = new RuntimeException('some error');
        $message = new Message(LogLevel::INFO, 'test', ['foo' => 'bar']);

        /** @var MockObject|Target $target1 */
        $target1 = $this
            ->getMockBuilder(Target::class)
            ->onlyMethods(['collect'])
            ->getMockForAbstractClass();

        /** @var MockObject|Target $target2 */
        $target2 = $this
            ->getMockBuilder(Target::class)
            ->onlyMethods(['collect'])
            ->getMockForAbstractClass();

        $target1
            ->expects($this->exactly(3))
            ->method('collect')
            ->withConsecutive(
                [$this->equalTo([$message]), $this->equalTo(true)],
                [
                    $this->callback(function ($messages) use ($target1, $exception) {
                        $message = $messages[0] ?? null;
                        $text = 'Unable to send log via ' . $target1::class . ': RuntimeException: some error';
                        return ((is_countable($messages) ? count($messages) : 0) === 1 && $message instanceof Message)
                            && $message->level() === LogLevel::WARNING
                            && $message->message() === $text
                            && is_float($message->context('time'))
                            && $message->context('exception') === $exception;
                    }),
                    $this->equalTo(true),
                ],
                [$this->equalTo([]), $this->equalTo(true)],
            );

        $target2
            ->expects($this->once())
            ->method('collect')
            ->with(
                $this->equalTo([$message]),
                $this->equalTo(true),
            )
            ->will($this->throwException($exception));

        // The logger is stored in a property rather than in a local variable, so that debug extensions
        // (such as Xdebug) do not retain it when a target throws an exception.
        $this->logger = new Logger([
            'fakeTarget1' => $target1,
            'fakeTarget2' => $target2,
        ]);

        $this->setInaccessibleMessages($this->logger, [$message]);
        $this->logger->flush(true);

        // Release the logger to trigger the final flush from its destructor before the mocks are verified.
        $this->logger = null;
    }

    /**
     * Sets an inaccessible object property to a designated value.
     *
     * @param Message[] $messages
     */
    private function setInaccessibleMessages(Logger $logger, array $messages): void
    {
        $property = (new ReflectionClass($logger))->getProperty('messages');
        $property->setAccessible(true);
        $property->setValue($logger, $messages);
    }
}
