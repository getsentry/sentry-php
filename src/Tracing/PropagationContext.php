<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\Tracing\Traits\TraceHeaderParserTrait;
use Sentry\Util\Random;

final class PropagationContext
{
    use TraceHeaderParserTrait;

    /**
     * @var TraceId The trace id
     */
    private $traceId;

    /**
     * @var SpanId The span id
     */
    private $spanId;

    /**
     * @var SpanId|null The parent span id
     */
    private $parentSpanId;

    /**
     * @var bool|null The parent's sampling decision
     */
    private $parentSampled;

    /**
     * @var float|null The parent's sampling rate
     */
    private $parentSamplingRate;

    /**
     * @var float|null
     */
    private $sampleRand;

    /**
     * @var DynamicSamplingContext|null The dynamic sampling context
     */
    private $dynamicSamplingContext;

    /**
     * @var bool Whether this propagation context was populated from incoming trace data
     */
    private $hasIncomingTrace = false;

    private function __construct()
    {
    }

    public static function fromDefaults(): self
    {
        $context = new self();

        $context->traceId = TraceId::generate();
        $context->spanId = SpanId::generate();
        $context->parentSpanId = null;
        $context->parentSampled = null;
        $context->parentSamplingRate = null;
        $context->sampleRand = round(Random::float(), 6);
        $context->dynamicSamplingContext = null;
        $context->hasIncomingTrace = false;

        return $context;
    }

    public static function fromHeaders(string $sentryTraceHeader, string $baggageHeader): self
    {
        return self::parseTraceparentAndBaggage($sentryTraceHeader, $baggageHeader);
    }

    public static function fromEnvironment(string $sentryTrace, string $baggage): self
    {
        return self::parseTraceparentAndBaggage($sentryTrace, $baggage);
    }

    /**
     * Creates a propagation context from the SENTRY_TRACE and SENTRY_BAGGAGE
     * environment variables when present and not disabled via SENTRY_USE_ENVIRONMENT.
     *
     * @internal
     */
    public static function fromEnvironmentVariables(): ?self
    {
        $useEnvironment = self::readEnvVar('SENTRY_USE_ENVIRONMENT');
        if (
            $useEnvironment !== null
            && trim($useEnvironment) !== ''
            && filter_var($useEnvironment, \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE) === false
        ) {
            return null;
        }

        $sentryTrace = self::readEnvVar('SENTRY_TRACE');
        if ($sentryTrace === null || trim($sentryTrace) === '') {
            return null;
        }

        $baggage = self::readEnvVar('SENTRY_BAGGAGE') ?? '';
        $context = self::fromEnvironment($sentryTrace, $baggage);

        return $context->hasIncomingTrace() ? $context : null;
    }

    /**
     * Returns a string that can be used for the `sentry-trace` header & meta tag.
     */
    public function toTraceparent(): string
    {
        return \sprintf('%s-%s', (string) $this->traceId, (string) $this->spanId);
    }

    /**
     * Returns a string that can be used for the `baggage` header & meta tag.
     */
    public function toBaggage(?IsolationScope $scope = null): string
    {
        if ($this->dynamicSamplingContext === null) {
            $this->dynamicSamplingContext = DynamicSamplingContext::fromOptionsAndPropagationContext(
                SentrySdk::getClient($scope)->getOptions(),
                $this
            );
        }

        return (string) $this->dynamicSamplingContext;
    }

    /**
     * @return array{trace_id: string, span_id: string, parent_span_id?: string}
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

        return $result;
    }

    public function getTraceId(): TraceId
    {
        return $this->traceId;
    }

    public function setTraceId(TraceId $traceId): void
    {
        $this->traceId = $traceId;
    }

    public function getParentSpanId(): ?SpanId
    {
        return $this->parentSpanId;
    }

    public function setParentSpanId(?SpanId $parentSpanId): void
    {
        $this->parentSpanId = $parentSpanId;
    }

    public function getSpanId(): SpanId
    {
        return $this->spanId;
    }

    public function setSpanId(SpanId $spanId): self
    {
        $this->spanId = $spanId;

        return $this;
    }

    public function getDynamicSamplingContext(): ?DynamicSamplingContext
    {
        return $this->dynamicSamplingContext;
    }

    public function setDynamicSamplingContext(DynamicSamplingContext $dynamicSamplingContext): self
    {
        $this->dynamicSamplingContext = $dynamicSamplingContext;

        return $this;
    }

    public function getSampleRand(): ?float
    {
        return $this->sampleRand;
    }

    public function setSampleRand(?float $sampleRand): self
    {
        $this->sampleRand = $sampleRand;

        return $this;
    }

    public function getParentSampled(): ?bool
    {
        return $this->parentSampled;
    }

    public function setParentSampled(?bool $parentSampled): self
    {
        $this->parentSampled = $parentSampled;

        return $this;
    }

    public function getParentSamplingRate(): ?float
    {
        return $this->parentSamplingRate;
    }

    public function setParentSamplingRate(?float $parentSamplingRate): self
    {
        $this->parentSamplingRate = $parentSamplingRate;

        return $this;
    }

    /**
     * @internal
     */
    public function hasIncomingTrace(): bool
    {
        return $this->hasIncomingTrace;
    }

    /**
     * @internal
     */
    public function markAsIncomingTrace(): self
    {
        $this->hasIncomingTrace = true;

        return $this;
    }

    private static function parseTraceparentAndBaggage(string $traceparent, string $baggage): self
    {
        $context = self::fromDefaults();
        $parsedData = self::parseTraceAndBaggageHeaders($traceparent, $baggage);

        if ($parsedData['traceId'] !== null) {
            $context->traceId = $parsedData['traceId'];
            $context->hasIncomingTrace = true;
        }

        if ($parsedData['parentSpanId'] !== null) {
            $context->parentSpanId = $parsedData['parentSpanId'];
        }

        if ($parsedData['parentSampled'] !== null) {
            $context->parentSampled = $parsedData['parentSampled'];
        }

        if ($parsedData['parentSamplingRate'] !== null) {
            $context->parentSamplingRate = $parsedData['parentSamplingRate'];
        }

        if ($parsedData['dynamicSamplingContext'] !== null) {
            $context->dynamicSamplingContext = $parsedData['dynamicSamplingContext'];
        }

        if ($parsedData['sampleRand'] !== null) {
            $context->sampleRand = $parsedData['sampleRand'];
        }

        return $context;
    }

    private static function readEnvVar(string $name): ?string
    {
        if (\array_key_exists($name, $_SERVER)) {
            return \is_string($_SERVER[$name]) ? $_SERVER[$name] : null;
        }

        if (\array_key_exists($name, $_ENV)) {
            return \is_string($_ENV[$name]) ? $_ENV[$name] : null;
        }

        $value = getenv($name);

        return \is_string($value) ? $value : null;
    }
}
