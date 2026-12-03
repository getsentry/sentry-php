<?php

declare(strict_types=1);

namespace Sentry\Metrics;

use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\ClientReport\ClientReportAggregator;
use Sentry\ClientReport\Reason;
use Sentry\Event;
use Sentry\EventId;
use Sentry\Metrics\Types\CounterMetric;
use Sentry\Metrics\Types\DistributionMetric;
use Sentry\Metrics\Types\GaugeMetric;
use Sentry\Metrics\Types\Metric;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\TraceId;
use Sentry\Transport\DataCategory;
use Sentry\Unit;
use Sentry\Util\TelemetryStorage;

/**
 * @internal
 */
final class MetricsAggregator
{
    /**
     * @var int
     */
    public const METRICS_BUFFER_SIZE = 1000;

    private const METRIC_TYPES = [
        CounterMetric::TYPE => CounterMetric::class,
        DistributionMetric::TYPE => DistributionMetric::class,
        GaugeMetric::TYPE => GaugeMetric::class,
    ];

    /**
     * @var TelemetryStorage<Metric>|null
     */
    private $metrics;

    /**
     * @param int|float                                 $value
     * @param array<string, int|float|string|bool|null> $attributes
     */
    public function add(
        string $type,
        string $name,
        $value,
        array $attributes,
        ?Unit $unit
    ): void {
        $isolationScope = SentrySdk::getIsolationScope();
        $client = SentrySdk::getClient($isolationScope);
        $globalScope = SentrySdk::getGlobalScope();
        $scope = $globalScope->merge($isolationScope);
        $options = $client->getOptions();
        $metricFlushThreshold = $options->getMetricFlushThreshold();

        if (!\is_int($value) && !\is_float($value)) {
            $options->getLoggerOrNullLogger()->debug('Metrics value is neither int nor float. Metric will be discarded');

            return;
        }

        $defaultAttributes = [
            'sentry.environment' => $options->getEnvironment() ?? Event::DEFAULT_ENVIRONMENT,
            'server.address' => $options->getServerName(),
        ];

        if ($client instanceof Client) {
            $defaultAttributes['sentry.sdk.name'] = $client->getSdkIdentifier();
            $defaultAttributes['sentry.sdk.version'] = $client->getSdkVersion();
        }

        $user = $scope->getUser();
        if ($user !== null) {
            if ($user->getId() !== null) {
                $defaultAttributes['user.id'] = $user->getId();
            }
            if ($user->getEmail() !== null) {
                $defaultAttributes['user.email'] = $user->getEmail();
            }
            if ($user->getUsername() !== null) {
                $defaultAttributes['user.name'] = $user->getUsername();
            }
        }

        $release = $options->getRelease();
        if ($release !== null) {
            $defaultAttributes['sentry.release'] = $release;
        }

        $attributes += $defaultAttributes;

        $traceContext = $this->getTraceContext($isolationScope);
        $traceId = new TraceId($traceContext['trace_id']);
        $spanId = $traceContext['span_id'] !== null ? new SpanId($traceContext['span_id']) : null;

        $metricTypeClass = self::METRIC_TYPES[$type];
        $metric = new $metricTypeClass($name, $value, $traceId, $spanId, $attributes, microtime(true), $unit);

        try {
            $beforeSendMetric = $options->getBeforeSendMetricCallback();
            $metric = $beforeSendMetric($metric);
            if ($metric === null) {
                ClientReportAggregator::getInstance()->add(DataCategory::metric(), Reason::beforeSend(), 1, $client);

                return;
            }
        } catch (\Throwable $exception) {
            $options->getLoggerOrNullLogger()->error(\sprintf('The "before_send_metric" callback failed with exception: "%s".', $exception->getMessage()));
            ClientReportAggregator::getInstance()->add(DataCategory::metric(), Reason::beforeSend(), 1, $client);

            return;
        }

        $metrics = $this->getStorage($metricFlushThreshold);
        $metricCount = \count($metrics);
        $metrics->push($metric);

        // A full bounded buffer drops its oldest metric on push, so the count stays the same
        if (\count($metrics) === $metricCount) {
            ClientReportAggregator::getInstance()->add(DataCategory::metric(), Reason::bufferOverflow(), 1, $client);
        }

        if ($metricFlushThreshold !== null && \count($metrics) >= $metricFlushThreshold) {
            $this->flush($client);
        }
    }

    public function flush(?ClientInterface $client = null, ?IsolationScope $isolationScope = null): ?EventId
    {
        $metrics = $this->metrics;

        if ($metrics === null || $metrics->isEmpty()) {
            return null;
        }

        $isolationScope = $isolationScope ?? SentrySdk::getIsolationScope();
        $client = $client ?? SentrySdk::getClient($isolationScope);
        $event = Event::createMetrics()->setMetrics($metrics->drain());

        return $client->captureEvent($event, null, $isolationScope);
    }

    /**
     * @return array{trace_id: string, span_id: string|null}
     */
    private function getTraceContext(IsolationScope $scope): array
    {
        $traceContext = $scope->getTraceContext();
        $spanId = null;

        // Without an active span the scope falls back to the propagation context, whose span ID belongs to no span
        if ($scope->getSpan() !== null || IsolationScope::getExternalPropagationContext() !== null) {
            $spanId = $traceContext['span_id'];
        }

        return [
            'trace_id' => $traceContext['trace_id'],
            'span_id' => $spanId,
        ];
    }

    /**
     * @return TelemetryStorage<Metric>
     */
    private function getStorage(?int $metricFlushThreshold = null): TelemetryStorage
    {
        if ($this->metrics === null) {
            /** @var TelemetryStorage<Metric> $metrics */
            $metrics = $metricFlushThreshold !== null
                ? TelemetryStorage::unbounded()
                : TelemetryStorage::bounded(self::METRICS_BUFFER_SIZE);

            $this->metrics = $metrics;
        }

        return $this->metrics;
    }
}
