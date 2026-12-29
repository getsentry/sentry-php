<?php

declare(strict_types=1);

namespace Sentry\Tests\Tracing;

use PHPUnit\Framework\TestCase;
use Sentry\ClientReport\Reason;
use Sentry\State\IsolationScope;
use Sentry\Tracing\NoOpStreamedSpan;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\StreamedSpanStatus;
use Sentry\Tracing\TraceId;

final class NoOpStreamedSpanTest extends TestCase
{
    public function testRecordsNoData(): void
    {
        $span = new NoOpStreamedSpan();
        $result = $span->setName('GET /users')
            ->setStatus(StreamedSpanStatus::error())
            ->setAttribute('foo', 'bar')
            ->setAttributes(['bar' => 'baz'])
            ->removeAttribute('foo');
        $span->getAttributes()->set('foo', 'bar');
        $span->end();

        $this->assertSame($span, $result);
        $this->assertSame(StreamedSpanStatus::ok(), $span->getStatus());
        $this->assertSame([], $span->getAttributes()->all());
        $this->assertNull($span->getEndTimestamp());
    }

    public function testKeepsItsName(): void
    {
        $span = new NoOpStreamedSpan(null, null, null, '/users/1');

        $this->assertSame('/users/1', $span->getName());
        $this->assertSame('GET /users/{id}', $span->setName('GET /users/{id}')->getName());
    }

    public function testUsesPlaceholderIds(): void
    {
        $span = new NoOpStreamedSpan();

        $this->assertSame('00000000000000000000000000000000', (string) $span->getTraceId());
        $this->assertSame('0000000000000000', (string) $span->getSpanId());
        $this->assertNull($span->getParentSpanId());
    }

    public function testToTraceparentUsesPropagationContextInsteadOfPlaceholderIds(): void
    {
        $propagationContext = PropagationContext::fromDefaults();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('566e3688a61d4bc8'));

        $segment = new NoOpStreamedSpan(null, null, $propagationContext);
        $child = new NoOpStreamedSpan(null, $segment);

        $this->assertSame('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-0', $segment->toTraceparent());
        $this->assertSame('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-0', $child->toTraceparent());

        $scope = new IsolationScope($propagationContext);
        $detached = new NoOpStreamedSpan();

        $this->assertSame('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-0', $detached->toTraceparent($scope));
        $this->assertSame('', $detached->toTraceparent());
    }

    public function testGetTraceContextUsesPropagationContextInsteadOfPlaceholderIds(): void
    {
        $segmentContext = PropagationContext::fromDefaults();
        $segmentContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $segmentContext->setSpanId(new SpanId('566e3688a61d4bc8'));
        $segmentContext->setParentSpanId(new SpanId('1111111111111111'));

        $segment = new NoOpStreamedSpan(null, null, $segmentContext);
        $child = new NoOpStreamedSpan(null, $segment);
        $detached = new NoOpStreamedSpan();

        $expectedSegmentTraceContext = [
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'span_id' => '566e3688a61d4bc8',
            'parent_span_id' => '1111111111111111',
        ];

        $this->assertSame($segmentContext, $segment->getPropagationContext());
        $this->assertSame($segmentContext, $child->getPropagationContext());
        $this->assertNull($detached->getPropagationContext());
        $this->assertSame($expectedSegmentTraceContext, $segment->getTraceContext());
        $this->assertSame($expectedSegmentTraceContext, $child->getTraceContext());
    }

    public function testSetFlagDoesNothing(): void
    {
        $span = new NoOpStreamedSpan();

        $this->assertSame($span, $span->setFlag('feature', true));
        $this->assertSame([], $span->getAttributes()->all());
    }

    public function testDropReasonAndRecordedParent(): void
    {
        $defaultNoOp = new NoOpStreamedSpan();
        $this->assertSame(Reason::sampleRate(), $defaultNoOp->getDropReason());
        $this->assertNull($defaultNoOp->getRecordedParent());

        $ignoredSegment = new NoOpStreamedSpan(null, null, null, 'GET /health', Reason::ignored());
        $ignoredChildOfSegment = new NoOpStreamedSpan(null, $ignoredSegment);

        $this->assertSame(Reason::ignored(), $ignoredSegment->getDropReason());
        $this->assertSame(Reason::ignored(), $ignoredChildOfSegment->getDropReason());

        $recorded = new StreamedSpan('GET /users', TraceId::generate());
        $ignoredChild = new NoOpStreamedSpan(null, null, null, 'middleware', null, $recorded);

        $this->assertSame($recorded, $ignoredChild->getRecordedParent());
    }

    public function testActiveNoOpSpanRestoresPreviousSpanOnEnd(): void
    {
        $scope = new IsolationScope();
        $previous = new StreamedSpan('previous', TraceId::generate(), [], null, null, null, $scope, true);
        $noOp = new NoOpStreamedSpan($scope);

        $this->assertSame($noOp, $scope->getStreamedSpan());

        $noOp->end();
        $noOp->end();

        $this->assertSame($previous, $scope->getStreamedSpan());
        $this->assertNull($noOp->getEndTimestamp());
    }
}
