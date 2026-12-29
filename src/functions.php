<?php

declare(strict_types=1);

namespace Sentry;

use Psr\Log\LoggerInterface;
use Sentry\Attachment\Attachment;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\Integration\IntegrationInterface;
use Sentry\Integration\OTLPIntegration;
use Sentry\Logs\Logs;
use Sentry\Metrics\Metrics;
use Sentry\Profiling\Profiles;
use Sentry\State\BreadcrumbRecorder;
use Sentry\State\EventRecorder;
use Sentry\State\GlobalScope;
use Sentry\State\IsolationScope;
use Sentry\State\Scope;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanSampler;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\StreamedSpanStatus;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\TransportInterface;

/**
 * Creates a new Client and initializes the SDK.
 *
 * @param array{
 *     attach_stacktrace?: bool,
 *     before_breadcrumb?: callable,
 *     before_send?: callable,
 *     before_send_check_in?: callable,
 *     before_send_log?: callable,
 *     before_send_metric?: callable,
 *     before_send_span?: callable|null,
 *     before_send_transaction?: callable,
 *     capture_silenced_errors?: bool,
 *     class_serializers?: array<string, callable>,
 *     data_collection?: DataCollection\DataCollectionOptions|array{
 *         user_info?: bool,
 *         cookies?: DataCollection\KeyValueCollectionBehavior|array{mode?: "off"|"denyList"|"allowList", terms?: array<string>},
 *         http_headers?: array{mode?: "off"|"denyList"|"allowList", terms?: array<string>}|array{
 *             request?: DataCollection\KeyValueCollectionBehavior|array{mode?: "off"|"denyList"|"allowList", terms?: array<string>},
 *             response?: DataCollection\KeyValueCollectionBehavior|array{mode?: "off"|"denyList"|"allowList", terms?: array<string>},
 *         },
 *         http_bodies?: array<"incomingRequest"|"outgoingRequest"|"incomingResponse"|"outgoingResponse">|DataCollection\HttpMessageType[],
 *         url_query_params?: DataCollection\KeyValueCollectionBehavior|array{mode?: "off"|"denyList"|"allowList", terms?: array<string>},
 *         gen_ai?: array{inputs?: bool, outputs?: bool},
 *         database_query_data?: bool,
 *         queues?: bool,
 *         stack_frame_variables?: bool|DataCollection\KeyValueCollectionBehavior|array{mode?: "off"|"denyList"|"allowList", terms?: array<string>},
 *         frame_context_lines?: int,
 *     },
 *     default_integrations?: bool,
 *     dsn?: string|bool|Dsn|null,
 *     environment?: string|null,
 *     error_types?: int|null,
 *     http_client?: HttpClientInterface|null,
 *     http_compression?: bool,
 *     http_connect_timeout?: int|float,
 *     http_enable_curl_share_handle?: bool,
 *     http_proxy?: string|null,
 *     http_proxy_authentication?: string|null,
 *     http_ssl_native_ca?: bool,
 *     http_ssl_verify_peer?: bool,
 *     http_timeout?: int|float,
 *     ignore_exceptions?: array<string>,
 *     ignore_spans?: array<string|array{name?: string, attributes?: array<string, mixed>}>,
 *     ignore_transactions?: array<string>,
 *     in_app_exclude?: array<string>,
 *     in_app_include?: array<string>,
 *     integrations?: IntegrationInterface[]|callable(IntegrationInterface[]): IntegrationInterface[],
 *     log_flush_threshold?: int|null,
 *     logger?: LoggerInterface|null,
 *     max_breadcrumbs?: int,
 *     max_breadth?: int|null,
 *     max_request_body_size?: "never"|"small"|"medium"|"always",
 *     max_value_length?: int|null,
 *     metric_flush_threshold?: int|null,
 *     org_id?: int|null,
 *     prefixes?: array<string>,
 *     profile_lifecycle?: "manual"|"trace",
 *     profile_session_sample_rate?: int|float|null,
 *     profiler_factory?: callable|null,
 *     profiles_sample_rate?: int|float|null,
 *     profiles_sampler?: callable|null,
 *     release?: string|null,
 *     sample_rate?: float|int,
 *     send_client_reports?: bool,
 *     server_name?: string,
 *     span_flush_threshold?: int,
 *     spotlight?: bool|string|null,
 *     strict_trace_continuation?: bool,
 *     tags?: array<string, string>,
 *     trace_ignore_status_codes?: array<int|array{int, int}>,
 *     trace_lifecycle?: "static"|"stream",
 *     trace_propagation_targets?: array<string>|null,
 *     traces_sample_rate?: float|int|null,
 *     traces_sampler?: callable|null,
 *     transport?: TransportInterface|null,
 * } $options The client options
 */
