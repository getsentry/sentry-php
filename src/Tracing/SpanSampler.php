<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Sentry\ClientReport\ClientReportAggregator;
use Sentry\ClientReport\Reason;
use Sentry\NoOpClient;
use Sentry\Options;
use Sentry\Profiling\Profiles;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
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
        ?float $startTimestamp = null,
        ?IsolationScope $scope = null
    ): StreamedSpan {
        if ($parentSpan !== false && $parentSpan !== null && !$parentSpan instanceof StreamedSpan) {
            throw new \TypeError(\sprintf('The $parentSpan argument must be false, null, or an instance of the "%s" class. Got: "%s".', StreamedSpan::class, DebugType::getDebugType($parentSpan)));
        }

        if (SentrySdk::getCurrentRuntimeContext()->getSpansAggregator()->isInBeforeSendSpan()) {
            return new NoOpStreamedSpan();
        }

        $scope = $scope ?? SentrySdk::getIsolationScope();
        $client = SentrySdk::getClient($scope);

        if ($client instanceof NoOpClient) {
            return new NoOpStreamedSpan();
        }

        $options = $client->getOptions();
        $logger = $options->getLoggerOrNullLogger();

        if ($options->getTraceLifecycle() !== 'stream') {
            $logger->warning('startSpan() or withSpan() was called but the "trace_lifecycle" option is set to "static", so no span is created. Use startTransaction() or trace() instead.');

            return new NoOpStreamedSpan();
        }

        if (!$options->isTracingEnabled()) {
            $logger->warning(\sprintf('Span "%s" was started but tracing is not enabled.', $name));

            if ($options->getProfileLifecycle() === 'trace') {
                $logger->warning('The "profile_lifecycle" option is set to "trace" but tracing is not enabled, so no profiles will be collected.');
            }

            return new NoOpStreamedSpan();
        }

        if ($parentSpan === false) {
            $parentSpan = $scope->getStreamedSpan();
        }

        // Attach children of an ignored child span to the nearest recorded ancestor
        if ($parentSpan instanceof NoOpStreamedSpan && $parentSpan->getRecordedParent() !== null) {
            $parentSpan = $parentSpan->getRecordedParent();
        }

        if ($parentSpan instanceof NoOpStreamedSpan) {
            ClientReportAggregator::getInstance()->add(DataCategory::span(), $parentSpan->getDropReason(), 1, $client);
            $segment = $parentSpan->getSegment();

            return new NoOpStreamedSpan($active ? $scope : null, $segment instanceof NoOpStreamedSpan ? $segment : $parentSpan);
        }

        $ignoreSpansFilter = $options->getIgnoreSpansFilter();
        $isIgnored = $ignoreSpansFilter !== null && $ignoreSpansFilter->matches($name, $attributes);
        if ($isIgnored) {
            ClientReportAggregator::getInstance()->add(DataCategory::span(), Reason::ignored(), 1, $client);
            $logger->info(\sprintf('Span "%s" was ignored because it matches an entry in "ignore_spans".', $name));
        }

        if ($parentSpan !== null) {
            if ($isIgnored) {
                return new NoOpStreamedSpan(null, null, null, $name, null, $parentSpan);
            }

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

        if ($isIgnored) {
            $upstreamDsc = $propagationContext->getDynamicSamplingContext();
            $sampleRand = $propagationContext->getSampleRand() ?? 0.0;

            return (new NoOpStreamedSpan($active ? $scope : null, null, $propagationContext, $name, Reason::ignored()))
                ->setSamplingMetadata(null, $sampleRand, $upstreamDsc !== null ? clone $upstreamDsc : null);
        }

        [$sampled, $sampleRate, $sampleRand, $keepIncomingSampleRate] = self::sample($options, $name, $attributes, $propagationContext);

        $upstreamDsc = $propagationContext->getDynamicSamplingContext();
        $dynamicSamplingContext = null;

        if ($upstreamDsc !== null) {
            $dynamicSamplingContext = clone $upstreamDsc;

            if ($sampleRate !== null && !$keepIncomingSampleRate) {
                $dynamicSamplingContext->set('sample_rate', (string) $sampleRate, true);
            }
        }

        if (!$sampled) {
            ClientReportAggregator::getInstance()->add(DataCategory::span(), Reason::sampleRate(), 1, $client);

            return (new NoOpStreamedSpan($active ? $scope : null, null, $propagationContext, $name))
                ->setSamplingMetadata($sampleRate, $sampleRand, $dynamicSamplingContext);
        }

        $span = (new StreamedSpan(
            $name,
            $propagationContext->getTraceId(),
            $attributes,
            $propagationContext->getParentSpanId(),
            null,
            $startTimestamp,
            $scope,
            $active
        ))->setSamplingMetadata($sampleRate, $sampleRand, $dynamicSamplingContext);

        if ($options->getProfileLifecycle() === 'trace') {
            Profiles::getInstance()->continuousProfiler()->startForRootSpan((string) $span->getSpanId());

            // The profiler may not have been running yet when the span was created
            $span->linkToProfiler();
        }

        return $span;
    }

    /**
     * @param array<string, mixed> $attributes
     *
     * @return array{bool, float|null, float, bool}
     */
    private static function sample(
        Options $options,
        string $name,
        array $attributes,
        PropagationContext $propagationContext
    ): array {
        $logger = $options->getLoggerOrNullLogger();
        $traceId = (string) $propagationContext->getTraceId();
        $sampleRand = $propagationContext->getSampleRand() ?? 0.0;
        $tracesSampler = $options->getTracesSampler();
        $keepIncomingSampleRate = false;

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
            $keepIncomingSampleRate = true;
        } else {
            $sampleRate = $options->getTracesSampleRate() ?? 0.0;
            $sampleSource = 'config:traces_sample_rate';
        }

        if (!TransactionSampler::isValidSampleRate($sampleRate)) {
            $logger->warning(\sprintf('Span [%s] was started but not sampled because sample rate (decided by %s) is invalid.', $traceId, $sampleSource));

            return [false, null, $sampleRand, false];
        }

        if ($sampleRate < 1 && $sampleRand >= $sampleRate) {
            $logger->info(\sprintf('Span [%s] was started but not sampled, decided by %s.', $traceId, $sampleSource));

            return [false, $sampleRate, $sampleRand, $keepIncomingSampleRate];
        }

        $logger->info(\sprintf('Span [%s] was started and sampled, decided by %s.', $traceId, $sampleSource));

        return [true, $sampleRate, $sampleRand, $keepIncomingSampleRate];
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
