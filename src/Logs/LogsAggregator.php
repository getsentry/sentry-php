<?php

declare(strict_types=1);

namespace Sentry\Logs;

use Sentry\Attributes\Attribute;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\ClientReport\ClientReportAggregator;
use Sentry\ClientReport\Reason;
use Sentry\Event;
use Sentry\EventId;
use Sentry\NoOpClient;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\State\Scope;
use Sentry\Tracing\NoOpStreamedSpan;
use Sentry\Transport\DataCategory;
use Sentry\Util\Arr;
use Sentry\Util\Str;
use Sentry\Util\TelemetryStorage;

/**
 * @internal
 */
final class LogsAggregator
{
    private const LOGS_BUFFER_SIZE = 1000;

    /**
     * @var array<int, array{client: ClientInterface, logs: TelemetryStorage<Log>}>
     */
    private $logs = [];

    /**
     * @param string                       $message    see sprintf for a description of format
     * @param array<int, string|int|float> $values     see sprintf for a description of values
     * @param array<string, mixed>         $attributes additional attributes to add to the log
     */
    public function add(
        LogLevel $level,
        string $message,
        array $values = [],
        array $attributes = []
    ): void {
        $timestamp = microtime(true);

        $isolationScope = SentrySdk::getIsolationScope();
        $client = SentrySdk::getClient($isolationScope);

        if ($client instanceof NoOpClient) {
            return;
        }

        $globalScope = SentrySdk::getGlobalScope();
        $scope = $globalScope->merge($isolationScope);

        $options = $client->getOptions();
        $sdkLogger = $options->getLogger();

        $formattedMessage = Str::vsprintfOrNull($message, $values);

        if ($formattedMessage === null) {
            // If formatting fails we don't format the message and log the error
            if ($sdkLogger !== null) {
                $sdkLogger->warning('Failed to format log message with values.', [
                    'message' => $message,
                    'values' => $values,
                ]);
            }

            $formattedMessage = $message;
        }

        $traceData = $this->getTraceData($isolationScope, $options);

        $log = (new Log($timestamp, $traceData['trace_id'], $level, $formattedMessage))
            ->setSpanId($traceData['span_id'])
            ->setAttribute('sentry.environment', $options->getEnvironment() ?? Event::DEFAULT_ENVIRONMENT)
            ->setAttribute('server.address', $options->getServerName());

        $release = $options->getRelease();
        if ($release !== null) {
            $log->setAttribute('sentry.release', $release);
        }

        if ($client instanceof Client) {
            $log->setAttribute('sentry.sdk.name', $client->getSdkIdentifier());
            $log->setAttribute('sentry.sdk.version', $client->getSdkVersion());
        }

        $user = $scope->getUser();
        if ($user !== null) {
            if ($user->getId() !== null) {
                $log->setAttribute('user.id', $user->getId());
            }
            if ($user->getEmail() !== null) {
                $log->setAttribute('user.email', $user->getEmail());
            }
            if ($user->getUsername() !== null) {
                $log->setAttribute('user.name', $user->getUsername());
            }
        }

        if (\count($values)) {
            $log->setAttribute('sentry.message.template', $message);

            foreach ($values as $key => $value) {
                $log->setAttribute("sentry.message.parameter.{$key}", $value);
            }
        }

        $attributes = Arr::simpleDot($attributes);

        foreach ($attributes as $key => $value) {
            if (!\is_string($key)) {
                if ($sdkLogger !== null) {
                    $sdkLogger->info(
                        \sprintf("Dropping log attribute with non-string key '%s' and value of type '%s'.", $key, \gettype($value))
                    );
                }

                continue;
            }

            $attribute = Attribute::tryFromValue($value);

            if ($attribute === null) {
                if ($sdkLogger !== null) {
                    $sdkLogger->info(
                        \sprintf("Dropping log attribute {$key} with value of type '%s' because it is not serializable or an unsupported type.", \gettype($value))
                    );
                }

                continue;
            }

            $log->setAttribute($key, $attribute);
        }

        try {
            $log = ($options->getBeforeSendLogCallback())($log);
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $options->getLoggerOrNullLogger()->error(\sprintf('The "before_send_log" callback failed with exception: "%s".', $exception->getMessage()));
            ClientReportAggregator::getInstance()->add(DataCategory::logItem(), Reason::beforeSend(), 1, $client);

            return;
        }

        if ($log === null) {
            if ($sdkLogger !== null) {
                $sdkLogger->info(
                    'Log will be discarded because the "before_send_log" callback returned "null".',
                    ['log' => $log]
                );
            }

            ClientReportAggregator::getInstance()->add(DataCategory::logItem(), Reason::beforeSend(), 1, $client);

            return;
        }

        if ($sdkLogger !== null) {
            $sdkLogger->info(
                \sprintf('Logs item (%s): %s', (string) $log->getLevel(), $log->getBody()),
                $log->attributes()->toSimpleArray()
            );
        }

        $logFlushThreshold = $options->getLogFlushThreshold();
        $logs = $this->getStorage($client, $logFlushThreshold);

        $logCount = \count($logs);
        $logs->push($log);

        // A full bounded buffer drops its oldest log on push, so the count stays the same
        if (\count($logs) === $logCount) {
            ClientReportAggregator::getInstance()->add(DataCategory::logItem(), Reason::bufferOverflow(), 1, $client);
        }

        if ($logFlushThreshold !== null && \count($logs) >= $logFlushThreshold) {
            $this->flush($client);
        }
    }

