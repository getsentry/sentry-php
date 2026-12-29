<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Sentry\Attributes\AttributeBag;
use Sentry\Options;
use Sentry\State\IsolationScope;

/**
 * This class is a streamed span that records no data and is never sent. It is
 * used when a span should not be recorded, e.g. because its trace is unsampled.
 * It only keeps its name, which is used as the transaction name of errors.
 */
final class NoOpStreamedSpan extends StreamedSpan
{
    /**
     * @var PropagationContext|null
     */
    private $propagationContext;

    /**
     * @internal
     */
    public function __construct(
        ?IsolationScope $scope = null,
        ?self $segment = null,
        ?PropagationContext $propagationContext = null,
        string $name = ''
    ) {
        parent::__construct($name, new TraceId('00000000000000000000000000000000'), [], null, $segment, null, $scope, $scope !== null);
        $this->propagationContext = $propagationContext;
    }

    public function getSpanId(): SpanId
    {
        return new SpanId('0000000000000000');
    }

    public function setStatus(StreamedSpanStatus $status): StreamedSpan
    {
        return $this;
    }

    public function getAttributes(): AttributeBag
    {
        return new AttributeBag();
    }

    public function setAttribute(string $key, $value): StreamedSpan
    {
        return $this;
    }

    public function setAttributes(array $attributes): StreamedSpan
    {
        return $this;
    }

    public function removeAttribute(string $key): StreamedSpan
    {
        return $this;
    }

    public function setFlag(string $key, bool $result): StreamedSpan
    {
        return $this;
    }

    /**
     * Returns the propagation context captured by this no-op span's segment, if any.
     *
     * @internal
     */
    public function getPropagationContext(): ?PropagationContext
    {
        $segment = $this->getSegment();

        return $segment instanceof self ? $segment->propagationContext : null;
    }

    public function getTraceContext(): array
    {
        return ($this->getPropagationContext() ?? PropagationContext::fromDefaults())->getTraceContext();
    }

    public function toTraceparent(?IsolationScope $scope = null): string
    {
        $propagationContext = $this->getPropagationContext() ?? ($scope !== null ? $scope->getPropagationContext() : null);

        if ($propagationContext === null) {
            return '';
        }

        return \sprintf('%s-%s-0', (string) $propagationContext->getTraceId(), (string) $propagationContext->getSpanId());
    }

    public function getDynamicSamplingContext(Options $options): ?DynamicSamplingContext
    {
        $segment = $this->getSegment();

        if ($segment !== $this) {
            return $segment->getDynamicSamplingContext($options);
        }

        if ($this->dynamicSamplingContext !== null) {
            return $this->dynamicSamplingContext;
        }

        if ($this->propagationContext === null || $this->sampleRand === null) {
            return null;
        }

        $this->dynamicSamplingContext = DynamicSamplingContext::fromUnsampledPropagationContext(
            $options,
            $this->propagationContext,
            $this->sampleRate,
            $this->sampleRand
        );

        return $this->dynamicSamplingContext;
    }

    public function end(?float $endTimestamp = null): void
    {
        $this->restoreScope();
    }
}
