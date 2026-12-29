<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Sentry\Attributes\AttributeBag;
use Sentry\NoOpClient;
use Sentry\Options;
use Sentry\Profiling\ProfileChunk;
use Sentry\Profiling\Profiles;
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
     * @var DynamicSamplingContext|null
     */
    protected $dynamicSamplingContext;

    /**
     * @var float|null
     */
    protected $sampleRate;

    /**
     * @var float|null
     */
    protected $sampleRand;

    /**
     * @var array<string, true>
     */
    private $flags = [];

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
        $this->linkToProfiler();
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
     * Links the span to the continuous profiler if it is running. Attributes that were set explicitly are kept.
     *
     * @internal
     */
    public function linkToProfiler(): void
    {
        $profilerId = Profiles::getInstance()->continuousProfiler()->getProfilerId();

        if ($profilerId !== null) {
            $this->attributes->setMissing('thread.id', ProfileChunk::THREAD_ID);
            $this->attributes->setMissing('thread.name', ProfileChunk::THREAD_NAME);
            $this->attributes->setMissing('sentry.profiler_id', $profilerId);
        }
    }

    /**
     * Copies only the name and attributes from another span, keeping IDs,
     * segment, status, and timestamps intact.
     *
     * @internal
     */
    public function copyNameAndAttributesFrom(self $span): void
    {
        $this->name = $span->name;
        $this->attributes = clone $span->attributes;
    }

    /**
     * Records a feature flag evaluation as a span attribute, up to {@see Span::MAX_FLAGS} unique flags.
     *
     * @internal
     *
     * @return $this
     */
    public function setFlag(string $key, bool $result): self
    {
        if (isset($this->flags[$key]) || \count($this->flags) < Span::MAX_FLAGS) {
            $this->flags[$key] = true;
            $this->attributes->set("flag.evaluation.{$key}", $result);
        }

        return $this;
    }

    /**
     * Gets the data in a format suitable for storage in the "trace" context.
     *
     * @internal
     *
     * @return array{
     *     trace_id: string,
     *     span_id: string,
     *     parent_span_id?: string,
     *     op?: string,
     *     origin?: string
     * }
     */
    public function getTraceContext(): array
    {
        $result = [
            'trace_id' => (string) $this->traceId,
            'span_id' => (string) $this->spanId,
        ];

        if ($this->parentSpanId !== null) {
            $result['parent_span_id'] = (string) $this->parentSpanId;
        }

        $op = $this->attributes->get('sentry.op');
        $opValue = $op !== null ? $op->getValue() : null;
        if (\is_string($opValue) && $opValue !== '') {
            $result['op'] = $opValue;
        }

        $origin = $this->attributes->get('sentry.origin');
        $originValue = $origin !== null ? $origin->getValue() : null;
        if (\is_string($originValue) && $originValue !== '') {
            $result['origin'] = $originValue;
        }

        return $result;
    }

    /**
     * Stores sampling metadata for a service span so its DSC can be frozen lazily.
     *
     * @internal
     *
     * @return $this
     */
    public function setSamplingMetadata(?float $sampleRate, float $sampleRand, ?DynamicSamplingContext $dynamicSamplingContext = null): self
    {
        $this->sampleRate = $sampleRate;
        $this->sampleRand = $sampleRand;
        $this->dynamicSamplingContext = $dynamicSamplingContext;

        return $this;
    }

    /**
     * Returns the `sentry-trace` header value for this span.
     *
     * @internal
     */
    public function toTraceparent(?IsolationScope $scope = null): string
    {
        return \sprintf('%s-%s-1', (string) $this->traceId, (string) $this->spanId);
    }

    /**
     * Gets (and lazily freezes) the dynamic sampling context of this span's segment.
     *
     * @internal
     */
    public function getDynamicSamplingContext(Options $options): ?DynamicSamplingContext
    {
        if ($this->segment !== null) {
            return $this->segment->getDynamicSamplingContext($options);
        }

        if ($this->dynamicSamplingContext !== null) {
            return $this->dynamicSamplingContext;
        }

        if ($this->sampleRand === null) {
            return null;
        }

        $this->dynamicSamplingContext = DynamicSamplingContext::fromStreamedSpan(
            $this,
            $options,
            $this->sampleRate,
            $this->sampleRand
        );

        return $this->dynamicSamplingContext;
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

        if ($this->isSegment()) {
            Profiles::getInstance()->continuousProfiler()->stopForRootSpan((string) $this->spanId);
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