function init(array $options = []): void
{
    $client = ClientBuilder::create($options)->getClient();

    SentrySdk::init($client);
}

/**
 * Returns the process-global scope.
 */
function getGlobalScope(): GlobalScope
{
    return SentrySdk::getGlobalScope();
}

/**
 * Returns the isolation scope for the current runtime context.
 */
function getIsolationScope(): IsolationScope
{
    return SentrySdk::getIsolationScope();
}

/**
 * Returns the ID of the last error or message event captured in the current runtime context.
 */
function getLastEventId(): ?EventId
{
    return SentrySdk::getLastEventId();
}

/**
 * Returns the client bound to the given (or current) isolation scope, or the
 * global scope client if none is bound to the isolation scope.
 */
function getClient(?IsolationScope $isolationScope = null): ClientInterface
{
    return SentrySdk::getClient($isolationScope);
}

/**
 * Captures a message event and sends it to Sentry.
 *
 * @param string         $message The message
 * @param Severity|null  $level   The severity level of the message
 * @param EventHint|null $hint    Object that can contain additional information about the event
 */
function captureMessage(string $message, ?Severity $level = null, ?EventHint $hint = null): ?EventId
{
    return EventRecorder::captureMessage($message, $level, $hint);
}

/**
 * Captures an exception event and sends it to Sentry.
 *
 * @param \Throwable     $exception The exception
 * @param EventHint|null $hint      Object that can contain additional information about the event
 */
function captureException(\Throwable $exception, ?EventHint $hint = null): ?EventId
{
    return EventRecorder::captureException($exception, $hint);
}

/**
 * Captures a new event using the provided data.
 *
 * @param Event          $event The event being captured
 * @param EventHint|null $hint  May contain additional information about the event
 */
function captureEvent(Event $event, ?EventHint $hint = null): ?EventId
{
    return EventRecorder::captureEvent($event, $hint);
}

/**
 * Logs the most recent error (obtained with {@see error_get_last()}).
 *
 * @param EventHint|null $hint Object that can contain additional information about the event
 */
function captureLastError(?EventHint $hint = null): ?EventId
{
    return EventRecorder::captureLastError($hint);
}

/**
 * Captures a check-in and sends it to Sentry.
 *
 * @param string             $slug          Identifier of the Monitor
 * @param CheckInStatus      $status        The status of the check-in
 * @param int|float|null     $duration      The duration of the check-in
 * @param MonitorConfig|null $monitorConfig Configuration of the Monitor
 * @param string|null        $checkInId     A check-in ID from the previous check-in
 */
function captureCheckIn(string $slug, CheckInStatus $status, $duration = null, ?MonitorConfig $monitorConfig = null, ?string $checkInId = null): ?string
{
    return EventRecorder::captureCheckIn($slug, $status, $duration, $monitorConfig, $checkInId);
}

/**
 * Execute the given callable while wrapping it in a monitor check-in.
 *
 * @template T
 *
 * @param string             $slug          Identifier of the Monitor
 * @param callable(): T      $callback      The callable that is going to be monitored
 * @param MonitorConfig|null $monitorConfig Configuration of the Monitor
 *
 * @return T
 */
function withMonitor(string $slug, callable $callback, ?MonitorConfig $monitorConfig = null)
{
    $checkInId = captureCheckIn($slug, CheckInStatus::inProgress(), null, $monitorConfig);

    $status = CheckInStatus::ok();
    $start = microtime(true);

    try {
        return $callback();
    } catch (\Throwable $e) {
        $status = CheckInStatus::error();

        throw $e;
    } finally {
        captureCheckIn($slug, $status, microtime(true) - $start, $monitorConfig, $checkInId);
    }
}

