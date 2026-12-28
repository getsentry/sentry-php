<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Sentry\Attributes\AttributeBag;
use Sentry\State\IsolationScope;

/**
 * This class is a streamed span that records no data and is never sent. It is
 * used when a span should not be recorded, e.g. because its trace is unsampled.
 */
final class NoOpStreamedSpan extends StreamedSpan
{
    /**
     * @internal
     */
    public function __construct(?IsolationScope $scope = null)
    {
        parent::__construct('', new TraceId('00000000000000000000000000000000'), [], null, null, null, $scope, $scope !== null);
    }

    public function setName(string $name): StreamedSpan
    {
        return $this;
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

    public function end(?float $endTimestamp = null): void
    {
        $this->restoreScope();
    }
}
