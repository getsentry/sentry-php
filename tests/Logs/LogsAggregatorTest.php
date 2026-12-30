<?php

declare(strict_types=1);

namespace Sentry\Tests\Logs;

use PHPUnit\Framework\TestCase;
use Sentry\Client;
use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\Logs\Log;
use Sentry\Logs\LogLevel;
use Sentry\Logs\LogsAggregator;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\State\Scope;
use Sentry\Tests\ClientReport\ClientReportAssertions;
use Sentry\Tests\StubLogger;
use Sentry\Tests\StubTransport;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\TraceId;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Sentry\UserDataBag;

use function Sentry\logger;
use function Sentry\startSpan;
use function Sentry\withContext;
use function Sentry\withIsolationScope;

final class LogsAggregatorTest extends TestCase
{
    use ClientReportAssertions;

    /**
     * This test is kept simple to ensure the `LogAggregator` is able to handle attributes passed in different formats.
     *
     * Extensive testing of attributes is done in the `Attributes/*` test classes.
     *
     * @dataProvider attributesDataProvider
     */
    public function testAttributes(array $attributes, array $expected): void
    {
        $client = ClientBuilder::create()->getClient();

        SentrySdk::init($client);

        $aggregator = new LogsAggregator();

        $aggregator->add(LogLevel::info(), 'Test message', [], $attributes);

        $logs = $aggregator->all();

        $this->assertCount(1, $logs);

        $log = $logs[0];

        $this->assertSame(
            $expected,
            array_filter(
                $log->attributes()->toSimpleArray(),
                static function (string $key): bool {
                    // We are not testing internal Sentry attributes here, only the ones the user supplied
                    return strpos($key, 'sentry.') !== 0 && $key !== 'server.address';
                },
                \ARRAY_FILTER_USE_KEY
            )
        );
    }

    public static function attributesDataProvider(): \Generator
    {
        yield [
            [],
            [],
        ];

        yield [
            ['foo', 'bar'],
            [],
        ];

        yield [
            ['foo' => 'bar'],
            ['foo' => 'bar'],
        ];

        yield [
            ['foo' => ['bar']],
            ['foo' => ['bar']],
        ];

        yield [
            ['foo' => ['bar', 1]],
            ['foo' => '["bar",1]'],
        ];
    }

    /**
     * @dataProvider messageFormattingDataProvider
     */
    public function testMessageFormatting(string $message, array $values, string $expected): void
    {
        $client = ClientBuilder::create()->getClient();

        SentrySdk::init($client);

        $aggregator = new LogsAggregator();

        $aggregator->add(LogLevel::info(), $message, $values);

        $logs = $aggregator->all();

        $this->assertCount(1, $logs);

        $log = $logs[0];

        $this->assertSame($expected, $log->getBody());

        if (\count($values)) {
            $this->assertNotNull($log->attributes()->get('sentry.message.template'));
        } else {
            $this->assertNull($log->attributes()->get('sentry.message.template'));
        }
    }

    public static function messageFormattingDataProvider(): \Generator
    {
        yield [
            'Simple message without values',
            [],
            'Simple message without values',
        ];

        yield [
            'Message with a value: %s',
            ['value'],
            'Message with a value: value',
        ];

        yield [
            'Message with placeholders but no values: %s',
            [],
            'Message with placeholders but no values: %s',
        ];

        yield [
            'Message with placeholders but incorrect number of values: %s, %s',
            ['value'],
            'Message with placeholders but incorrect number of values: %s, %s',
        ];

        yield [
            'Message with a percentage: 42%',
            [],
            'Message with a percentage: 42%',
        ];

        // This test case is a bit of an odd one, you would not expect this to happen in practice unless the user intended
        // to format the message but did not add the proper placeholder. On PHP 8+ this will return the message as is, but
        // on PHP 7 it will return the message without the percentage sign because some processing is done by `vsprintf`.
        // You would however more likely expect the previous test case where no values are provided when no placeholders are present
        yield [
            'Message with a percentage: 42%',
            ['value'],
            \PHP_VERSION_ID >= 80000
                ? 'Message with a percentage: 42%'
                : 'Message with a percentage: 42',
        ];
    }

