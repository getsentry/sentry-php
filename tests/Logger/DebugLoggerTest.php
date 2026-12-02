<?php

declare(strict_types=1);

namespace Sentry\Tests\Logger;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Sentry\Logger\DebugLogger;

final class DebugLoggerTest extends TestCase
{
    /**
     * @dataProvider logDataProvider
     *
     * @param mixed $level
     */
    public function testLog($level, string $expectedMessage): void
    {
        $logger = new class extends DebugLogger {
            /**
             * @var string[]
             */
            public $messages = [];

            public function write(string $message): void
            {
                $this->messages[] = $message;
            }
        };

        $logger->log($level, 'foo');

        $this->assertSame([$expectedMessage], $logger->messages);
    }

    public static function logDataProvider(): \Generator
    {
        yield 'string level' => [
            LogLevel::INFO,
            "sentry/sentry: [info] foo []\n",
        ];

        yield 'non-stringable level' => [
            ['info'],
            "sentry/sentry: [array] foo []\n",
        ];
    }
}
