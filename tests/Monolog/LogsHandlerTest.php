<?php

declare(strict_types=1);

namespace Sentry\Tests\Monolog;

use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel as PsrLogLevel;
use Sentry\ClientBuilder;
use Sentry\Logs\Log;
use Sentry\Logs\LogLevel;
use Sentry\Logs\Logs;
use Sentry\Monolog\LogsHandler;
use Sentry\SentrySdk;
use Sentry\Tests\StubTransport;

final class LogsHandlerTest extends TestCase
{
    protected function setUp(): void
    {
        Logs::getInstance()->flush();
        $client = ClientBuilder::create([
            'before_send' => static function () {
                return null; // we don't need to send the event, we are just testing the Monolog handler
            },
        ])->getClient();

        SentrySdk::init($client);
    }

    /**
     * @dataProvider handleDataProvider
     */
    public function testHandle($record, Log $expectedLog): void
    {
        $handler = new LogsHandler();
        $handler->handle($record);

        $logs = Logs::getInstance()->aggregator()->all();

        $this->assertCount(1, $logs);

        $log = $logs[0];

        $this->assertEquals($expectedLog->getBody(), $log->getBody());
        $this->assertEquals($expectedLog->getLevel(), $log->getLevel());
        $this->assertEquals(
            $expectedLog->attributes()->toSimpleArray(),
            array_filter(
                $log->attributes()->toSimpleArray(),
                static function (string $key): bool {
                    // We are not testing Sentry's own attributes here, only the ones the user supplied so filter them out of the expected attributes
                    return strpos($key, 'sentry.') !== 0 && $key !== 'server.address';
                },
                \ARRAY_FILTER_USE_KEY
            )
        );
    }

    /**
     * @dataProvider monologLegacyLevelDataProvider
     */
    public function testFiltersAndMapsUsingLegacyMonologThreshold(int $threshold, int $recordLevel, int $expectedCount, ?LogLevel $expectedMappedLevel): void
    {
        $handler = new LogsHandler($threshold);
        $handler->handle(RecordFactory::create('foo bar', $recordLevel, 'channel.foo', [], []));

        $logs = Logs::getInstance()->aggregator()->all();
        $this->assertCount($expectedCount, $logs);

        if ($expectedMappedLevel !== null) {
            $this->assertEquals($expectedMappedLevel, $logs[0]->getLevel());
        }
    }

    /**
     * @dataProvider monologLevelDataProvider
     */
    public function testFiltersAndMapsUsingMonologEnumThreshold($threshold, $recordLevel, int $expectedCount, ?LogLevel $expectedMappedLevel): void
    {
        if (!class_exists(Level::class)) {
            $this->markTestSkipped('Test only works for Monolog >= 3');
        }

        $this->assertInstanceOf(Level::class, $threshold);
        $this->assertInstanceOf(Level::class, $recordLevel);

        $handler = new LogsHandler($threshold);
        $handler->handle(RecordFactory::create('foo bar', $recordLevel->value, 'channel.foo', [], []));

        $logs = Logs::getInstance()->aggregator()->all();
        $this->assertCount($expectedCount, $logs);

        if ($expectedMappedLevel !== null) {
            $this->assertEquals($expectedMappedLevel, $logs[0]->getLevel());
        }
    }

    /**
     * @dataProvider stringLevelDataProvider
     */
    public function testFiltersAndMapsUsingStringThreshold(string $threshold, int $recordLevel, int $expectedCount, ?LogLevel $expectedMappedLevel): void
    {
        $handler = new LogsHandler($threshold);
        $handler->handle(RecordFactory::create('foo bar', $recordLevel, 'channel.foo', [], []));

        $logs = Logs::getInstance()->aggregator()->all();
        $this->assertCount($expectedCount, $logs);

        if ($expectedMappedLevel !== null) {
            $this->assertEquals($expectedMappedLevel, $logs[0]->getLevel());
        }
    }

    public function testInvalidStringThresholdThrowsInvalidArgumentException(): void
    {
        if (Logger::API < 2) {
            $this->markTestSkipped('Monolog 1.x does not validate unknown log level strings.');
        }

        $this->expectException(InvalidArgumentException::class);

        /** @phpstan-ignore argument.type */
        new LogsHandler('invalid-level');
    }

    public function testSkipsRecordsContainingThrowableExceptionContext(): void
    {
        $handler = new LogsHandler(LogLevel::debug(), false);

        $this->assertFalse($handler->handle(RecordFactory::create(
            'Unhandled error',
            Logger::ERROR,
            'channel.foo',
            ['exception' => new \RuntimeException('boom')],
            []
        )));
        $this->assertSame([], Logs::getInstance()->aggregator()->all());
    }

