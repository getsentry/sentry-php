<?php

declare(strict_types=1);

namespace Sentry\Tests\Tracing;

use PHPUnit\Framework\TestCase;
use Sentry\Client;
use Sentry\Options;
use Sentry\Profiling\Profiles;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\Tests\StubTransport;
use Sentry\Tests\TestUtil\ClockMock;
use Sentry\Tracing\NoOpStreamedSpan;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\SpanSampler;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\StreamedSpanStatus;
use Sentry\Tracing\TraceId;

/**
 * @group time-sensitive
 */
final class StreamedSpanTest extends TestCase
{
    public function testSegmentDefaults(): void
    {
        ClockMock::withClockMock(1598660006);

        $traceId = TraceId::generate();
        $span = new StreamedSpan('GET /users', $traceId);

        $this->assertSame('GET /users', $span->getName());
        $this->assertSame($traceId, $span->getTraceId());
        $this->assertNull($span->getParentSpanId());
        $this->assertTrue($span->isSegment());
        $this->assertSame($span, $span->getSegment());
        $this->assertSame(StreamedSpanStatus::ok(), $span->getStatus());
        $this->assertSame(1598660006.0, $span->getStartTimestamp());
        $this->assertNull($span->getEndTimestamp());
        $this->assertSame([
            'sentry.origin' => 'manual',
            'sentry.trace_lifecycle' => 'stream',
        ], $span->getAttributes()->toSimpleArray());
    }

    public function testSegmentWithRemoteParent(): void
    {
        $parentSpanId = SpanId::generate();
        $span = new StreamedSpan('GET /users', TraceId::generate(), [], $parentSpanId);

        $this->assertSame($parentSpanId, $span->getParentSpanId());
        $this->assertTrue($span->isSegment());
    }

    public function testChildReferencesSegment(): void
    {
        $segment = new StreamedSpan('GET /users', TraceId::generate());
        $child = new StreamedSpan('SELECT', $segment->getTraceId(), [], $segment->getSpanId(), $segment);

        $this->assertFalse($child->isSegment());
        $this->assertSame($segment, $child->getSegment());
        $this->assertFalse($child->getSpanId()->isEqualTo($segment->getSpanId()));
    }

    public function testSettersChangeSpan(): void
    {
        $span = new StreamedSpan('raw', TraceId::generate());
        $result = $span->setName('GET /users')
            ->setStatus(StreamedSpanStatus::error())
            ->setAttribute('foo', 'bar')
            ->setAttributes(['foo' => 'baz', 'count' => 2, 'removed' => true])
            ->removeAttribute('removed');

        $this->assertSame($span, $result);
        $this->assertSame('GET /users', $span->getName());
        $this->assertSame(StreamedSpanStatus::error(), $span->getStatus());
        $this->assertSame([
            'sentry.origin' => 'manual',
            'sentry.trace_lifecycle' => 'stream',
            'foo' => 'baz',
            'count' => 2,
        ], $span->getAttributes()->toSimpleArray());
    }

    public function testCloneDoesNotShareAttributes(): void
    {
        $span = new StreamedSpan('job', TraceId::generate(), ['foo' => 'bar']);
        $clone = clone $span;
        $clone->setAttribute('foo', 'baz');

        $this->assertSame('bar', $span->getAttributes()->toSimpleArray()['foo']);
        $this->assertSame('baz', $clone->getAttributes()->toSimpleArray()['foo']);
    }

    public function testStartAttributesOverrideDefaults(): void
    {
        $span = new StreamedSpan('SELECT', TraceId::generate(), ['sentry.origin' => 'auto.db', 'sentry.op' => 'db']);

        $this->assertSame([
            'sentry.origin' => 'auto.db',
            'sentry.trace_lifecycle' => 'stream',
            'sentry.op' => 'db',
        ], $span->getAttributes()->toSimpleArray());
    }

    public function testAttributesWithNonStringKeysAreIgnored(): void
    {
        $span = new StreamedSpan('job', TraceId::generate(), ['foo', 'bar' => 'baz']);
        $span->setAttributes(['qux', '404' => true]);

        $this->assertSame([
            'sentry.origin' => 'manual',
            'sentry.trace_lifecycle' => 'stream',
            'bar' => 'baz',
        ], $span->getAttributes()->toSimpleArray());
    }