    public function testAttributesAreAddedToLogMessage(): void
    {
        $client = ClientBuilder::create([
            'release' => '1.0.0',
            'environment' => 'production',
            'server_name' => 'web-server-01',
        ])->getClient();

        SentrySdk::init($client);

        $userDataBag = new UserDataBag();
        $userDataBag->setId('unique_id');
        $userDataBag->setEmail('foo@example.com');
        $userDataBag->setUsername('my_user');
        SentrySdk::getIsolationScope()->setUser($userDataBag);

        $spanContext = new SpanContext();
        $spanContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $spanContext->setSpanId(new SpanId('566e3688a61d4bc8'));
        $span = new Span($spanContext);
        SentrySdk::getIsolationScope()->setSpan($span);

        $aggregator = new LogsAggregator();

        $aggregator->add(LogLevel::info(), 'User %s performed action %s', [
            'testuser', 'login',
        ]);

        $logs = $aggregator->all();
        $this->assertCount(1, $logs);

        $log = $logs[0];
        $attributes = $log->attributes();

        $this->assertSame('1.0.0', $attributes->get('sentry.release')->getValue());
        $this->assertSame('production', $attributes->get('sentry.environment')->getValue());
        $this->assertSame('web-server-01', $attributes->get('server.address')->getValue());
        $this->assertSame('User %s performed action %s', $attributes->get('sentry.message.template')->getValue());
        $this->assertSame('566e3688a61d4bc8', $log->getSpanId());
        $this->assertNull($attributes->get('sentry.trace.parent_span_id'));
        $this->assertSame('sentry.php', $attributes->get('sentry.sdk.name')->getValue());
        $this->assertSame(Client::SDK_VERSION, $attributes->get('sentry.sdk.version')->getValue());
        $this->assertSame('unique_id', $attributes->get('user.id')->getValue());
        $this->assertSame('foo@example.com', $attributes->get('user.email')->getValue());
        $this->assertSame('my_user', $attributes->get('user.name')->getValue());
    }

    public function testGlobalScopeAttributesAreAddedToLogMessage(): void
    {
        $client = ClientBuilder::create()->getClient();

        SentrySdk::init($client);
        SentrySdk::getGlobalScope()->setUser(UserDataBag::createFromUserIdentifier('global-user'));

        $spanContext = new SpanContext();
        $spanContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $spanContext->setSpanId(new SpanId('566e3688a61d4bc8'));
        SentrySdk::getIsolationScope()->setSpan(new Span($spanContext));

        $aggregator = new LogsAggregator();
        $aggregator->add(LogLevel::info(), 'Test message');

        $logs = $aggregator->all();
        $this->assertCount(1, $logs);

        $attributes = $logs[0]->attributes();
        $this->assertSame('global-user', $attributes->get('user.id')->getValue());
        $this->assertSame('566e3688a61d4bc8', $logs[0]->getSpanId());
    }

    public function testReleaseAttributeIsOmittedWithoutARelease(): void
    {
        SentrySdk::init(ClientBuilder::create(['release' => null])->getClient());

        $aggregator = new LogsAggregator();
        $aggregator->add(LogLevel::info(), 'Test message');

        $logs = $aggregator->all();

        $this->assertCount(1, $logs);
        $this->assertNull($logs[0]->attributes()->get('sentry.release'));
    }

    public function testUserAttributesCanBeSetManuallyWithUserInfoCollectionOff(): void
    {
        $client = ClientBuilder::create([
            'data_collection' => ['user_info' => false],
        ])->getClient();

        SentrySdk::init($client);

        $userDataBag = new UserDataBag();
        $userDataBag->setId('unique_id');
        $userDataBag->setEmail('foo@example.com');
        $userDataBag->setUsername('my_user');
        SentrySdk::getIsolationScope()->setUser($userDataBag);

        $aggregator = new LogsAggregator();
        $aggregator->add(LogLevel::info(), 'User performed action');

        $logs = $aggregator->all();
        $this->assertCount(1, $logs);

        $attributes = $logs[0]->attributes();

        $this->assertSame('unique_id', $attributes->get('user.id')->getValue());
        $this->assertSame('foo@example.com', $attributes->get('user.email')->getValue());
        $this->assertSame('my_user', $attributes->get('user.name')->getValue());
    }