    public function testAppliesMonologProcessors(): void
    {
        $handler = new LogsHandler();
        $handler->pushProcessor(static function ($record) {
            $record['extra'] = array_merge($record['extra'], ['processed' => 'yes']);

            return $record;
        });

        $handler->handle(RecordFactory::create('Processed log', Logger::INFO, 'channel.foo', [], []));

        $logs = Logs::getInstance()->aggregator()->all();
        $this->assertCount(1, $logs);
        $this->assertSame('yes', $logs[0]->attributes()->toSimpleArray()['processed'] ?? null);
    }

    public function testLogsHandlerDestructor(): void
    {
        $transport = new StubTransport();
        $client = ClientBuilder::create([
        ])->setTransport($transport)
            ->getClient();

        SentrySdk::init($client);

        $this->handleLogAndDrop();

        $this->assertCount(1, StubTransport::$events);
        $this->assertSame('I was dropped :(', StubTransport::$events[0]->getLogs()[0]->getBody());
    }

    private function handleLogAndDrop(): void
    {
        $handler = new LogsHandler();
        $handler->handle(RecordFactory::create('I was dropped :(', Logger::INFO, 'chanel.foo', [], []));
    }

    public function testOriginTagAppliedWithHandler(): void
    {
        $handler = new LogsHandler(LogLevel::warn());
        $handler->handle(RecordFactory::create('with origin', Logger::WARNING, 'channel.foo', [], []));

        $logs = Logs::getInstance()->aggregator()->all();
        $this->assertCount(1, $logs);
        $log = $logs[0];
        $this->assertArrayHasKey('sentry.origin', $log->attributes()->toSimpleArray());
        $this->assertSame('auto.log.monolog', $log->attributes()->toSimpleArray()['sentry.origin']);
    }

    public function testChannelNotIncludedByDefault(): void
    {
        $handler = new LogsHandler();
        $handler->handle(RecordFactory::create('without channel', Logger::WARNING, 'channel.foo', [], []));

        $logs = Logs::getInstance()->aggregator()->all();
        $this->assertCount(1, $logs);
        $log = $logs[0];
        $this->assertArrayNotHasKey('channel', $log->attributes()->toSimpleArray());
    }

    public function testChannelIncludedWhenEnabled(): void
    {
        $handler = new LogsHandler(LogLevel::warn(), true, true);
        $handler->handle(RecordFactory::create('with channel', Logger::WARNING, 'channel.foo', [], []));

        $logs = Logs::getInstance()->aggregator()->all();
        $this->assertCount(1, $logs);
        $log = $logs[0];
        $this->assertArrayHasKey('channel', $log->attributes()->toSimpleArray());
        $this->assertSame('channel.foo', $log->attributes()->toSimpleArray()['channel']);
    }

    public function testPlaceholdersAreReplacedAndSentAsTemplate(): void
    {
        $handler = new LogsHandler();
        $handler->handle(RecordFactory::create(
            'Answered {count} phases, from {first} to {last}, failed with {error}',
            Logger::INFO,
            'channel.foo',
            ['count' => 3, 'first' => 'new', 'last' => new \stdClass(), 'error' => new \Exception('failed'), 'other' => 'value'],
            []
        ));

        $logs = Logs::getInstance()->aggregator()->all();
        $this->assertCount(1, $logs);

        $attributes = $logs[0]->attributes()->toSimpleArray();

        // An object without a text form keeps its placeholder, an exception is shown by its class name and message
        $this->assertSame('Answered 3 phases, from new to {last}, failed with Exception: failed', $logs[0]->getBody());
        $this->assertSame('Answered {count} phases, from {first} to {last}, failed with {error}', $attributes['sentry.message.template']);
        $this->assertSame(3, $attributes['sentry.message.parameter.count']);
        $this->assertSame('new', $attributes['sentry.message.parameter.first']);
        $this->assertArrayNotHasKey('sentry.message.parameter.last', $attributes);
        $this->assertSame('Exception: failed', $attributes['sentry.message.parameter.error']);
        $this->assertArrayNotHasKey('sentry.message.parameter.other', $attributes);

        // The context is still sent as attributes
        $this->assertSame(3, $attributes['count']);
        $this->assertSame('value', $attributes['other']);
    }

    public function testStringablePlaceholderValuesAreReplaced(): void
    {
        $handler = new LogsHandler();
        $handler->handle(RecordFactory::create(
            'Matched route "{route}" for {user}',
            Logger::INFO,
            'channel.foo',
            [
                'route' => new class {
                    public function __toString(): string
                    {
                        return 'home';
                    }
                },
                'user' => null,
            ],
            []
        ));

        $logs = Logs::getInstance()->aggregator()->all();
        $this->assertCount(1, $logs);

        $attributes = $logs[0]->attributes()->toSimpleArray();

        $this->assertSame('Matched route "home" for ', $logs[0]->getBody());
        $this->assertSame('home', $attributes['sentry.message.parameter.route']);
        $this->assertSame('', $attributes['sentry.message.parameter.user']);
    }