/**
 * Records a new breadcrumb which will be attached to future events. They
 * will be added to subsequent events to provide more context on user's
 * actions prior to an error or crash.
 *
 * @param Breadcrumb|string    $category  The category of the breadcrumb, can be a Breadcrumb instance as well (in which case the other parameters are ignored)
 * @param string|null          $message   Breadcrumb message
 * @param array<string, mixed> $metadata  Additional information about the breadcrumb
 * @param string               $level     The error level of the breadcrumb
 * @param string               $type      The type of the breadcrumb
 * @param float|null           $timestamp Optional timestamp of the breadcrumb
 */
function addBreadcrumb($category, ?string $message = null, array $metadata = [], string $level = Breadcrumb::LEVEL_INFO, string $type = Breadcrumb::TYPE_DEFAULT, ?float $timestamp = null): void
{
    $scope = SentrySdk::getIsolationScope();
    $breadcrumb = $category instanceof Breadcrumb
        ? $category
        : new Breadcrumb($level, $type, $category, $message, $metadata, $timestamp);

    BreadcrumbRecorder::record(SentrySdk::getClient($scope), $scope, $breadcrumb);
}

/**
 * Calls the given callback passing to it the current isolation scope so that
 * any operation can be run within its context.
 *
 * @param callable $callback The callback to be executed
 *
 * @phpstan-param callable(IsolationScope): void $callback
 */
function configureIsolationScope(callable $callback): void
{
    $callback(SentrySdk::getIsolationScope());
}

/**
 * Forks the current isolation scope for the duration of the callback.
 *
 * When an isolation scope is given, it is used as-is instead of a fork of the
 * current one, for example to capture an event with a scope that is no longer
 * the current one.
 *
 * @param callable            $callback       The callback to be executed
 * @param IsolationScope|null $isolationScope The isolation scope to use for the duration of the callback
 *
 * @phpstan-template T
 *
 * @phpstan-param callable(IsolationScope): T $callback
 *
 * @return mixed|void The callback's return value, upon successful execution
 *
 * @phpstan-return T
 */
function withIsolationScope(callable $callback, ?IsolationScope $isolationScope = null)
{
    $context = SentrySdk::getCurrentRuntimeContext();
    $previousScope = $context->getIsolationScope();
    $context->setIsolationScope($isolationScope ?? clone $previousScope);

    try {
        return $callback($context->getIsolationScope());
    } finally {
        $context->setIsolationScope($previousScope);
    }
}

/**
 * Forks the current isolation scope until {@see popIsolationScope()} is called.
 *
 * @return IsolationScope The forked isolation scope
 */
function pushIsolationScope(): IsolationScope
{
    return SentrySdk::pushIsolationScope();
}

/**
 * Restores the isolation scope that was active before the last {@see pushIsolationScope()} call.
 *
 * @return bool Whether there was a pushed isolation scope to pop
 */
function popIsolationScope(): bool
{
    return SentrySdk::popIsolationScope();
}

/**
 * Starts an isolated context for the current logical execution.
 *
 * A provided isolation scope is used as-is, allowing runtimes to prepare the
 * isolation scope of the new context. When no isolation scope is provided, the
 * SDK creates an empty one.
 *
 * If a context is already active, this function is a no-op and the provided
 * isolation scope is ignored.
 *
 * @param IsolationScope|null $isolationScope The isolation scope to use for the new context
 */
function startContext(?IsolationScope $isolationScope = null): void
{
    SentrySdk::startContext($isolationScope);
}

/**
 * Ends and flushes the active context for the current logical execution.
 *
 * When no context is active this is a no-op.
 *
 * @param int|null $timeout The maximum number of seconds to wait while flushing the client transport
 */
function endContext(?int $timeout = null): void
{
    SentrySdk::endContext($timeout);
}