    public function testBeforeSendLogExceptionDropsLogAndIsLogged(): void
    {
        StubLogger::$logs = [];
        $client = ClientBuilder::create([
            'before_send_log' => static function (): void {
                throw new \RuntimeException('test');
            },
            'logger' => StubLogger::getInstance(),
            'send_client_reports' => true,
        ])->getClient();
        SentrySdk::init($client);
        $aggregator = new LogsAggregator();

        $aggregator->add(LogLevel::info(), 'Test message');

        $this->assertEmpty($aggregator->all());
        $this->assertClientReports(['log_item' => ['before_send' => 1]]);
        $this->assertContains([
            'level' => 'error',
            'message' => 'The "before_send_log" callback failed with exception: "test".',
            'context' => [],
        ], StubLogger::$logs);
    }

    public function testRecordsClientReportWhenBeforeSendLogDiscardsLog(): void
    {
        $client = ClientBuilder::create([
            'before_send_log' => static function (): ?Log {
                return null;
            },
            'send_client_reports' => true,
        ])->getClient();
        SentrySdk::init($client);
        $aggregator = new LogsAggregator();

        $aggregator->add(LogLevel::info(), 'Test message');

        $this->assertEmpty($aggregator->all());
        $this->assertClientReports(['log_item' => ['before_send' => 1]]);
    }

    public function testFlushesImmediatelyWhenThresholdIsReached(): void
    {
        StubTransport::$events = [];

        $transport = new StubTransport();
        $client = ClientBuilder::create([
            'log_flush_threshold' => 2,
        ])->setTransport($transport)->getClient();

        SentrySdk::init($client);

        $aggregator = new LogsAggregator();

        $aggregator->add(LogLevel::info(), 'First message');

        $this->assertCount(1, $aggregator->all());
        $this->assertCount(0, StubTransport::$events);

        $aggregator->add(LogLevel::warn(), 'Second message');

        $this->assertCount(0, $aggregator->all());
        $this->assertCount(1, StubTransport::$events);
        $this->assertCount(2, StubTransport::$events[0]->getLogs());
        $this->assertSame('First message', StubTransport::$events[0]->getLogs()[0]->getBody());
        $this->assertSame('Second message', StubTransport::$events[0]->getLogs()[1]->getBody());
    }

    public function testFlushCapturesLogsWithProvidedClient(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn(new Options());

        $fallbackClient = $this->createMock(ClientInterface::class);
        $fallbackClient->method('getOptions')
            ->willReturn(new Options());
        $fallbackClient->expects($this->never())
            ->method('captureEvent');

        SentrySdk::init($client);

        $aggregator = new LogsAggregator();
        $aggregator->add(LogLevel::info(), 'Test message');

        SentrySdk::init($fallbackClient);

        $client->expects($this->once())
            ->method('captureEvent')
            ->with(
                $this->callback(function (Event $event): bool {
                    $this->assertCount(1, $event->getLogs());

                    return true;
                })
            );

        $aggregator->flush($client);
    }

    public function testBufferedLogsAreFlushedToClientActiveWhenRecorded(): void
    {
        $innerTransport = $this->createRecordingTransport();
        $outerTransport = $this->createRecordingTransport();

        $outerClient = new Client(new Options(['release' => 'outer']), $outerTransport);
        $innerClient = new Client(new Options(['release' => 'inner']), $innerTransport);

        SentrySdk::init($outerClient);

        withContext(static function () use ($innerClient): void {
            logger()->info('outer-before');

            withIsolationScope(static function (IsolationScope $scope) use ($innerClient): void {
                $scope->setClient($innerClient);
                logger()->info('inner-log');
                logger()->flush();
            });

            withIsolationScope(static function (IsolationScope $scope) use ($innerClient): void {
                $scope->setClient($innerClient);
                logger()->info('inner-teardown');
            });

            logger()->info('outer-after');
        });

        $innerBodies = [];
        foreach ($innerTransport->events as $event) {
            foreach ($event->getLogs() as $log) {
                $innerBodies[] = $log->getBody();
            }
        }

        $outerBodies = [];
        foreach ($outerTransport->events as $event) {
            foreach ($event->getLogs() as $log) {
                $outerBodies[] = $log->getBody();
            }
        }

        $this->assertSame(['inner-log', 'inner-teardown'], $innerBodies);
        $this->assertSame(['outer-before', 'outer-after'], $outerBodies);
    }

