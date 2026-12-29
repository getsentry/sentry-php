<?php

declare(strict_types=1);

namespace Sentry\State;

use Sentry\Breadcrumb;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\Span;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\Transaction;
use Sentry\Util\DebugType;

/**
 * The scope holds data that should implicitly be sent with Sentry events. It
 * can hold context data, extra parameters, level overrides, fingerprints etc.
 */
class IsolationScope extends MutableScope
{
    /**
     * @var Span|null Set a Span on the Scope
     */
    private $span;

    /**
     * @var StreamedSpan|null The active streamed span on this scope
     */
    private $streamedSpan;

    public function __construct(?PropagationContext $propagationContext = null)
    {
        parent::__construct();
        $this->scopeData->setPropagationContext($propagationContext ?? PropagationContext::fromDefaults());
    }

    /**
     * Gets the breadcrumbs.
     *
     * @return Breadcrumb[]
     */
    public function getBreadcrumbs(): array
    {
        return $this->scopeData->getBreadcrumbs();
    }

    /**
     * Add the given breadcrumb to the scope.
     *
     * @param Breadcrumb $breadcrumb     The breadcrumb to add
     * @param int|null   $maxBreadcrumbs The maximum number of breadcrumbs to record, or null to use the client option
     *
     * @return $this
     */
    public function addBreadcrumb(Breadcrumb $breadcrumb, ?int $maxBreadcrumbs = null): self
    {
        BreadcrumbRecorder::recordWithOptions(SentrySdk::getClient($this)->getOptions(), $this, $breadcrumb, $maxBreadcrumbs);

        return $this;
    }

    /**
     * Appends an already-processed breadcrumb to the scope without invoking `before_breadcrumb`.
     *
     * @internal
     */
    public function recordBreadcrumb(Breadcrumb $breadcrumb, int $maxBreadcrumbs = Options::DEFAULT_MAX_BREADCRUMBS): void
    {
        $this->scopeData->addBreadcrumb($breadcrumb, $maxBreadcrumbs);
    }

    /**
     * Clears all the breadcrumbs.
     *
     * @return $this
     */
    public function clearBreadcrumbs(): self
    {
        $this->scopeData->clearBreadcrumbs();

        return $this;
    }

    /**
     * Adds a feature flag to the scope. Non-boolean values are ignored.
     *
     * @param bool $result The boolean evaluation result
     *
     * @return $this
     */
    public function addFeatureFlag(string $key, $result): self
    {
        // @mago-expect analysis:redundant-type-comparison
        if (!\is_bool($result)) {
            SentrySdk::getClient($this)->getOptions()->getLoggerOrNullLogger()->debug(
                \sprintf('Dropping feature flag "%s" because its value is of type "%s" instead of bool.', $key, DebugType::getDebugType($result))
            );

            return $this;
        }

        $this->scopeData->addFeatureFlag($key, $result);

        $span = $this->getActiveSpan();
        if ($span !== null) {
            $span->setFlag($key, $result);
        }

        return $this;
    }

    /**
     * Clears event payload data and the active span from the scope. The client
     * binding and event processors are preserved.
     *
     * @return $this
     */
    public function clear(): MutableScope
    {
        parent::clear();
        $this->span = null;
        $this->streamedSpan = null;

        return $this;
    }

    /**
     * Returns the span that is on the scope.
     */
    public function getSpan(): ?Span
    {
        return $this->span;
    }

    /**
     * Sets the span on the scope.
     *
     * @param Span|null $span The span
     *
     * @return $this
     */
    public function setSpan(?Span $span): self
    {
        $this->span = $span;

        return $this;
    }

    /**
     * Returns the active streamed span on this scope.
     *
     * @internal
     */
    public function getStreamedSpan(): ?StreamedSpan
    {
        return $this->streamedSpan;
    }

    /**
     * Sets the active streamed span on this scope.
     *
     * @internal
     *
     * @return $this
     */
    public function setStreamedSpan(?StreamedSpan $span): self
    {
        $this->streamedSpan = $span;

        return $this;
    }

    /**
     * Returns the transaction attached to the scope (if there is one).
     */
    public function getTransaction(): ?Transaction
    {
        if ($this->span !== null) {
            return $this->span->getTransaction();
        }

        return null;
    }

    public function hasExternalPropagationContext(): bool
    {
        return $this->getActiveSpan() === null && self::getExternalPropagationContext() !== null;
    }

    public function getPropagationContext(): PropagationContext
    {
        return $this->scopeData->getPropagationContext();
    }

    public function setPropagationContext(PropagationContext $propagationContext): self
    {
        $this->scopeData->setPropagationContext($propagationContext);

        return $this;
    }

    /**
     * @return array{
     *     trace_id: string,
     *     span_id: string,
     *     parent_span_id?: string,
     *     data?: array<string, mixed>,
     *     description?: string,
     *     op?: string,
     *     status?: string,
     *     tags?: array<string, string>,
     *     origin?: string
     * }
     */
    public function getTraceContext(): array
    {
        $span = $this->getActiveSpan();
        if ($span !== null) {
            return $span->getTraceContext();
        }

        return self::getExternalPropagationContext() ?? $this->scopeData->getPropagationContext()->getTraceContext();
    }

    /**
     * Returns the active span of the API that is used with the current trace lifecycle.
     *
     * @return Span|StreamedSpan|null
     */
    private function getActiveSpan()
    {
        if ($this->span === null && $this->streamedSpan === null) {
            return null;
        }

        return SentrySdk::getClient($this)->getOptions()->getTraceLifecycle() === 'stream' ? $this->streamedSpan : $this->span;
    }
}
