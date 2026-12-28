<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Sentry\Attributes\AttributeBag;
use Sentry\NoOpClient;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;

/**
 * This class stores all the information about a span that is sent on its own
 * instead of as part of a transaction.
 */
class StreamedSpan
{
    /**
     * @var string
     */
    private $name;

    /**
     * @var TraceId
     */
    private $traceId;

    /**
     * @var SpanId
     */
    private $spanId;

    /**
     * @var SpanId|null
     */
    private $parentSpanId;

    /**
     * @var self|null The segment this span belongs to or null if this span is the segment.
     *                Referencing itself would keep the span alive until the next garbage collection.
     */
    private $segment;

    /**
     * @var StreamedSpanStatus
     */
    private $status;

    /**
     * @var float
     */
    private $startTimestamp;

    /**
     * @var float|null
     */
    private $endTimestamp;

    /**
     * @var AttributeBag
     */
    private $attributes;

    /**
     * @var IsolationScope|null
     */
    private $scope;

    /**
     * @var self|null The active span on the scope that this span replaced
     */
    private $previousSpan;

    /**
     * @param array<array-key, mixed> $attributes
     * @param SpanId|null             $parentSpanId The parent, which can be a span of another service
     * @param self|null               $segment      The segment this span belongs to or null to create a segment
     *
     * @internal
     */
    public function __construct(
        string $name,
        TraceId $traceId,
        array $attributes = [],
        ?SpanId $parentSpanId = null,
        ?self $segment = null,
        ?float $startTimestamp = null,
        ?IsolationScope $scope = null,
        bool $active = false
    ) {
        $this->name = $name;
        $this->traceId = $traceId;
        $this->spanId = SpanId::generate();
        $this->parentSpanId = $parentSpanId;
        $this->segment = $segment;
        $this->status = StreamedSpanStatus::ok();
        $this->startTimestamp = $startTimestamp ?? microtime(true);
        $this->attributes = new AttributeBag();
        $this->setAttributes([
            'sentry.origin' => 'manual',
            'sentry.trace_lifecycle' => 'stream',
        ]);
        $this->setAttributes($attributes);
        $this->scope = $scope;

        if ($active && $scope !== null) {
            $this->previousSpan = $scope->getStreamedSpan();

            // Otherwise overlapping spans would keep all spans before them in memory
            if ($this->previousSpan !== null) {
                $this->previousSpan->skipEndedPreviousSpans();
            }

            $scope->setStreamedSpan($this);
        }
    }

    public function __clone()
    {
        $this->attributes = clone $this->attributes;
        $this->scope = null;
        $this->previousSpan = null;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return $this
     */
    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getTraceId(): TraceId
    {
        return $this->traceId;
    }

    public function getSpanId(): SpanId
    {
        return $this->spanId;
    }

    public function getParentSpanId(): ?SpanId
    {
        return $this->parentSpanId;
    }

    /**
     * Gets the span that represents the work of this service, which is the
     * span itself if it is the segment.
     *
     * @internal
     */
    public function getSegment(): self
    {
        return $this->segment ?? $this;
    }

    /**
     * @internal
     */
    public function isSegment(): bool
    {
        return $this->segment === null;
    }

    public function getStatus(): StreamedSpanStatus
    {
        return $this->status;
    }

    /**
     * @return $this
     */
    public function setStatus(StreamedSpanStatus $status): self
    {
        $this->status = $status;

        return $this;
    }

    public function getStartTimestamp(): float
    {
        return $this->startTimestamp;
    }

    public function getEndTimestamp(): ?float
    {
        return $this->endTimestamp;
    }

    public function getAttributes(): AttributeBag
    {
        return $this->attributes;
    }

    /**
     * @param mixed $value
     *
     * @return $this
     */
    public function setAttribute(string $key, $value): self
    {
        $this->attributes->set($key, $value);

        return $this;
    }

    /**
     * Sets multiple attributes. Entries with a non-string key are ignored.
     *
     * @param array<array-key, mixed> $attributes
     *
     * @return $this
     */
    public function setAttributes(array $attributes): self
    {
        foreach (array_keys($attributes) as $key) {
            if (\is_string($key)) {
                $this->attributes->set($key, $attributes[$key]);
            }
        }

        return $this;
    }

    /**
     * @return $this
     */
    public function removeAttribute(string $key): self
    {
        $this->attributes->forget($key);

        return $this;
    }

    /**
     * Ends the span. Calling this method again has no effect.
     *
     * @param float|null $endTimestamp The end timestamp in seconds or null to use the current time
     */
    public function end(?float $endTimestamp = null): void
    {
        if ($this->endTimestamp !== null) {
            return;
        }

        $this->endTimestamp = $endTimestamp ?? microtime(true);
        $scope = $this->restoreScope();

        if ($scope === null) {
            return;
        }

        $client = SentrySdk::getClient($scope);

        if ($client instanceof NoOpClient) {
            return;
        }

        SentrySdk::getCurrentRuntimeContext()->getSpansAggregator()->add($this, $client, $scope);
    }

    /**
     * Restores the previous active span on the owning scope when this span is
     * still active, skipping any earlier spans that have already ended.
     */
    protected function restoreScope(): ?IsolationScope
    {
        $scope = $this->scope;
        $this->scope = null;

        if ($scope !== null && $scope->getStreamedSpan() === $this) {
            $this->skipEndedPreviousSpans();
            $scope->setStreamedSpan($this->previousSpan);
            $this->previousSpan = null;
        }

        return $scope;
    }

    private function skipEndedPreviousSpans(): void
    {
        // The scope is removed when a span ends
        while ($this->previousSpan !== null && $this->previousSpan->scope === null) {
            $this->previousSpan = $this->previousSpan->previousSpan;
        }
    }
}
