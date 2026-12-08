<?php

declare(strict_types=1);

namespace Sentry\State;

use Sentry\SentrySdk;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\Span;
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

    public function __construct(?PropagationContext $propagationContext = null)
    {
        parent::__construct();
        $this->scopeData->setPropagationContext($propagationContext ?? PropagationContext::fromDefaults());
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

        if ($this->span !== null) {
            $this->span->setFlag($key, $result);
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
        return $this->span === null && self::getExternalPropagationContext() !== null;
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
        if ($this->span !== null) {
            return $this->span->getTraceContext();
        }

        return self::getExternalPropagationContext() ?? $this->scopeData->getPropagationContext()->getTraceContext();
    }
}
