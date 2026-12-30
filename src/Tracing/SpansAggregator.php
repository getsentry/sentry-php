<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Sentry\ClientInterface;
use Sentry\Event;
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
     * @var array<string, array{client: ClientInterface, spans: StreamedSpan[]}>
     */
    private $buffers = [];

    /**
     * Adds an ended span. The spans of its trace are sent when the span is a
     * segment or when the `span_flush_threshold` option is reached.
     */
    public function add(StreamedSpan $span, ClientInterface $client): void
    {
        $key = spl_object_id($client) . ':' . (string) $span->getTraceId();

        if (!isset($this->buffers[$key])) {
            $this->buffers[$key] = ['client' => $client, 'spans' => []];
        }

        $this->buffers[$key]['spans'][] = $span;

        if ($span->isSegment() || \count($this->buffers[$key]['spans']) >= $client->getOptions()->getSpanFlushThreshold()) {
            $spans = $this->buffers[$key]['spans'];
            unset($this->buffers[$key]);

            $this->capture($spans, $client);
        }
    }

    public function flush(?IsolationScope $isolationScope = null): void
    {
        $buffers = $this->buffers;
        $this->buffers = [];

        foreach ($buffers as $buffer) {
            $this->capture($buffer['spans'], $buffer['client'], $isolationScope);
        }
    }

    /**
     * @param StreamedSpan[] $spans
     */
    private function capture(array $spans, ClientInterface $client, ?IsolationScope $isolationScope = null): void
    {
        foreach (array_chunk($spans, self::MAX_SPANS_PER_ENVELOPE) as $chunk) {
            $client->captureEvent(Event::createSpans()->setStreamedSpans($chunk), null, $isolationScope);
        }
    }
}
