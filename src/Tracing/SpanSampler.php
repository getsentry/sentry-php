<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Sentry\ClientReport\ClientReportAggregator;
use Sentry\ClientReport\Reason;
use Sentry\NoOpClient;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Transport\DataCategory;
use Sentry\Util\DebugType;

/**
 * Starts streamed spans and applies trace sampling decisions to service spans.
 *
 * @internal
 */
final class SpanSampler
{
    private function __construct()
    {
    }

    /**
     * @param array<string, mixed>    $attributes
     * @param StreamedSpan|false|null $parentSpan false inherits the active span, null starts a service span
     */
    public static function startSpan(
        string $name,
        array $attributes = [],
        $parentSpan = false,
        bool $active = true,
        ?float $startTimestamp = null
    ): StreamedSpan {
        if ($parentSpan !== false && $parentSpan !== null && !$parentSpan instanceof StreamedSpan) {
            throw new \TypeError(\sprintf('The $parentSpan argument must be false, null, or an instance of the "%s" class. Got: "%s".', StreamedSpan::class, DebugType::getDebugType($parentSpan)));
        }

        $scope = SentrySdk::getIsolationScope();
        $client = SentrySdk::getClient($scope);

        if ($client instanceof NoOpClient) {
            return new NoOpStreamedSpan();
        }

        $options = $client->getOptions();
        $logger = $options->getLoggerOrNullLogger();

        if ($options->getTraceLifecycle() !== 'stream') {
            $logger->warning('startSpan() was called but the "trace_lifecycle" option is set to "static", so no span is created. Use startTransaction() or trace() instead.');

            return new NoOpStreamedSpan();
        }

        if (!$options->isTracingEnabled()) {
            $logger->warning(\sprintf('Span "%s" was started but tracing is not enabled.', $name));

            return new NoOpStreamedSpan();
        }

        if ($parentSpan === false) {
            $parentSpan = $scope->getStreamedSpan();
        }

        if ($parentSpan instanceof NoOpStreamedSpan) {
            ClientReportAggregator::getInstance()->add(DataCategory::span(), Reason::sampleRate(), 1, $client);

            return new NoOpStreamedSpan($active ? $scope : null);
        }

        if ($parentSpan !== null) {
            return new StreamedSpan(
                $name,
                $parentSpan->getTraceId(),
                $attributes,
                $parentSpan->getSpanId(),
                $parentSpan->getSegment(),
                $startTimestamp,
                $scope,
                $active
            );
        }

        $propagationContext = $scope->getPropagationContext();

        if (!self::sample($options, $name, $attributes, $propagationContext)) {
            ClientReportAggregator::getInstance()->add(DataCategory::span(), Reason::sampleRate(), 1, $client);

            return new NoOpStreamedSpan($active ? $scope : null);
        }

        return new StreamedSpan(
            $name,
            $propagationContext->getTraceId(),
            $attributes,
            $propagationContext->getParentSpanId(),
            null,
            $startTimestamp,
            $scope,
            $active
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private static function sample(
        Options $options,
        string $name,
        array $attributes,
        PropagationContext $propagationContext
    ): bool {
        $logger = $options->getLoggerOrNullLogger();
        $traceId = (string) $propagationContext->getTraceId();
        $sampleRand = $propagationContext->getSampleRand() ?? 0.0;
        $tracesSampler = $options->getTracesSampler();

        if ($tracesSampler !== null) {
            $samplingContext = self::createSamplingContext($name, $attributes, $propagationContext, $sampleRand);

            try {
                $sampleRate = $tracesSampler($samplingContext);
                $sampleSource = 'config:traces_sampler';
            } catch (\Throwable $exception) {
                if (SentrySdk::isCancellation($exception)) {
                    throw $exception;
                }

                $logger->error(\sprintf('The "traces_sampler" callback failed with exception: "%s".', $exception->getMessage()));
                $sampleRate = $options->getTracesSampleRate() ?? 0.0;
                $sampleSource = 'config:traces_sampler_error_fallback';
            }
        } elseif ($propagationContext->getParentSampled() !== null) {
            $sampleRate = $propagationContext->getParentSampled() ? 1.0 : 0.0;
            $sampleSource = 'parent:sampling_decision';
        } else {
            $sampleRate = $options->getTracesSampleRate() ?? 0.0;
            $sampleSource = 'config:traces_sample_rate';
        }

        if (!TransactionSampler::isValidSampleRate($sampleRate)) {
            $logger->warning(\sprintf('Span [%s] was started but not sampled because sample rate (decided by %s) is invalid.', $traceId, $sampleSource));

            return false;
        }

        if ($sampleRate < 1 && $sampleRand >= $sampleRate) {
            $logger->info(\sprintf('Span [%s] was started but not sampled, decided by %s.', $traceId, $sampleSource));

            return false;
        }

        $logger->info(\sprintf('Span [%s] was started and sampled, decided by %s.', $traceId, $sampleSource));

        return true;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private static function createSamplingContext(
        string $name,
        array $attributes,
        PropagationContext $propagationContext,
        float $sampleRand
    ): SamplingContext {
        $dynamicSamplingContext = $propagationContext->getDynamicSamplingContext();
        $source = null;

        if (isset($attributes['sentry.segment.name.source']) && \is_string($attributes['sentry.segment.name.source'])) {
            $source = TransactionSource::tryFrom($attributes['sentry.segment.name.source']);
        }

        $metadata = new TransactionMetadata(
            null,
            $dynamicSamplingContext !== null ? clone $dynamicSamplingContext : null,
            $source,
            $propagationContext->getParentSamplingRate(),
            $sampleRand
        );

        $transactionContext = new TransactionContext($name, $propagationContext->getParentSampled(), $metadata);
        $transactionContext->setTraceId($propagationContext->getTraceId());
        $transactionContext->setParentSpanId($propagationContext->getParentSpanId());
        $transactionContext->setData($attributes);

        if (isset($attributes['sentry.op']) && \is_string($attributes['sentry.op'])) {
            $transactionContext->setOp($attributes['sentry.op']);
        }

        return SamplingContext::getDefault($transactionContext);
    }
}