    public function testEndUsesCurrentTime(): void
    {
        ClockMock::withClockMock(1598660006);
        $span = new StreamedSpan('job', TraceId::generate());

        ClockMock::withClockMock(1598660010);
        $span->end();

        $this->assertSame(1598660006.0, $span->getStartTimestamp());
        $this->assertSame(1598660010.0, $span->getEndTimestamp());
    }

    public function testCustomTimestamps(): void
    {
        $span = new StreamedSpan('SELECT', TraceId::generate(), [], null, null, 1598660001.5);
        $span->end(1598660002.5);

        $this->assertSame(1598660001.5, $span->getStartTimestamp());
        $this->assertSame(1598660002.5, $span->getEndTimestamp());
    }

    public function testEndingAgainKeepsFirstEndTimestamp(): void
    {
        $span = new StreamedSpan('job', TraceId::generate());
        $span->end(1598660002.5);
        $span->end(1598660009.5);
        $span->end();

        $this->assertSame(1598660002.5, $span->getEndTimestamp());
    }

    public function testSegmentDoesNotReferenceItself(): void
    {
        gc_collect_cycles();

        $span = new StreamedSpan('job', TraceId::generate());
        $span->end();
        unset($span);

        // A cycle would only be freed by the garbage collector, which long-running workers rarely trigger
        $this->assertSame(0, gc_collect_cycles());
    }

    public function testEndAddsSpanToAggregatorOnceAndCloneDropsScope(): void
    {
        StubTransport::$events = [];

        SentrySdk::init(new Client(new Options(), StubTransport::getInstance()));

        $span = new StreamedSpan('job', TraceId::generate(), [], null, null, null, SentrySdk::getIsolationScope());

        $clone = clone $span;
        $clone->end();

        $this->assertSame([], StubTransport::$events);

        $span->end();
        $span->end();

        $this->assertCount(1, StubTransport::$events);
        $this->assertSame($span->getSpanId(), StubTransport::$events[0]->getStreamedSpans()[0]->getSpanId());
    }

    public function testEndSkipsAggregatorForNoOpClient(): void
    {
        SentrySdk::init(new Client(new Options(), StubTransport::getInstance()));

        $scope = SentrySdk::getIsolationScope();
        $segment = new StreamedSpan('job', TraceId::generate(), [], null, null, null, $scope);
        $child = new StreamedSpan('SELECT', $segment->getTraceId(), [], $segment->getSpanId(), $segment, null, $scope);

        SentrySdk::init();

        $child->end();
        $segment->end();
        SentrySdk::flush();

        $this->assertSame([], StubTransport::$events);
    }

    public function testOverlappingSpansDoNotKeepEndedSpansInMemory(): void
    {
        $scope = new IsolationScope();
        $destroyed = 0;
        $previous = null;

        for ($i = 0; $i < 10; ++$i) {
            $span = new class('job', TraceId::generate(), [], null, null, null, $scope, true) extends StreamedSpan {
                /**
                 * @var callable|null
                 */
                public $onDestruct;

                public function __destruct()
                {
                    ($this->onDestruct)();
                }
            };
            $span->onDestruct = static function () use (&$destroyed): void {
                ++$destroyed;
            };

            // Each span starts before the previous one ends
            if ($previous !== null) {
                $previous->end();
            }

            $previous = $span;
        }

        // The last span is still active and keeps the one it replaced
        $this->assertSame(8, $destroyed);

        $span->end();

        $this->assertNull($scope->getStreamedSpan());
    }

    public function testSetFlagRecordsAttributesUpToLimitAndUpdatesExisting(): void
    {
        $span = new StreamedSpan('job', TraceId::generate());

        $span->setFlag('first', true);
        foreach (range(2, Span::MAX_FLAGS) as $i) {
            $span->setFlag("flag_{$i}", true);
        }

        // Updating an existing flag still works at the limit, while a new flag is ignored
        $span->setFlag('first', false);
        $span->setFlag('overflow', true);

        $attributes = $span->getAttributes()->toSimpleArray();

        $this->assertFalse($attributes['flag.evaluation.first']);
        $this->assertTrue($attributes['flag.evaluation.flag_10']);
        $this->assertArrayNotHasKey('flag.evaluation.overflow', $attributes);
    }