/**
 * Executes the given callback within an isolated context.
 *
 * If a context is already active for the current logical execution, it is reused.
 *
 * @param callable $callback The callback to execute
 * @param int|null $timeout  The maximum number of seconds to wait while flushing the client transport
 *
 * @phpstan-template T
 *
 * @phpstan-param callable(): T $callback
 *
 * @return mixed
 *
 * @phpstan-return T
 */
function withContext(callable $callback, ?int $timeout = null)
{
    return SentrySdk::withContext($callback, $timeout);
}

/**
 * Starts a new `Transaction` and returns it. This is the entry point to manual
 * tracing instrumentation.
 *
 * A tree structure can be built by adding child spans to the transaction, and
 * child spans to other spans. To start a new child span within the transaction
 * or any span, call the respective `startChild()` method.
 *
 * Every child span must be finished before the transaction is finished,
 * otherwise the unfinished spans are discarded.
 *
 * The transaction must be finished with a call to its `finish()` method, at
 * which point the transaction with all its finished child spans will be sent to
 * Sentry.
 *
 * @param TransactionContext   $context               Properties of the new transaction
 * @param array<string, mixed> $customSamplingContext Additional context that will be passed to the {@see Tracing\SamplingContext}
 */
function startTransaction(TransactionContext $context, array $customSamplingContext = []): Transaction
{
    return Tracing\TransactionSampler::startTransaction(SentrySdk::getClient()->getOptions(), $context, $customSamplingContext);
}

/**
 * Starts a new streamed span.
 *
 * The span becomes active on the current isolation scope by default so
 * subsequent spans are nested under it automatically. Pass `$active = false`
 * to leave the active span unchanged.
 *
 * The span must be ended with {@see StreamedSpan::end()} to restore the
 * previous active span and send the span to Sentry. Returns a
 * {@see Tracing\NoOpStreamedSpan} if the `trace_lifecycle` option is not set
 * to `stream`, if tracing is disabled, or if the span is not sampled.
 *
 * @param string                  $name           The name of the span
 * @param array<string, mixed>    $attributes     Initial attributes of the span
 * @param StreamedSpan|false|null $parentSpan     false inherits the active span, null starts a service span
 * @param bool                    $active         Whether to make this span the active span on the current isolation scope
 * @param float|null              $startTimestamp Optional start timestamp in seconds
 */
function startSpan(
    string $name,
    array $attributes = [],
    $parentSpan = false,
    bool $active = true,
    ?float $startTimestamp = null
): StreamedSpan {
    return SpanSampler::startSpan($name, $attributes, $parentSpan, $active, $startTimestamp);
}

/**
 * Executes the given callable within a new active streamed span and ends the
 * span when the callable returns or throws.
 *
 * The span is passed to the callable, and its status is set to `error` if the
 * callable throws. If the `trace_lifecycle` option is not set to `stream`,
 * tracing is disabled, or the span is not sampled, the callable still runs and
 * receives a {@see Tracing\NoOpStreamedSpan}.
 *
 * @template T
 *
 * @param string                    $name       The name of the span
 * @param callable(StreamedSpan): T $callback   The callable to execute
 * @param array<string, mixed>      $attributes Initial attributes of the span
 *
 * @return T
 */
function withSpan(string $name, callable $callback, array $attributes = [])
{
    $scope = SentrySdk::getIsolationScope();
    $previousSpan = $scope->getStreamedSpan();
    $span = startSpan($name, $attributes);

    try {
        return $callback($span);
    } catch (\Throwable $exception) {
        $span->setStatus(StreamedSpanStatus::error());

        throw $exception;
    } finally {
        $span->end();

        // Spans that the callable left open must not become the parent of later spans.
        // There is no active span if the callable started or continued another trace.
        if ($scope->getStreamedSpan() !== null) {
            $scope->setStreamedSpan($previousSpan);
        }
    }
}

/**
 * Returns the active streamed span on the current isolation scope, or null if
 * no streamed span is active.
 */
function getCurrentSpan(): ?StreamedSpan
{
    return SentrySdk::getIsolationScope()->getStreamedSpan();
}

