<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Sentry\Options;
use Sentry\Profiling\ProfileChunk;
use Sentry\Profiling\Profiles;
use Sentry\SentrySdk;
use Sentry\Util\Random;

/**
 * Applies tracing and profiling sampling decisions to transactions.
 *
 * @internal
 */
final class TransactionSampler
{
    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $customSamplingContext Additional context that will be passed to the {@see SamplingContext}
     */
    public static function startTransaction(Options $options, TransactionContext $context, array $customSamplingContext = []): Transaction
    {
        $scope = SentrySdk::getIsolationScope();
        $propagationContext = $scope->getPropagationContext();

        if ($context->getTraceId() === null && $propagationContext->hasIncomingTrace()) {
            $context = clone $context;
            $metadata = clone $context->getMetadata();
            $context->setMetadata($metadata);

            $context->setTraceId($propagationContext->getTraceId());

            if ($context->getParentSpanId() === null) {
                $context->setParentSpanId($propagationContext->getParentSpanId());
            }

            if ($context->getParentSampled() === null) {
                $context->setParentSampled($propagationContext->getParentSampled());
            }

            $dynamicSamplingContext = $propagationContext->getDynamicSamplingContext();
            if ($metadata->getDynamicSamplingContext() === null && $dynamicSamplingContext !== null) {
                $metadata->setDynamicSamplingContext(clone $dynamicSamplingContext);
            }

            if ($metadata->getParentSamplingRate() === null && $propagationContext->getParentSamplingRate() !== null) {
                $metadata->setParentSamplingRate($propagationContext->getParentSamplingRate());
            }

            if ($propagationContext->getSampleRand() !== null) {
                $metadata->setSampleRand($propagationContext->getSampleRand());
            }
        }

        $transaction = new Transaction($context, $scope);
        $logger = $options->getLoggerOrNullLogger();

        if ($options->getTraceLifecycle() === 'stream') {
            $transaction->setSampled(false);

            $logger->warning(\sprintf('Transaction [%s] was started but the "trace_lifecycle" option is set to "stream", so it will not be sent. Use startSpan() instead.', (string) $transaction->getTraceId()), ['context' => $context]);

            return $transaction;
        }

        if (!$options->isTracingEnabled()) {
            $transaction->setSampled(false);

            $logger->warning(\sprintf('Transaction [%s] was started but tracing is not enabled.', (string) $transaction->getTraceId()), ['context' => $context]);

            if ($options->getProfileLifecycle() === 'trace') {
                $logger->warning('The "profile_lifecycle" option is set to "trace" but tracing is not enabled, so no profiles will be collected.');
            }

            return $transaction;
        }

        $samplingContext = SamplingContext::getDefault($context);
        $samplingContext->setAdditionalContext($customSamplingContext);

        $sampleSource = 'context';
        $sampleRand = $context->getMetadata()->getSampleRand() ?? 0.0;

        if ($transaction->getSampled() === null) {
            $tracesSampler = $options->getTracesSampler();

            if ($tracesSampler !== null) {
                try {
                    $sampleRate = $tracesSampler($samplingContext);
                    $sampleSource = 'config:traces_sampler';
                } catch (\Throwable $exception) {
                    if (SentrySdk::isCancellation($exception)) {
                        throw $exception;
                    }

                    $logger->error(\sprintf('The "traces_sampler" callback failed with exception: "%s".', $exception->getMessage()));
                    $sampleRate = $options->getTracesSampleRate() ?? 0;
                    $sampleSource = 'config:traces_sampler_error_fallback';
                }
            } else {
                $parentSampleRate = $context->getMetadata()->getParentSamplingRate();
                if ($parentSampleRate !== null) {
                    $sampleRate = $parentSampleRate;
                    $sampleSource = 'parent:sample_rate';
                } else {
                    $sampleRate = self::getSampleRate(
                        $samplingContext->getParentSampled(),
                        $options->getTracesSampleRate() ?? 0
                    );
                    $sampleSource = $samplingContext->getParentSampled() !== null ? 'parent:sampling_decision' : 'config:traces_sample_rate';
                }
            }

            if (!self::isValidSampleRate($sampleRate)) {
                $transaction->setSampled(false);

                $logger->warning(\sprintf('Transaction [%s] was started but not sampled because sample rate (decided by %s) is invalid.', (string) $transaction->getTraceId(), $sampleSource), ['context' => $context]);

                return $transaction;
            }

            $transaction->getMetadata()->setSamplingRate($sampleRate);

            // Always overwrite the sample_rate in the DSC
            $dynamicSamplingContext = $context->getMetadata()->getDynamicSamplingContext();
            if ($dynamicSamplingContext !== null) {
                $dynamicSamplingContext->set('sample_rate', (string) $sampleRate, true);
            }

            if ($sampleRate === 0.0) {
                $transaction->setSampled(false);

                $logger->info(\sprintf('Transaction [%s] was started but not sampled because sample rate (decided by %s) is %s.', (string) $transaction->getTraceId(), $sampleSource, $sampleRate), ['context' => $context]);

                return $transaction;
            }

            $transaction->setSampled($sampleRand < $sampleRate);
        }

        if (!$transaction->getSampled()) {
            $logger->info(\sprintf('Transaction [%s] was started but not sampled, decided by %s.', (string) $transaction->getTraceId(), $sampleSource), ['context' => $context]);

            return $transaction;
        }

        $logger->info(\sprintf('Transaction [%s] was started and sampled, decided by %s.', (string) $transaction->getTraceId(), $sampleSource), ['context' => $context]);

        $transaction->initSpanRecorder();

        if ($options->getProfileLifecycle() === 'trace') {
            $continuousProfiler = Profiles::getInstance()->continuousProfiler();
            $continuousProfiler->startForRootSpan((string) $transaction->getSpanId());

            $profilerId = $continuousProfiler->getProfilerId();

            // Backfill profiling data because the profiler was started after the transaction
            if ($profilerId !== null) {
                $transaction->setData([
                    'thread.id' => ProfileChunk::THREAD_ID,
                    'thread.name' => ProfileChunk::THREAD_NAME,
                    'profiler_id' => $profilerId,
                ]);
            }
        }

        try {
            $profilesSampleSource = 'config:profiles_sample_rate';
            $profilesSampler = $options->getProfilesSampler();

            if ($profilesSampler !== null) {
                try {
                    $profilesSampleRate = $profilesSampler($samplingContext);
                    $profilesSampleSource = 'config:profiles_sampler';
                } catch (\Throwable $exception) {
                    if (SentrySdk::isCancellation($exception)) {
                        throw $exception;
                    }

                    $logger->error(\sprintf('The "profiles_sampler" callback failed with exception: "%s".', $exception->getMessage()));
                    $profilesSampleRate = $options->getProfilesSampleRate() ?? 0;
                    $profilesSampleSource = 'config:profiles_sampler_error_fallback';
                }
            } else {
                $profilesSampleRate = $options->getProfilesSampleRate();
            }

            if ($profilesSampleRate === null) {
                $logger->info(\sprintf('Transaction [%s] is not profiling because neither `profiles_sample_rate` nor `profiles_sampler` option is set.', (string) $transaction->getTraceId()));
            } elseif (!self::isValidSampleRate($profilesSampleRate)) {
                $logger->warning(\sprintf('Transaction [%s] is not profiling because profile sample rate (decided by %s) is invalid.', (string) $transaction->getTraceId(), $profilesSampleSource));
            } elseif (self::sampleRate($profilesSampleRate)) {
                $logger->info(\sprintf('Transaction [%s] started profiling because it was sampled.', (string) $transaction->getTraceId()));

                try {
                    $transaction->initProfiler($options)->start();
                } catch (\Throwable $exception) {
                    $transaction->detachProfiler();
                    if (SentrySdk::isCancellation($exception)) {
                        throw $exception;
                    }

                    $logger->error(\sprintf('Failed to start the profiler. Reason: "%s".', $exception->getMessage()), ['exception' => $exception]);
                }
            } else {
                $logger->info(\sprintf('Transaction [%s] is not profiling because it was not sampled.', (string) $transaction->getTraceId()));
            }

            return $transaction;
        } catch (\Throwable $exception) {
            // The transaction is not returned to be finished, so its root span must not keep the profiler running
            Profiles::getInstance()->continuousProfiler()->stopForRootSpan((string) $transaction->getSpanId());

            throw $exception;
        }
    }

    private static function getSampleRate(?bool $hasParentBeenSampled, float $fallbackSampleRate): float
    {
        if ($hasParentBeenSampled === true) {
            return 1.0;
        }

        if ($hasParentBeenSampled === false) {
            return 0.0;
        }

        return $fallbackSampleRate;
    }

    /**
     * @param mixed $sampleRate
     */
    private static function sampleRate($sampleRate): bool
    {
        if (!\is_float($sampleRate) && !\is_int($sampleRate)) {
            return false;
        }

        if ($sampleRate === 0.0) {
            return false;
        }

        if ($sampleRate === 1.0) {
            return true;
        }

        return Random::float() < (float) $sampleRate;
    }

    /**
     * @param mixed $sampleRate
     */
    public static function isValidSampleRate($sampleRate): bool
    {
        if (!\is_float($sampleRate) && !\is_int($sampleRate)) {
            return false;
        }

        // NaN fails both comparisons, so it is invalid as well
        return $sampleRate >= 0 && $sampleRate <= 1;
    }
}