    public function testGetTraceContextReturnsSpanMetadata(): void
    {
        $traceId = new TraceId('566e3688a61d4bc888951642d6f14a19');
        $parentSpanId = new SpanId('566e3688a61d4bc8');
        $span = new StreamedSpan('SELECT 1', $traceId, [
            'sentry.op' => 'db.sql.query',
            'sentry.origin' => 'auto.db',
        ], $parentSpanId);

        $this->assertSame([
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'span_id' => (string) $span->getSpanId(),
            'parent_span_id' => '566e3688a61d4bc8',
            'op' => 'db.sql.query',
            'origin' => 'auto.db',
        ], $span->getTraceContext(PropagationContext::fromDefaults()));

        $minimal = new StreamedSpan('job', $traceId, ['sentry.origin' => '']);

        $this->assertSame([
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'span_id' => (string) $minimal->getSpanId(),
        ], $minimal->getTraceContext(PropagationContext::fromDefaults()));
    }

    /**
     * @requires extension excimer
     */
    public function testContinuousProfilerAttributesAreAttachedWhenProfilerIsRunning(): void
    {
        SentrySdk::init(new Client(new Options([
            'profile_session_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $profiler = Profiles::getInstance()->continuousProfiler();
        $profiler->start();

        $profilerId = $profiler->getProfilerId();
        $this->assertNotNull($profilerId);

        $segment = new StreamedSpan('GET /users', TraceId::generate());
        $child = new StreamedSpan('SELECT 1', $segment->getTraceId(), [], $segment->getSpanId(), $segment);
        $explicit = new StreamedSpan('custom', $segment->getTraceId(), [
            'thread.id' => '42',
            'thread.name' => 'worker',
            'sentry.profiler_id' => 'custom-profiler',
        ]);
        $noOp = new NoOpStreamedSpan();

        $profiler->stop();

        $unprofiled = new StreamedSpan('after', $segment->getTraceId(), [], $segment->getSpanId(), $segment);

        $expected = [
            'sentry.origin' => 'manual',
            'sentry.trace_lifecycle' => 'stream',
            'thread.id' => '0',
            'thread.name' => 'main',
            'sentry.profiler_id' => $profilerId,
        ];

        $this->assertSame($expected, $segment->getAttributes()->toSimpleArray());
        $this->assertSame($expected, $child->getAttributes()->toSimpleArray());
        $this->assertSame([
            'sentry.origin' => 'manual',
            'sentry.trace_lifecycle' => 'stream',
            'thread.id' => '42',
            'thread.name' => 'worker',
            'sentry.profiler_id' => 'custom-profiler',
        ], $explicit->getAttributes()->toSimpleArray());
        $this->assertSame([], $noOp->getAttributes()->toSimpleArray());
        $this->assertSame([
            'sentry.origin' => 'manual',
            'sentry.trace_lifecycle' => 'stream',
        ], $unprofiled->getAttributes()->toSimpleArray());
    }

    /**
     * @requires extension excimer
     */
    public function testCloningRunningSegmentDoesNotStopContinuousProfiler(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'profile_session_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $profiler = Profiles::getInstance()->continuousProfiler();
        $segment = SpanSampler::startSpan('GET /users');

        $this->assertTrue($profiler->isRunning());

        $clone = clone $segment;
        $clone->end();

        $this->assertTrue($profiler->isRunning());

        $segment->end();

        $this->assertFalse($profiler->isRunning());
    }

    /**
     * @requires extension excimer
     */
    public function testEndReleasesContinuousProfilerRootEvenWithNoOpClient(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'profile_session_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $profiler = Profiles::getInstance()->continuousProfiler();
        $segment = SpanSampler::startSpan('GET /users');

        $this->assertTrue($profiler->isRunning());

        SentrySdk::init();

        $segment->end();

        $this->assertFalse($profiler->isRunning());
    }
}