/**
 * Execute the given callable while wrapping it in a span added as a child to the current transaction and active span.
 * If there is no transaction active this is a no-op and the scope passed to the trace callable will be unused.
 * No span is created if the `trace_lifecycle` option is set to `stream`.
 * If the callable throws, the span gets the status "internal_error", unless it already has a status.
 *
 * @template T
 *
 * @param callable(IsolationScope): T $trace   The callable that is going to be traced
 * @param SpanContext                 $context The context of the span to be created
 *
 * @return T
 */
function trace(callable $trace, SpanContext $context)
{
    return withIsolationScope(static function (IsolationScope $scope) use ($context, $trace) {
        $parentSpan = $scope->getSpan();
        $span = null;
        $options = SentrySdk::getClient($scope)->getOptions();

        // If there is a span set on the scope and it's sampled there is an active transaction.
        // If that is the case we create the child span and set it on the scope.
        // Otherwise we only execute the callable without creating a span.
        if ($options->getTraceLifecycle() === 'stream') {
            $options->getLoggerOrNullLogger()->warning('trace() was called but the "trace_lifecycle" option is set to "stream", so no span is created. Use withSpan() or startSpan() instead.');
        } elseif ($parentSpan !== null && $parentSpan->getSampled()) {
            $span = $parentSpan->startChild($context);

            $scope->setSpan($span);
        }

        try {
            return $trace($scope);
        } catch (\Throwable $exception) {
            if ($span !== null && $span->getStatus() === null) {
                $span->setStatus(SpanStatus::internalError());
            }

            throw $exception;
        } finally {
            if ($span !== null) {
                $span->finish();

                $scope->setSpan($parentSpan);
            }
        }
    });
}

/**
 * Returns the OTLP traces endpoint configured for the current client.
 */
function getOtlpTracesEndpointUrl(): ?string
{
    $client = SentrySdk::getClient();

    $integration = $client->getIntegration(OTLPIntegration::class);
    if ($integration instanceof OTLPIntegration && $integration->getCollectorUrl() !== null) {
        return $integration->getCollectorUrl();
    }

    $dsn = $client->getOptions()->getDsn();
    if ($dsn === null) {
        return null;
    }

    return $dsn->getOtlpTracesEndpointUrl();
}

/**
 * Creates the current Sentry traceparent string, to be used as a HTTP header value
 * or HTML meta tag value.
 * This function is context aware, as in it either returns the traceparent based
 * on the current span, or the scope's propagation context.
 */
function getTraceparent(?IsolationScope $scope = null): string
{
    $scope = $scope ?? SentrySdk::getIsolationScope();
    $client = SentrySdk::getClient($scope);
    $options = $client->getOptions();

    if ($options->getTraceLifecycle() === 'stream') {
        if ($options->isTracingEnabled()) {
            $span = $scope->getStreamedSpan();
            if ($span !== null) {
                return $span->toTraceparent($scope);
            }
        }

        if (Scope::getExternalPropagationContext() !== null) {
            return '';
        }

        return $scope->getPropagationContext()->toTraceparent();
    }

    if ($options->isTracingEnabled()) {
        $span = $scope->getSpan();
        if ($span !== null) {
            return $span->toTraceparent();
        }
    }

    if ($scope->hasExternalPropagationContext()) {
        return '';
    }

    return $scope->getPropagationContext()->toTraceparent();
}

/**
 * Creates the baggage content string, to be used as a HTTP header value
 * or HTML meta tag value.
 * This function is context aware, as in it either returns the baggage based
 * on the current span or the scope's propagation context.
 */
function getBaggage(?IsolationScope $scope = null): string
{
    $scope = $scope ?? SentrySdk::getIsolationScope();
    $client = SentrySdk::getClient($scope);
    $options = $client->getOptions();

    if ($options->getTraceLifecycle() === 'stream') {
        if ($options->isTracingEnabled()) {
            $span = $scope->getStreamedSpan();
            if ($span !== null) {
                $dynamicSamplingContext = $span->getDynamicSamplingContext($options);
                if ($dynamicSamplingContext !== null) {
                    return (string) $dynamicSamplingContext;
                }
            }
        }

        if (Scope::getExternalPropagationContext() !== null) {
            return '';
        }

        return $scope->getPropagationContext()->toBaggage($scope);
    }

    if ($options->isTracingEnabled()) {
        $span = $scope->getSpan();
        if ($span !== null) {
            return $span->toBaggage();
        }
    }

    if ($scope->hasExternalPropagationContext()) {
        return '';
    }

    return $scope->getPropagationContext()->toBaggage($scope);
}