    private function createRecordingTransport(): TransportInterface
    {
        return new class implements TransportInterface {
            /**
             * @var Event[]
             */
            public $events = [];

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };
    }

    public function testDoesNotFlushImmediatelyWhenThresholdIsNull(): void
    {
        StubTransport::$events = [];

        $transport = new StubTransport();
        $client = ClientBuilder::create([
            'log_flush_threshold' => null,
        ])->setTransport($transport)->getClient();

        SentrySdk::init($client);

        $aggregator = new LogsAggregator();

        $aggregator->add(LogLevel::info(), 'First message');
        $aggregator->add(LogLevel::warn(), 'Second message');

        $this->assertCount(2, $aggregator->all());
        $this->assertCount(0, StubTransport::$events);
    }

    public function testRecordsClientReportWhenLogsBufferOverflows(): void
    {
        $client = ClientBuilder::create([
            'log_flush_threshold' => null,
            'send_client_reports' => true,
        ])->getClient();
        SentrySdk::init($client);
        $aggregator = new LogsAggregator();

        for ($i = 0; $i < 1000; ++$i) {
            $aggregator->add(LogLevel::info(), 'Test message');
        }

        $this->assertClientReports([]);

        $aggregator->add(LogLevel::info(), 'Test message');

        $this->assertCount(1000, $aggregator->all());
        $this->assertClientReports(['log_item' => ['buffer_overflow' => 1]]);
    }

    public function testDoesNotUsePropagationContextSpanIdWhenNoLocalSpanExists(): void
    {
        $client = ClientBuilder::create()->getClient();

        $propagationContext = PropagationContext::fromDefaults();
        $propagationContext->setTraceId(new TraceId('771a43a4192642f0b136d5159a501700'));
        $propagationContext->setSpanId(new SpanId('1234567890abcdef'));

        SentrySdk::init($client);
        SentrySdk::getCurrentRuntimeContext()->setIsolationScope(new IsolationScope($propagationContext));

        $aggregator = new LogsAggregator();
        $aggregator->add(LogLevel::info(), 'Test message');

        $logs = $aggregator->all();
        $this->assertCount(1, $logs);
        $this->assertSame('771a43a4192642f0b136d5159a501700', $logs[0]->getTraceId());

        $this->assertNull($logs[0]->getSpanId());
        $this->assertNull($logs[0]->attributes()->get('sentry.trace.parent_span_id'));
    }

    public function testUsesExternalPropagationContextWhenNoLocalSpanExists(): void
    {
        $client = ClientBuilder::create()->getClient();

        SentrySdk::init($client);

        Scope::registerExternalPropagationContext(static function (): array {
            return [
                'trace_id' => '771a43a4192642f0b136d5159a501700',
                'span_id' => '1234567890abcdef',
            ];
        });

        $aggregator = new LogsAggregator();
        $aggregator->add(LogLevel::info(), 'Test message');

        $logs = $aggregator->all();
        $this->assertCount(1, $logs);
        $this->assertSame('771a43a4192642f0b136d5159a501700', $logs[0]->getTraceId());
        $this->assertSame('1234567890abcdef', $logs[0]->getSpanId());

        Scope::clearExternalPropagationContext();
    }

    /**
     * @dataProvider sdkLoggerLogLevelDataProvider
     */
    public function testLogsItemToSdkLoggerAtInfoLevel(LogLevel $level, string $expectedLevel): void
    {
        $client = ClientBuilder::create([
            'logger' => StubLogger::getInstance(),
        ])->getClient();

        SentrySdk::init($client);

        StubLogger::$logs = [];

        $aggregator = new LogsAggregator();
        $aggregator->add($level, 'Test log message', [], ['foo' => 'bar']);

        $logs = $aggregator->all();
        $this->assertCount(1, $logs);

        $this->assertCount(1, StubLogger::$logs);
        $this->assertSame(\Psr\Log\LogLevel::INFO, StubLogger::$logs[0]['level']);
        $this->assertSame(\sprintf('Logs item (%s): Test log message', $expectedLevel), StubLogger::$logs[0]['message']);
        $this->assertSame($logs[0]->attributes()->toSimpleArray(), StubLogger::$logs[0]['context']);
    }

