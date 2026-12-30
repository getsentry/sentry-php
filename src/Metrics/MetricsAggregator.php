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
use Sentry\NoOpClient;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\State\Scope;
use Sentry\Tracing\NoOpStreamedSpan;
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
     * @var array<int, array{client: ClientInterface, metrics: TelemetryStorage<Metric>}>
     */
    private $metrics = [];

    /**
     * @param int|float                                                                $value
     * @param array<array-key, int|float|string|bool|list<int|float|string|bool>|null> $attributes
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

        if ($client instanceof NoOpClient) {
            return;
        }

        $globalScope = SentrySdk::getGlobalScope();
        $scope = $globalScope->merge($isolationScope);
        $options = $client->getOptions();
        $metricFlushThreshold = $options->getMetricFlushThreshold();

        if (!\is_int($value) && !\is_float($value)) {
            $options->getLoggerOrNullLogger()->debug('Metrics value is neither int nor float. Metric will be discarded');

            return;
        }

        if (\is_float($value) && !is_finite($value)) {
            $options->getLoggerOrNullLogger()->debug('Metrics value is not finite (NaN or infinity). Metric will be discarded');

            return;
        }

        $sanitizedAttributes = [];
        foreach ($attributes as $key => $attributeValue) {
            if (\is_string($key)) {
                $sanitizedAttributes[$key] = $attributeValue;

                continue;
            }

            $options->getLoggerOrNullLogger()->info(
                \sprintf("Dropping metric attribute with non-string key '%s' and value of type '%s'.", $key, \gettype($attributeValue))
            );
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

        $sanitizedAttributes += $defaultAttributes;

        $traceContext = $this->getTraceContext($isolationScope, $options);
        $traceId = new TraceId($traceContext['trace_id']);
        $spanId = $traceContext['span_id'] !== null ? new SpanId($traceContext['span_id']) : null;

        $metricTypeClass = self::METRIC_TYPES[$type];
        $metric = new $metricTypeClass($name, $value, $traceId, $spanId, $sanitizedAttributes, microtime(true), $unit);

        try {
            $beforeSendMetric = $options->getBeforeSendMetricCallback();
            $metric = $beforeSendMetric($metric);
            if ($metric === null) {
                ClientReportAggregator::getInstance()->add(DataCategory::metric(), Reason::beforeSend(), 1, $client);

                return;
            }
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $options->getLoggerOrNullLogger()->error(\sprintf('The "before_send_metric" callback failed with exception: "%s".', $exception->getMessage()));
            ClientReportAggregator::getInstance()->add(DataCategory::metric(), Reason::beforeSend(), 1, $client);

            return;
        }

        $metrics = $this->getStorage($client, $metricFlushThreshold);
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
        if (empty($this->metrics)) {
            return null;
        }

        $isolationScope = $isolationScope ?? SentrySdk::getIsolationScope();

        if ($client !== null) {
            $clientId = spl_object_id($client);

            if (!isset($this->metrics[$clientId])) {
                return null;
            }

            $metrics = $this->metrics[$clientId]['metrics'];
            unset($this->metrics[$clientId]);

            if ($metrics->isEmpty()) {
                return null;
            }

            $event = Event::createMetrics()->setMetrics($metrics->drain());

            return $client->captureEvent($event, null, $isolationScope);
        }

        $buffers = $this->metrics;
        $this->metrics = [];

        $lastEventId = null;

        foreach ($buffers as $buffer) {
            if ($buffer['metrics']->isEmpty()) {
                continue;
            }

            $event = Event::createMetrics()->setMetrics($buffer['metrics']->drain());
            $eventId = $buffer['client']->captureEvent($event, null, $isolationScope);

            if ($eventId !== null) {
                $lastEventId = $eventId;
            }
        }

        return $lastEventId;
    }

    /**
     * @return array{trace_id: string, span_id: string|null}
     */
    private function getTraceContext(IsolationScope $scope, Options $options): array
    {
        $span = $options->getTraceLifecycle() === 'stream' ? $scope->getStreamedSpan() : $scope->getSpan();

        if ($span instanceof NoOpStreamedSpan) {
            return [
                'trace_id' => $span->getTraceContext()['trace_id'],
                'span_id' => null,
            ];
        }

        if ($span !== null) {
            return [
                'trace_id' => (string) $span->getTraceId(),
                'span_id' => (string) $span->getSpanId(),
            ];
        }

        $externalPropagationContext = Scope::getExternalPropagationContext();
        if ($externalPropagationContext !== null) {
            return [
                'trace_id' => $externalPropagationContext['trace_id'],
                'span_id' => $externalPropagationContext['span_id'],
            ];
        }

        return [
            'trace_id' => (string) $scope->getPropagationContext()->getTraceId(),
            'span_id' => null,
        ];
    }

    /**
     * @return TelemetryStorage<Metric>
     */
    private function getStorage(ClientInterface $client, ?int $metricFlushThreshold = null): TelemetryStorage
    {
        $clientId = spl_object_id($client);

        if (!isset($this->metrics[$clientId])) {
            /** @var TelemetryStorage<Metric> $metrics */
            $metrics = $metricFlushThreshold !== null
                ? TelemetryStorage::unbounded()
                : TelemetryStorage::bounded(self::METRICS_BUFFER_SIZE);

            $this->metrics[$clientId] = [
                'client' => $client,
                'metrics' => $metrics,
            ];
        }

        return $this->metrics[$clientId]['metrics'];
    }
}
