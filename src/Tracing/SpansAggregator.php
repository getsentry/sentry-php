<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Sentry\Attributes\AttributeBag;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;

/**
 * Buffers ended spans per client and trace, since an envelope can only contain
 * the spans of a single trace.
 *
 * @internal
 */
final class SpansAggregator
{
    /**
     * The maximum number of spans in an envelope.
     */
    private const MAX_SPANS_PER_ENVELOPE = 1000;

    /**
     * The maximum estimated payload size in bytes before a trace buffer is flushed early.
     */
    private const MAX_BUFFER_SIZE = 5 * 1024 * 1024;

    /**
     * @var array<string, SpanBuffer>
     */
    private $buffers = [];

    /**
     * @var bool
     */
    private $inBeforeSendSpan = false;

    public function isInBeforeSendSpan(): bool
    {
        return $this->inBeforeSendSpan;
    }

    /**
     * Adds an ended span. The spans of its trace are sent when the span is a
     * segment, when the `span_flush_threshold` option is reached, or when the
     * estimated size of the buffer reaches the size limit.
     */
    public function add(StreamedSpan $span, ClientInterface $client, ?IsolationScope $isolationScope = null): void
    {
        $segment = $span->getSegment();

        // Work on a copy, so that changes made after the span ended are not sent
        $span = clone $span;
        $this->applySegmentAttributes($span);
        // The user can be resolved by a callback that adds spans itself, so this must happen before the buffer is used
        $this->applyUserAttributes($span, $isolationScope);

        $key = spl_object_id($client) . ':' . (string) $span->getTraceId();
        $buffer = $this->buffers[$key] ?? new SpanBuffer($client, $segment);

        $buffer->applyClientAttributes($span);
        $this->applyBeforeSendSpan($span, $client);

        // The callback can flush the buffers or end other spans, so the buffer must be looked up again
        $buffer = $this->buffers[$key] ?? $buffer;
        $buffer->add($span);
        $this->buffers[$key] = $buffer;

        if (
            $span->isSegment()
            || \count($buffer) >= $client->getOptions()->getSpanFlushThreshold()
            || $buffer->getEstimatedSize() >= self::MAX_BUFFER_SIZE
        ) {
            unset($this->buffers[$key]);

            $this->capture($buffer, $isolationScope);
        }
    }

    public function flush(?IsolationScope $isolationScope = null): void
    {
        $buffers = $this->buffers;
        $this->buffers = [];

        foreach ($buffers as $buffer) {
            $this->capture($buffer, $isolationScope);
        }
    }

    private function applySegmentAttributes(StreamedSpan $span): void
    {
        $segment = $span->getSegment();

        // The name of the segment can change until the span ends, so it is not set when the span starts
        $span->setAttribute('sentry.segment.id', (string) $segment->getSpanId());
        $span->setAttribute('sentry.segment.name', $segment->getName());

        if ($span->isSegment()) {
            $span->getAttributes()->setMissing('sentry.segment.name.source', (string) TransactionSource::custom());
        }
    }

    private function applyUserAttributes(StreamedSpan $span, ?IsolationScope $isolationScope): void
    {
        $user = SentrySdk::getGlobalScope()->getMergedUser($isolationScope ?? SentrySdk::getIsolationScope());

        if ($user !== null) {
            $span->getAttributes()->addMissing(AttributeBag::fromNonEmpty([
                'user.id' => (string) $user->getId(),
                'user.email' => $user->getEmail(),
                'user.name' => $user->getUsername(),
                'user.ip_address' => $user->getIpAddress(),
            ]));
        }
    }

    private function applyBeforeSendSpan(StreamedSpan $span, ClientInterface $client): void
    {
        $options = $client->getOptions();
        $beforeSendSpan = $options->getBeforeSendSpanCallback();

        if ($beforeSendSpan === null) {
            return;
        }

        // Spans that were started before can end inside the callback, so this method can call itself
        $wasInBeforeSendSpan = $this->inBeforeSendSpan;
        $this->inBeforeSendSpan = true;

        try {
            $result = $beforeSendSpan(clone $span);
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $options->getLoggerOrNullLogger()->error(
                \sprintf('The "before_send_span" callback failed with exception: "%s".', $exception->getMessage())
            );

            return;
        } finally {
            $this->inBeforeSendSpan = $wasInBeforeSendSpan;
        }

        // @mago-expect analysis:redundant-type-comparison
        if (!$result instanceof StreamedSpan || $result instanceof NoOpStreamedSpan) {
            $options->getLoggerOrNullLogger()->warning(
                'The "before_send_span" callback must return a StreamedSpan instance; spans cannot be dropped here. Use "ignore_spans" instead. Keeping the original span.'
            );

            return;
        }

        $span->copyNameAndAttributesFrom($result);
    }

    private function capture(SpanBuffer $buffer, ?IsolationScope $isolationScope = null): void
    {
        $client = $buffer->getClient();
        $dynamicSamplingContext = $buffer->getSegment()->getDynamicSamplingContext($client->getOptions());

        foreach (array_chunk($buffer->drain(), self::MAX_SPANS_PER_ENVELOPE) as $chunk) {
            $event = Event::createSpans()->setStreamedSpans($chunk);

            if ($dynamicSamplingContext !== null) {
                $event->setSdkMetadata('dynamic_sampling_context', $dynamicSamplingContext);
            }

            $client->captureEvent($event, null, $isolationScope);
        }
    }
}