    public static function sdkLoggerLogLevelDataProvider(): \Generator
    {
        yield 'trace' => [LogLevel::trace(), 'trace'];
        yield 'debug' => [LogLevel::debug(), 'debug'];
        yield 'info' => [LogLevel::info(), 'info'];
        yield 'warn' => [LogLevel::warn(), 'warn'];
        yield 'error' => [LogLevel::error(), 'error'];
        yield 'fatal' => [LogLevel::fatal(), 'fatal'];
    }

    public function testLogsModifiedItemToSdkLoggerAtInfoLevel(): void
    {
        $client = ClientBuilder::create([
            'logger' => StubLogger::getInstance(),
            'before_send_log' => static function (Log $log): Log {
                return $log
                    ->setLevel(LogLevel::fatal())
                    ->setBody('Modified log message');
            },
        ])->getClient();

        SentrySdk::init($client);

        StubLogger::$logs = [];

        $aggregator = new LogsAggregator();
        $aggregator->add(LogLevel::warn(), 'Original log message');

        $logs = $aggregator->all();
        $this->assertCount(1, $logs);

        $this->assertCount(1, StubLogger::$logs);
        $this->assertSame(\Psr\Log\LogLevel::INFO, StubLogger::$logs[0]['level']);
        $this->assertSame('Logs item (fatal): Modified log message', StubLogger::$logs[0]['message']);
        $this->assertSame($logs[0]->attributes()->toSimpleArray(), StubLogger::$logs[0]['context']);
    }

    public function testLinksLogsToActiveStreamedSpanAndIgnoresLegacySpan(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $legacyContext = new SpanContext();
        $legacyContext->setTraceId(new TraceId('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'));
        $legacyContext->setSpanId(new SpanId('aaaaaaaaaaaaaaaa'));
        SentrySdk::getIsolationScope()->setSpan(new Span($legacyContext));

        $segment = startSpan('GET /users');
        $child = startSpan('SELECT 1');

        $aggregator = new LogsAggregator();
        $aggregator->add(LogLevel::info(), 'Inside child');

        $child->end();
        $aggregator->add(LogLevel::info(), 'Inside segment');

        $segment->end();
        $aggregator->add(LogLevel::info(), 'Outside span');

        $logs = $aggregator->all();
        $this->assertCount(3, $logs);

        $this->assertSame((string) $segment->getTraceId(), $logs[0]->getTraceId());
        $this->assertSame((string) $child->getSpanId(), $logs[0]->getSpanId());

        $this->assertSame((string) $segment->getTraceId(), $logs[1]->getTraceId());
        $this->assertSame((string) $segment->getSpanId(), $logs[1]->getSpanId());

        // Without an active streamed span, legacy span is ignored
        $this->assertSame((string) SentrySdk::getIsolationScope()->getPropagationContext()->getTraceId(), $logs[2]->getTraceId());
        $this->assertNull($logs[2]->getSpanId());
    }

    public function testUnsampledNoOpStreamedSpanDoesNotLeakPlaceholderIdsToLogs(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 0.0,
        ]), StubTransport::getInstance()));

        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('1111111111111111'));

        $segment = startSpan('GET /health');
        $child = startSpan('SELECT 1');

        $aggregator = new LogsAggregator();
        $aggregator->add(LogLevel::info(), 'Inside unsampled child');

        $child->end();
        $segment->end();

        $logs = $aggregator->all();
        $this->assertCount(1, $logs);
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', $logs[0]->getTraceId());
        $this->assertNull($logs[0]->getSpanId());
    }

    public function testStreamModeUsesExternalPropagationContextEvenWithLegacySpan(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
        ]), StubTransport::getInstance()));

        SentrySdk::getIsolationScope()->setSpan(new Span());

        Scope::registerExternalPropagationContext(static function (): array {
            return [
                'trace_id' => '771a43a4192642f0b136d5159a501700',
                'span_id' => '1234567890abcdef',
            ];
        });

        try {
            $aggregator = new LogsAggregator();
            $aggregator->add(LogLevel::info(), 'External trace log');

            $logs = $aggregator->all();
            $this->assertCount(1, $logs);
            $this->assertSame('771a43a4192642f0b136d5159a501700', $logs[0]->getTraceId());
            $this->assertSame('1234567890abcdef', $logs[0]->getSpanId());
        } finally {
            Scope::clearExternalPropagationContext();
        }
    }
}