    public function flush(?ClientInterface $client = null, ?IsolationScope $isolationScope = null): ?EventId
    {
        if (empty($this->logs)) {
            return null;
        }

        $isolationScope = $isolationScope ?? SentrySdk::getIsolationScope();

        if ($client !== null) {
            $clientId = spl_object_id($client);

            if (!isset($this->logs[$clientId])) {
                return null;
            }

            $logs = $this->logs[$clientId]['logs'];
            unset($this->logs[$clientId]);

            if ($logs->isEmpty()) {
                return null;
            }

            $event = Event::createLogs()->setLogs($logs->drain());

            return $client->captureEvent($event, null, $isolationScope);
        }

        $buffers = $this->logs;
        $this->logs = [];

        $lastEventId = null;

        foreach ($buffers as $buffer) {
            if ($buffer['logs']->isEmpty()) {
                continue;
            }

            $event = Event::createLogs()->setLogs($buffer['logs']->drain());
            $eventId = $buffer['client']->captureEvent($event, null, $isolationScope);

            if ($eventId !== null) {
                $lastEventId = $eventId;
            }
        }

        return $lastEventId;
    }

    /**
     * @return Log[]
     */
    public function all(): array
    {
        if (empty($this->logs)) {
            return [];
        }

        $chunks = [];

        foreach ($this->logs as $buffer) {
            $chunks[] = $buffer['logs']->toArray();
        }

        return \count($chunks) === 1 ? $chunks[0] : array_merge(...$chunks);
    }

    /**
     * @return array{trace_id: string, span_id: string|null}
     */
    private function getTraceData(IsolationScope $scope, Options $options): array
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
     * @return TelemetryStorage<Log>
     */
    private function getStorage(ClientInterface $client, ?int $logFlushThreshold = null): TelemetryStorage
    {
        $clientId = spl_object_id($client);

        if (!isset($this->logs[$clientId])) {
            /** @var TelemetryStorage<Log> $logs */
            $logs = $logFlushThreshold !== null
                ? TelemetryStorage::unbounded()
                : TelemetryStorage::bounded(self::LOGS_BUFFER_SIZE);

            $this->logs[$clientId] = [
                'client' => $client,
                'logs' => $logs,
            ];
        }

        return $this->logs[$clientId]['logs'];
    }
}