    public function testPlaceholderInAValueIsNotReplacedAgain(): void
    {
        $handler = new LogsHandler();
        $handler->handle(RecordFactory::create('Hello {a} and {b}', Logger::INFO, 'channel.foo', ['a' => '{b}', 'b' => 'X'], []));

        $logs = Logs::getInstance()->aggregator()->all();
        $this->assertCount(1, $logs);

        $attributes = $logs[0]->attributes()->toSimpleArray();

        $this->assertSame('Hello {b} and X', $logs[0]->getBody());
        $this->assertSame('{b}', $attributes['sentry.message.parameter.a']);
        $this->assertSame('X', $attributes['sentry.message.parameter.b']);
    }

    public function testNoTemplateIsSentWithoutPlaceholderValues(): void
    {
        $handler = new LogsHandler();
        $handler->handle(RecordFactory::create('Nothing to {replace}', Logger::INFO, 'channel.foo', ['other' => 'value'], []));

        $logs = Logs::getInstance()->aggregator()->all();
        $this->assertCount(1, $logs);

        $attributes = $logs[0]->attributes()->toSimpleArray();

        $this->assertSame('Nothing to {replace}', $logs[0]->getBody());
        $this->assertArrayNotHasKey('sentry.message.template', $attributes);
    }

    public function testOriginTagNotAppliedWhenUsingDirectly(): void
    {
        \Sentry\logger()->info('No origin attribute');

        $logs = Logs::getInstance()->aggregator()->all();
        $this->assertCount(1, $logs);
        $log = $logs[0];
        $this->assertSame('No origin attribute', $log->getBody());
        $this->assertArrayNotHasKey('sentry.origin', $log->attributes()->toSimpleArray());
    }

    public static function handleDataProvider(): iterable
    {
        yield [
            RecordFactory::create(
                'foo bar',
                Logger::DEBUG,
                'channel.foo',
                [],
                []
            ),
            new Log(123, 'abc', LogLevel::debug(), 'foo bar'),
        ];

        yield [
            RecordFactory::create(
                'foo bar',
                Logger::INFO,
                'channel.foo',
                [],
                []
            ),
            new Log(123, 'abc', LogLevel::info(), 'foo bar'),
        ];

        yield [
            RecordFactory::create(
                'foo bar',
                Logger::NOTICE,
                'channel.foo',
                [],
                []
            ),
            new Log(123, 'abc', LogLevel::info(), 'foo bar'),
        ];

        yield [
            RecordFactory::create(
                'foo bar',
                Logger::WARNING,
                'channel.foo',
                [],
                []
            ),
            new Log(123, 'abc', LogLevel::warn(), 'foo bar'),
        ];

        yield [
            RecordFactory::create(
                'foo bar',
                Logger::ERROR,
                'channel.foo',
                [],
                []
            ),
            new Log(123, 'abc', LogLevel::error(), 'foo bar'),
        ];

        yield [
            RecordFactory::create(
                'foo bar',
                Logger::CRITICAL,
                'channel.foo',
                [],
                []
            ),
            new Log(123, 'abc', LogLevel::fatal(), 'foo bar'),
        ];

        yield [
            RecordFactory::create(
                'foo bar',
                Logger::ALERT,
                'channel.foo',
                [],
                []
            ),
            new Log(123, 'abc', LogLevel::fatal(), 'foo bar'),
        ];

        yield [
            RecordFactory::create(
                'foo bar',
                Logger::EMERGENCY,
                'channel.foo',
                [],
                []
            ),
            new Log(123, 'abc', LogLevel::fatal(), 'foo bar'),
        ];

        yield [
            RecordFactory::create(
                'foo bar',
                Logger::INFO,
                'channel.foo',
                [
                    'foo' => 'bar',
                    'bar' => 'baz',
                ],
                []
            ),
            (new Log(123, 'abc', LogLevel::info(), 'foo bar'))
                ->setAttribute('foo', 'bar')
                ->setAttribute('bar', 'baz'),
        ];

        yield [
            RecordFactory::create(
                'foo bar',
                Logger::INFO,
                'channel.foo',
                [],
                [
                    'foo' => 'bar',
                    'bar' => 'baz',
                ]
            ),
            (new Log(123, 'abc', LogLevel::info(), 'foo bar'))
                ->setAttribute('foo', 'bar')
                ->setAttribute('bar', 'baz'),
        ];

        yield [
            RecordFactory::create(
                'foo bar',
                Logger::INFO,
                'channel.foo',
                [
                    'foo' => 'bar',
                ],
                [
                    'bar' => 'baz',
                ]
            ),
            (new Log(123, 'abc', LogLevel::info(), 'foo bar'))
                ->setAttribute('foo', 'bar')
                ->setAttribute('bar', 'baz'),
        ];
    }