/**
 * Starts a new trace by resetting the propagation context of the current
 * isolation scope. A streamed span that is still active is no longer the parent
 * of new spans, but it is still sent when it ends.
 */
function startNewTrace(): void
{
    SentrySdk::getIsolationScope()
        ->setPropagationContext(PropagationContext::fromDefaults())
        ->setStreamedSpan(null);
}

/**
 * Continue a trace based on HTTP header values.
 * If the SDK is configured with enabled tracing,
 * this function returns a populated TransactionContext.
 * In any other cases, it populates the propagation context on the scope.
 * A streamed span that is still active is no longer the parent of new spans.
 */
function continueTrace(string $sentryTrace, string $baggage): TransactionContext
{
    // With the new `strict_trace_continuation`, it's possible that we start two new
    // traces if we parse the TransactionContext and PropagationContext from the same
    // headers. To make sure the trace is the same, we will create one transaction
    // context from headers and copy relevant information over.
    $transactionContext = TransactionContext::fromHeaders($sentryTrace, $baggage);
    $propagationContext = PropagationContext::fromDefaults();
    $metadata = $transactionContext->getMetadata();

    $hasIncomingTrace = $transactionContext->getTraceId() !== null;
    $traceId = $transactionContext->getTraceId() ?? $propagationContext->getTraceId();
    $transactionContext->setTraceId($traceId);
    $propagationContext->setTraceId($traceId);

    $propagationContext->setParentSpanId($transactionContext->getParentSpanId());
    $propagationContext->setParentSampled($transactionContext->getParentSampled());
    $propagationContext->setParentSamplingRate($metadata->getParentSamplingRate());
    $propagationContext->setSampleRand($metadata->getSampleRand());

    $dynamicSamplingContext = $metadata->getDynamicSamplingContext();
    if ($dynamicSamplingContext !== null) {
        $propagationContext->setDynamicSamplingContext($dynamicSamplingContext);
    }

    if ($hasIncomingTrace) {
        $propagationContext->markAsIncomingTrace();
    }

    SentrySdk::getIsolationScope()
        ->setPropagationContext($propagationContext)
        ->setStreamedSpan(null);

    return $transactionContext;
}

/**
 * Get the Sentry Logs client.
 */
function logger(): Logs
{
    return Logs::getInstance();
}

/**
 * Get the Sentry Metrics client.
 */
function metrics(): Metrics
{
    return Metrics::getInstance();
}

/**
 * Get the Sentry Profiles client.
 */
function profiler(): Profiles
{
    return Profiles::getInstance();
}

/**
 * Adds a feature flag evaluation to the current isolation scope.
 * When invoked repeatedly for the same name, the most recent value is used.
 * Non-boolean values are ignored.
 *
 * @param bool $result The boolean evaluation result
 */
function addFeatureFlag(string $name, $result): void
{
    SentrySdk::getIsolationScope()->addFeatureFlag($name, $result);
}

/**
 * Adds an attachment to the current isolation scope. For large attachments, it might be helpful
 * to use the SDK Sidecar Transport: https://docs.sentry.io/platforms/php/agent/.
 */
function addAttachment(Attachment $attachment): void
{
    SentrySdk::getIsolationScope()->addAttachment($attachment);
}

/**
 * Flushes all buffered telemetry data.
 *
 * This is a convenience facade that forwards the flush operation to all
 * internally managed components. Each component is flushed independently so
 * a failure in one does not prevent the others from flushing.
 *
 * Calling this method is equivalent to invoking `flush()` on each component
 * individually. It does not change flushing behavior, improve performance,
 * or reduce the number of network requests.
 *
 * @param int|null $timeout The maximum number of seconds to wait while flushing the client transport
 */
function flush(?int $timeout = null): void
{
    SentrySdk::flush($timeout);
}
