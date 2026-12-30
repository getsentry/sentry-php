<?php

declare(strict_types=1);

namespace Sentry\Tests;

use PHPUnit\Framework\TestCase;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\Metrics\MetricsAggregator;
use Sentry\Metrics\Types\CounterMetric;
use Sentry\Metrics\Types\DistributionMetric;
use Sentry\Metrics\Types\GaugeMetric;
use Sentry\Metrics\Types\Metric;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\State\Scope;
use Sentry\Tests\ClientReport\ClientReportAssertions;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\TraceId;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Sentry\UserDataBag;

use function Sentry\metrics;
use function Sentry\startSpan;
use function Sentry\withContext;
use function Sentry\withIsolationScope;

final class MetricsTest extends TestCase
{
    use ClientReportAssertions;

    protected function setUp(): void
    {
        SentrySdk::init(new Client(new Options(), StubTransport::getInstance()));
        StubTransport::$events = [];
    }

    public function testCounterMetrics(): void
    {
        metrics()->count('test-count', 2, ['foo' => 'bar']);
        metrics()->count('test-count', 2, ['foo' => 'bar']);
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];
        $this->assertCount(2, $event->getMetrics());
        $metrics = $event->getMetrics();
        $metric = $metrics[0];
        $this->assertEquals('test-count', $metric->getName());
        $this->assertEquals(CounterMetric::TYPE, $metric->getType());
        $this->assertEquals(2, $metric->getValue());
        $this->assertArrayHasKey('foo', $metric->getAttributes()->toSimpleArray());
    }

    public function testGaugeMetrics(): void
    {
        metrics()->gauge('test-gauge', 10, ['foo' => 'bar']);
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];
        $this->assertCount(1, $event->getMetrics());
        $metrics = $event->getMetrics();
        $metric = $metrics[0];
        $this->assertEquals('test-gauge', $metric->getName());
        $this->assertEquals(GaugeMetric::TYPE, $metric->getType());
        $this->assertEquals(10, $metric->getValue());
        $this->assertArrayHasKey('foo', $metric->getAttributes()->toSimpleArray());
    }

    public function testDistributionMetrics(): void
    {
        metrics()->distribution('test-distribution', 10, ['foo' => 'bar']);
        metrics()->flush();
        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];
        $this->assertCount(1, $event->getMetrics());
        $metrics = $event->getMetrics();
        $metric = $metrics[0];
        $this->assertEquals('test-distribution', $metric->getName());
        $this->assertEquals(DistributionMetric::TYPE, $metric->getType());
        $this->assertEquals(10, $metric->getValue());
        $this->assertArrayHasKey('foo', $metric->getAttributes()->toSimpleArray());
    }

    /**
     * @dataProvider nonFiniteValuesProvider
     */
    public function testNonFiniteValuesAreDiscarded(float $value): void
    {
        metrics()->count('test-count', $value);
        metrics()->gauge('test-gauge', $value);
        metrics()->distribution('test-distribution', $value);
        metrics()->flush();

        $this->assertCount(0, StubTransport::$events);
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function nonFiniteValuesProvider(): iterable
    {
        yield 'NAN' => [\NAN];
        yield 'INF' => [\INF];
        yield '-INF' => [-\INF];
    }

    public function testFlushesImmediatelyWhenMetricFlushThresholdIsReached(): void
    {
        SentrySdk::init(new Client(new Options([
            'metric_flush_threshold' => 2,
        ]), StubTransport::getInstance()));

        metrics()->count('first-metric', 1, ['foo' => 'bar']);

        $this->assertCount(0, StubTransport::$events);

        metrics()->count('second-metric', 2, ['foo' => 'bar']);

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];

        $this->assertCount(2, $event->getMetrics());
        $this->assertSame('first-metric', $event->getMetrics()[0]->getName());
        $this->assertSame('second-metric', $event->getMetrics()[1]->getName());
    }

    public function testDoesNotFlushImmediatelyWhenMetricFlushThresholdIsNull(): void
    {
        SentrySdk::init(new Client(new Options([
            'metric_flush_threshold' => null,
        ]), StubTransport::getInstance()));

        metrics()->count('first-metric', 1, ['foo' => 'bar']);
        metrics()->count('second-metric', 2, ['foo' => 'bar']);

        $this->assertCount(0, StubTransport::$events);

        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $this->assertCount(2, StubTransport::$events[0]->getMetrics());
    }

    public function testGlobalScopeAttributesAreAddedToMetric(): void
    {
        SentrySdk::getGlobalScope()->setUser(UserDataBag::createFromUserIdentifier('global-user'));

        metrics()->count('test-count', 2);
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);

        $metric = StubTransport::$events[0]->getMetrics()[0];
        $this->assertSame('global-user', $metric->getAttributes()->get('user.id')->getValue());
    }

    public function testFlushCapturesMetricsWithProvidedClient(): void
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

        $aggregator = new MetricsAggregator();
        $aggregator->add(CounterMetric::TYPE, 'test-count', 2, ['foo' => 'bar'], null);

        SentrySdk::init($fallbackClient);

        $client->expects($this->once())
            ->method('captureEvent')
            ->with(
                $this->callback(function (Event $event): bool {
                    $this->assertCount(1, $event->getMetrics());

                    return true;
                })
            );

        $aggregator->flush($client);
    }

    public function testBufferedMetricsAreFlushedToClientActiveWhenRecorded(): void
    {
        $innerTransport = $this->createRecordingTransport();
        $outerTransport = $this->createRecordingTransport();

        $outerClient = new Client(new Options(['release' => 'outer']), $outerTransport);
        $innerClient = new Client(new Options(['release' => 'inner']), $innerTransport);

        SentrySdk::init($outerClient);

        withContext(static function () use ($innerClient): void {
            metrics()->count('outer-before', 1);

            withIsolationScope(static function (IsolationScope $scope) use ($innerClient): void {
                $scope->setClient($innerClient);
                metrics()->count('inner-metric', 1);
                metrics()->flush();
            });

            withIsolationScope(static function (IsolationScope $scope) use ($innerClient): void {
                $scope->setClient($innerClient);
                metrics()->count('inner-teardown', 1);
            });

            metrics()->count('outer-after', 1);
        });

        $innerNames = [];
        foreach ($innerTransport->events as $event) {
            foreach ($event->getMetrics() as $metric) {
                $innerNames[] = $metric->getName();
            }
        }

        $outerNames = [];
        foreach ($outerTransport->events as $event) {
            foreach ($event->getMetrics() as $metric) {
                $outerNames[] = $metric->getName();
            }
        }

        $this->assertSame(['inner-metric', 'inner-teardown'], $innerNames);
        $this->assertSame(['outer-before', 'outer-after'], $outerNames);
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

    public function testMetricsBufferFullWhenMetricFlushThresholdIsNull(): void
    {
        SentrySdk::init(new Client(new Options([
            'metric_flush_threshold' => null,
        ]), StubTransport::getInstance()));

        for ($i = 0; $i < MetricsAggregator::METRICS_BUFFER_SIZE + 100; ++$i) {
            metrics()->count('test', 1, ['foo' => 'bar']);
        }

        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];
        $metrics = $event->getMetrics();

        $this->assertCount(MetricsAggregator::METRICS_BUFFER_SIZE, $metrics);
    }

    public function testRecordsClientReportWhenMetricsBufferOverflows(): void
    {
        SentrySdk::init(new Client(new Options([
            'metric_flush_threshold' => null,
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        for ($i = 0; $i < MetricsAggregator::METRICS_BUFFER_SIZE; ++$i) {
            metrics()->count('test', 1);
        }

        $this->assertClientReports([]);

        metrics()->count('test', 1);

        $this->assertClientReports(['trace_metric' => ['buffer_overflow' => 1]]);

        metrics()->flush();

        $this->assertCount(MetricsAggregator::METRICS_BUFFER_SIZE, StubTransport::$events[0]->getMetrics());
    }

    public function testBeforeSendMetricExceptionDropsMetricAndIsLogged(): void
    {
        StubLogger::$logs = [];
        SentrySdk::init(new Client(new Options([
            'before_send_metric' => static function (): void {
                throw new \RuntimeException('test');
            },
            'logger' => StubLogger::getInstance(),
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        metrics()->count('test-count', 2);
        metrics()->flush();

        $this->assertEmpty(StubTransport::$events);
        $this->assertContains([
            'level' => 'error',
            'message' => 'The "before_send_metric" callback failed with exception: "test".',
            'context' => [],
        ], StubLogger::$logs);
        $this->assertClientReports(['trace_metric' => ['before_send' => 1]]);
    }

    public function testRecordsClientReportWhenBeforeSendMetricDiscardsMetric(): void
    {
        SentrySdk::init(new Client(new Options([
            'before_send_metric' => static function (): ?Metric {
                return null;
            },
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        metrics()->count('test-count', 2);
        metrics()->flush();

        $this->assertEmpty(StubTransport::$events);
        $this->assertClientReports(['trace_metric' => ['before_send' => 1]]);
    }

    public function testBeforeSendMetricAltersContent(): void
    {
        SentrySdk::init(new Client(new Options([
            'before_send_metric' => static function (Metric $metric): Metric {
                $metric->setValue(99999);

                return $metric;
            },
        ]), StubTransport::getInstance()));

        metrics()->count('test-count', 2, ['foo' => 'bar']);
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];

        $this->assertCount(1, $event->getMetrics());
        $metric = $event->getMetrics()[0];
        $this->assertEquals(99999, $metric->getValue());
    }

    public function testIntType(): void
    {
        metrics()->count('test-count', 2, ['foo' => 'bar']);
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];

        $this->assertCount(1, $event->getMetrics());
        $metric = $event->getMetrics()[0];

        $this->assertEquals('test-count', $metric->getName());
        $this->assertEquals(2, $metric->getValue());
    }

    public function testFloatType(): void
    {
        metrics()->gauge('test-gauge', 10.50, ['foo' => 'bar']);
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];

        $this->assertCount(1, $event->getMetrics());
        $metric = $event->getMetrics()[0];

        $this->assertEquals('test-gauge', $metric->getName());
        $this->assertEquals(10.50, $metric->getValue());
    }

    public function testNullAttributeValueIsStringified(): void
    {
        metrics()->count('test-count', 2, ['foo' => null]);
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];

        $this->assertCount(1, $event->getMetrics());
        $metric = $event->getMetrics()[0];

        $this->assertSame('null', $metric->getAttributes()->toSimpleArray()['foo']);
    }

    public function testArrayAttributeValuesAreStoredAsTypedArrays(): void
    {
        metrics()->count('test-count', 2, [
            'tags' => ['a', 'b'],
            'scores' => [1, 2.5],
            'flags' => [true, false],
            'empty' => [],
            'invalid_floats' => [1.0, \NAN],
        ]);
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $metric = StubTransport::$events[0]->getMetrics()[0];
        $attributes = $metric->getAttributes();

        $tags = $attributes->get('tags');
        $this->assertNotNull($tags);
        $this->assertSame('array', $tags->getType());
        $this->assertSame(['a', 'b'], $tags->getValue());

        $scores = $attributes->get('scores');
        $this->assertNotNull($scores);
        $this->assertSame('array', $scores->getType());
        $this->assertSame([1, 2.5], $scores->getValue());

        $flags = $attributes->get('flags');
        $this->assertNotNull($flags);
        $this->assertSame('array', $flags->getType());
        $this->assertSame([true, false], $flags->getValue());

        $empty = $attributes->get('empty');
        $this->assertNotNull($empty);
        $this->assertSame('array', $empty->getType());
        $this->assertSame([], $empty->getValue());

        $this->assertNull($attributes->get('invalid_floats'));
    }

    public function testAttributesWithNonStringKeysAreDropped(): void
    {
        // @phpstan-ignore-next-line
        metrics()->count('test-count', 2, ['404' => 'numeric name', 'foo' => 'bar']);
        // @phpstan-ignore-next-line
        metrics()->gauge('test-gauge', 10.50, ['list item', 'foo' => 'bar']);
        // @phpstan-ignore-next-line
        metrics()->distribution('test-distribution', 3, ['404' => 'numeric name', 'foo' => 'bar']);
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);

        $metrics = StubTransport::$events[0]->getMetrics();

        $this->assertCount(3, $metrics);

        foreach ($metrics as $metric) {
            $attributes = $metric->getAttributes()->toSimpleArray();

            $this->assertSame('bar', $attributes['foo']);
            $this->assertArrayNotHasKey(404, $attributes);
            $this->assertArrayNotHasKey(0, $attributes);
        }
    }

    public function testInvalidTypeIsDiscarded(): void
    {
        // @phpstan-ignore-next-line
        metrics()->count('test-count', 'test-value');
        metrics()->flush();

        $this->assertEmpty(StubTransport::$events);
    }

    public function testMetricsUseSpanIdOfActiveSpan(): void
    {
        $span = new Span();
        SentrySdk::getIsolationScope()->setSpan($span);

        metrics()->count('test-count', 2);
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $metric = StubTransport::$events[0]->getMetrics()[0];
        $this->assertSame((string) $span->getTraceId(), (string) $metric->getTraceId());
        $this->assertSame((string) $span->getSpanId(), (string) $metric->getSpanId());
    }

    public function testMetricsHaveNoSpanIdWhenNoSpanIsActive(): void
    {
        $traceId = (string) SentrySdk::getIsolationScope()->getPropagationContext()->getTraceId();

        metrics()->count('test-count', 2);
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $metric = StubTransport::$events[0]->getMetrics()[0];
        $this->assertSame($traceId, (string) $metric->getTraceId());
        $this->assertNull($metric->getSpanId());
    }

    public function testMetricsUseExternalPropagationContextWhenNoLocalSpanExists(): void
    {
        Scope::registerExternalPropagationContext(static function (): array {
            return [
                'trace_id' => '771a43a4192642f0b136d5159a501700',
                'span_id' => '1234567890abcdef',
            ];
        });

        metrics()->count('test-count', 2, ['foo' => 'bar']);
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $metric = StubTransport::$events[0]->getMetrics()[0];
        $this->assertSame('771a43a4192642f0b136d5159a501700', (string) $metric->getTraceId());
        $this->assertSame('1234567890abcdef', (string) $metric->getSpanId());

        Scope::clearExternalPropagationContext();
    }

    public function testMetricsLinkToActiveStreamedSpanAndIgnoreLegacySpan(): void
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

        metrics()->count('inside-child', 1);

        $child->end();
        metrics()->count('inside-segment', 1);

        $segment->end();
        metrics()->count('outside-span', 1);

        StubTransport::$events = [];
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $recorded = StubTransport::$events[0]->getMetrics();
        $this->assertCount(3, $recorded);

        $this->assertSame((string) $segment->getTraceId(), (string) $recorded[0]->getTraceId());
        $this->assertSame((string) $child->getSpanId(), (string) $recorded[0]->getSpanId());

        $this->assertSame((string) $segment->getTraceId(), (string) $recorded[1]->getTraceId());
        $this->assertSame((string) $segment->getSpanId(), (string) $recorded[1]->getSpanId());

        $this->assertSame((string) SentrySdk::getIsolationScope()->getPropagationContext()->getTraceId(), (string) $recorded[2]->getTraceId());
        $this->assertNull($recorded[2]->getSpanId());
    }

    public function testUnsampledNoOpStreamedSpanDoesNotLeakPlaceholderIdsToMetrics(): void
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

        metrics()->count('unsampled-metric', 1);

        $child->end();
        $segment->end();
        metrics()->flush();

        $this->assertCount(1, StubTransport::$events);
        $metric = StubTransport::$events[0]->getMetrics()[0];
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $metric->getTraceId());
        $this->assertNull($metric->getSpanId());
    }

    public function testMetricsUseExternalPropagationContextInStreamModeEvenWithLegacySpan(): void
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
            metrics()->count('external-metric', 1);
            metrics()->flush();

            $this->assertCount(1, StubTransport::$events);
            $metric = StubTransport::$events[0]->getMetrics()[0];
            $this->assertSame('771a43a4192642f0b136d5159a501700', (string) $metric->getTraceId());
            $this->assertSame('1234567890abcdef', (string) $metric->getSpanId());
        } finally {
            Scope::clearExternalPropagationContext();
        }
    }
}