    public static function monologLegacyLevelDataProvider(): iterable
    {
        yield 'NOTICE threshold drops INFO (both map to sentry info)' => [
            Logger::NOTICE,
            Logger::INFO,
            0,
            null,
        ];

        yield 'NOTICE threshold keeps NOTICE (mapped to sentry info)' => [
            Logger::NOTICE,
            Logger::NOTICE,
            1,
            LogLevel::info(),
        ];

        yield 'NOTICE threshold keeps WARNING (mapped to sentry warn)' => [
            Logger::NOTICE,
            Logger::WARNING,
            1,
            LogLevel::warn(),
        ];

        yield 'ALERT threshold drops CRITICAL (both map to sentry fatal)' => [
            Logger::ALERT,
            Logger::CRITICAL,
            0,
            null,
        ];

        yield 'ALERT threshold keeps ALERT (mapped to sentry fatal)' => [
            Logger::ALERT,
            Logger::ALERT,
            1,
            LogLevel::fatal(),
        ];

        yield 'ALERT threshold keeps EMERGENCY (mapped to sentry fatal)' => [
            Logger::ALERT,
            Logger::EMERGENCY,
            1,
            LogLevel::fatal(),
        ];

        yield 'EMERGENCY threshold drops ALERT (both map to sentry fatal)' => [
            Logger::EMERGENCY,
            Logger::ALERT,
            0,
            null,
        ];

        yield 'EMERGENCY threshold keeps EMERGENCY (mapped to sentry fatal)' => [
            Logger::EMERGENCY,
            Logger::EMERGENCY,
            1,
            LogLevel::fatal(),
        ];
    }

    public static function monologLevelDataProvider(): iterable
    {
        if (!class_exists(Level::class)) {
            yield 'Monolog < 3 (skipped)' => [null, null, 0, null];

            return;
        }

        yield 'NOTICE threshold drops INFO (both map to sentry info)' => [
            Level::Notice,
            Level::Info,
            0,
            null,
        ];

        yield 'NOTICE threshold keeps NOTICE (mapped to sentry info)' => [
            Level::Notice,
            Level::Notice,
            1,
            LogLevel::info(),
        ];

        yield 'NOTICE threshold keeps WARNING (mapped to sentry warn)' => [
            Level::Notice,
            Level::Warning,
            1,
            LogLevel::warn(),
        ];

        yield 'ALERT threshold drops CRITICAL (both map to sentry fatal)' => [
            Level::Alert,
            Level::Critical,
            0,
            null,
        ];

        yield 'ALERT threshold keeps ALERT (mapped to sentry fatal)' => [
            Level::Alert,
            Level::Alert,
            1,
            LogLevel::fatal(),
        ];

        yield 'ALERT threshold keeps EMERGENCY (mapped to sentry fatal)' => [
            Level::Alert,
            Level::Emergency,
            1,
            LogLevel::fatal(),
        ];

        yield 'EMERGENCY threshold drops ALERT (both map to sentry fatal)' => [
            Level::Emergency,
            Level::Alert,
            0,
            null,
        ];

        yield 'EMERGENCY threshold keeps EMERGENCY (mapped to sentry fatal)' => [
            Level::Emergency,
            Level::Emergency,
            1,
            LogLevel::fatal(),
        ];
    }

    public static function stringLevelDataProvider(): iterable
    {
        yield 'PSR-3 notice drops INFO' => [
            PsrLogLevel::NOTICE,
            Logger::INFO,
            0,
            null,
        ];

        yield 'PSR-3 notice keeps NOTICE' => [
            PsrLogLevel::NOTICE,
            Logger::NOTICE,
            1,
            LogLevel::info(),
        ];

        yield 'PSR-3 warning keeps WARNING' => [
            PsrLogLevel::WARNING,
            Logger::WARNING,
            1,
            LogLevel::warn(),
        ];

        yield 'Uppercase Monolog level name ERROR drops WARNING' => [
            'ERROR',
            Logger::WARNING,
            0,
            null,
        ];

        yield 'Uppercase Monolog level name ERROR keeps ERROR' => [
            'ERROR',
            Logger::ERROR,
            1,
            LogLevel::error(),
        ];

        yield 'Numeric string 300 drops INFO' => [
            '300',
            Logger::INFO,
            0,
            null,
        ];

        yield 'Numeric string 300 keeps WARNING' => [
            '300',
            Logger::WARNING,
            1,
            LogLevel::warn(),
        ];
    }
}
