<?php

declare(strict_types=1);

namespace Sentry;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sentry\DataCollection\DataCollectionOptions;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\Integration\ErrorListenerIntegration;
use Sentry\Integration\IntegrationInterface;
use Sentry\Logs\Log;
use Sentry\Metrics\Types\Metric;
use Sentry\Tracing\SpanFilter;
use Sentry\Tracing\StreamedSpan;
use Sentry\Transport\TransportInterface;

/**
 * Configuration container for the Sentry client.
 *
 * @author Stefano Arlandini <sarlandini@alice.it>
 */
final class Options
{
    /**
     * Options that have no effect in each `trace_lifecycle` mode and a hint on what to do instead.
     */
    private const INCOMPATIBLE_OPTIONS = [
        'stream' => [
            'ignore_transactions' => 'Use "ignore_spans" instead.',
            'before_send_transaction' => 'Use "before_send_span" instead.',
            'trace_ignore_status_codes' => 'There is no replacement.',
            'profiles_sample_rate' => 'Use continuous profiling with "profile_session_sample_rate" instead.',
            'profiles_sampler' => 'Use continuous profiling with "profile_session_sample_rate" instead.',
            'profiler_factory' => 'Use continuous profiling with "profile_session_sample_rate" instead.',
        ],
        'static' => [
            'ignore_spans' => 'Set "trace_lifecycle" to "stream" or use "ignore_transactions" instead.',
            'before_send_span' => 'Set "trace_lifecycle" to "stream" or use "before_send_transaction" instead.',
            'span_flush_threshold' => 'Set "trace_lifecycle" to "stream" to use it.',
        ],
    ];

    /**
     * The default maximum number of breadcrumbs that will be sent with an
     * event.
     */
    public const DEFAULT_MAX_BREADCRUMBS = 100;

    /**
     * The default maximum execution time in seconds for the request+response
     * as a whole.
     */
    public const DEFAULT_HTTP_TIMEOUT = 5;

    /**
     * The default maximum number of seconds to wait while trying to connect to a
     * server.
     */
    public const DEFAULT_HTTP_CONNECT_TIMEOUT = 2;

    /**
     * @var array<string, mixed> The configuration options
     */
    private $options;

    /**
     * @var OptionsResolver The options resolver
     */
    private $resolver;

    /**
     * @var SpanFilter|null
     */
    private $ignoreSpansFilter;

    /**
     * @param array<string, mixed> $options The configuration options
     */
    public function __construct(array $options = [])
    {
        $this->resolver = new OptionsResolver();

        $this->configureOptions($this->resolver);

        // Make the logger available to normalizers of nested options such as `data_collection` while resolving
        $this->options = ['logger' => $this->getLoggerOrNullLogger($options)];
        $this->options = $this->resolver->resolve($options, $this->getLoggerOrNullLogger($options));
    }

    /**
     * Gets the prefixes which should be stripped from filenames to create
     * relative paths.
     *
     * @return string[]
     */
    public function getPrefixes(): array
    {
        return $this->options['prefixes'];
    }

    /**
     * Sets the prefixes which should be stripped from filenames to create
     * relative paths.
     *
     * @param string[] $prefixes The prefixes
     */
    public function setPrefixes(array $prefixes): self
    {
        return $this->updateOptions(['prefixes' => $prefixes]);
    }

    /**
     * Gets the sampling factor to apply to events. A value of 0 will deny
     * sending any events, and a value of 1 will send 100% of events.
     */
    public function getSampleRate(): float
    {
        return $this->options['sample_rate'];
    }

    /**
     * Sets the sampling factor to apply to events. A value of 0 will deny
     * sending any events, and a value of 1 will send 100% of events.
     *
     * @param float $sampleRate The sampling factor
     */
    public function setSampleRate(float $sampleRate): self
    {
        return $this->updateOptions(['sample_rate' => $sampleRate]);
    }

    /**
     * Gets the sampling factor to apply to transaction. A value of 0 will deny
     * sending any transaction, and a value of 1 will send 100% of transaction.
     */
    public function getTracesSampleRate(): ?float
    {
        return $this->options['traces_sample_rate'];
    }

    /**
     * Gets the number of buffered logs that trigger an immediate flush.
     */
    public function getLogFlushThreshold(): ?int
    {
        /**
         * @var int|null $logFlushThreshold
         */
        $logFlushThreshold = $this->options['log_flush_threshold'];

        return $logFlushThreshold;
    }

    /**
     * Sets the number of buffered logs that trigger an immediate flush.
     * null will never trigger an immediate flush.
     */
    public function setLogFlushThreshold(?int $logFlushThreshold): self
    {
        return $this->updateOptions(['log_flush_threshold' => $logFlushThreshold]);
    }

    /**
     * Gets the number of buffered metrics that trigger an immediate flush.
     */
    public function getMetricFlushThreshold(): ?int
    {
        /**
         * @var int|null $metricFlushThreshold
         */
        $metricFlushThreshold = $this->options['metric_flush_threshold'];

        return $metricFlushThreshold;
    }

    /**
     * Sets the number of buffered metrics that trigger an immediate flush.
     * null will never trigger an immediate flush.
     */
    public function setMetricFlushThreshold(?int $metricFlushThreshold): self
    {
        return $this->updateOptions(['metric_flush_threshold' => $metricFlushThreshold]);
    }

    /**
     * Gets the number of buffered spans of a trace that trigger an immediate flush.
     */
    public function getSpanFlushThreshold(): int
    {
        /**
         * @var int $spanFlushThreshold
         */
        $spanFlushThreshold = $this->options['span_flush_threshold'];

        return $spanFlushThreshold;
    }

    /**
     * Sets the number of buffered spans of a trace that trigger an immediate flush.
     * No spans are dropped when it is reached. It only has an effect if the
     * `trace_lifecycle` option is set to `stream`.
     */
    public function setSpanFlushThreshold(int $spanFlushThreshold): self
    {
        return $this->updateOptions(['span_flush_threshold' => $spanFlushThreshold]);
    }

    /**
     * Sets the sampling factor to apply to transactions. A value of 0 will deny
     * sending any transactions, and a value of 1 will send 100% of transactions.
     *
     * @param ?float $sampleRate The sampling factor
     */
    public function setTracesSampleRate(?float $sampleRate): self
    {
        return $this->updateOptions(['traces_sample_rate' => $sampleRate]);
    }

    public function getProfilesSampleRate(): ?float
    {
        /** @var int|float|null $value */
        $value = $this->options['profiles_sample_rate'] ?? null;

        return $value ?? null;
    }

    public function setProfilesSampleRate(?float $sampleRate): self
    {
        return $this->updateOptions(['profiles_sample_rate' => $sampleRate]);
    }

    /**
     * Gets a callback that will be invoked when we sample a profile.
     *
     * @phpstan-return null|callable(Tracing\SamplingContext): float
     */
    public function getProfilesSampler(): ?callable
    {
        /** @var callable(Tracing\SamplingContext): float|null $value */
        $value = $this->options['profiles_sampler'];

        return $value;
    }

    /**
     * Sets a callback that will be invoked when we take the profiling sampling decision.
     * Return a number between 0 and 1 to define the sample rate for the provided SamplingContext.
     *
     * @param ?callable $sampler The sampler
     *
     * @phpstan-param null|callable(Tracing\SamplingContext): float $sampler
     */
    public function setProfilesSampler(?callable $sampler): self
    {
        return $this->updateOptions(['profiles_sampler' => $sampler]);
    }

    /**
     * Gets the sampling factor to apply to continuous profiling sessions. The
     * sampling decision is made once per profiling session.
     */
    public function getProfileSessionSampleRate(): ?float
    {
        /** @var int|float|null $value */
        $value = $this->options['profile_session_sample_rate'];

        return $value;
    }

    /**
     * Gets the factory used to create a profiler for each sampled transaction.
     *
     * @phpstan-return null|callable(Options): Profiling\ProfilerInterface
     */
    public function getProfilerFactory(): ?callable
    {
        /** @var callable(Options): Profiling\ProfilerInterface|null $value */
        $value = $this->options['profiler_factory'];

        return $value;
    }

    /**
     * Sets the sampling factor to apply to continuous profiling sessions. A
     * value of 0 or null disables continuous profiling, and a value of 1
     * profiles every session. It has no effect if transaction-based profiling
     * is configured via `profiles_sample_rate` or `profiles_sampler`.
     *
     * @param ?float $sampleRate The sampling factor
     */
    public function setProfileSessionSampleRate(?float $sampleRate): self
    {
        return $this->updateOptions(['profile_session_sample_rate' => $sampleRate]);
    }

    /**
     * Gets how the lifecycle of the continuous profiler is controlled.
     *
     * @return 'manual'|'trace'
     */
    public function getProfileLifecycle(): string
    {
        /** @var 'manual'|'trace' $value */
        $value = $this->options['profile_lifecycle'];

        return $value;
    }

    /**
     * Sets how the lifecycle of the continuous profiler is controlled.
     *
     * @param string $profileLifecycle The lifecycle mode. It can be set to one
     *                                 of the following values:
     *
     *                                  - manual: the profiler is started and
     *                                    stopped explicitly
     *                                  - trace: the profiler runs automatically
     *                                    while at least one sampled root
     *                                    transaction is active
     *
     * @phpstan-param 'manual'|'trace' $profileLifecycle
     */
    public function setProfileLifecycle(string $profileLifecycle): self
    {
        return $this->updateOptions(['profile_lifecycle' => $profileLifecycle]);
    }

    /**
     * Sets the factory used to create a profiler for each sampled transaction.
     * Return a new profiler for each transaction so concurrent profiles remain independent.
     * When null, the SDK uses its default Excimer profiler.
     *
     * @param ?callable $factory The factory
     *
     * @phpstan-param null|callable(Options): Profiling\ProfilerInterface $factory
     */
    public function setProfilerFactory(?callable $factory): self
    {
        return $this->updateOptions(['profiler_factory' => $factory]);
    }

    /**
     * Gets how traces are sent to Sentry.
     *
     * @return 'static'|'stream'
     */
    public function getTraceLifecycle(): string
    {
        /** @var 'static'|'stream' $value */
        $value = $this->options['trace_lifecycle'];

        return $value;
    }

    /**
     * Sets how traces are sent to Sentry. This option does not enable tracing.
     *
     * @param string $traceLifecycle The lifecycle mode. It can be set to one
     *                               of the following values:
     *
     *                                - static: spans are collected and sent
     *                                  together once their transaction finishes
     *                                - stream: spans are sent in batches while
     *                                  the trace is still running. Transactions
     *                                  are not sent in this mode
     *
     * @phpstan-param 'static'|'stream' $traceLifecycle
     */
    public function setTraceLifecycle(string $traceLifecycle): self
    {
        return $this->updateOptions(['trace_lifecycle' => $traceLifecycle]);
    }

    /**
     * Gets whether tracing is enabled or not. The feature is enabled when at
     * least one of the `traces_sample_rate` and `traces_sampler` options is
     * set.
     */
    public function isTracingEnabled(): bool
    {
        return $this->getTracesSampleRate() !== null || $this->getTracesSampler() !== null;
    }

    /**
     * Gets whether the stacktrace will be attached on captureMessage.
     */
    public function shouldAttachStacktrace(): bool
    {
        /** @var bool $attachStacktrace */
        $attachStacktrace = $this->options['attach_stacktrace'];

        return $attachStacktrace;
    }

    /**
     * Sets whether the stacktrace will be attached on captureMessage.
     *
     * @param bool $enable Flag indicating if the stacktrace will be attached to captureMessage calls
     */
    public function setAttachStacktrace(bool $enable): self
    {
        return $this->updateOptions(['attach_stacktrace' => $enable]);
    }

    /**
     * Gets the data collection options.
     */
    public function getDataCollection(): DataCollectionOptions
    {
        /** @var DataCollectionOptions $dataCollection */
        $dataCollection = $this->options['data_collection'];

        return $dataCollection;
    }

    /**
     * Sets the data collection options.
     *
     * @param DataCollectionOptions|array<string, mixed> $dataCollection
     */
    public function setDataCollection($dataCollection): self
    {
        return $this->updateOptions(['data_collection' => $dataCollection]);
    }

    /**
     * Gets the environment.
     */
    public function getEnvironment(): ?string
    {
        return $this->options['environment'];
    }

    /**
     * Sets the environment.
     *
     * @param string|null $environment The environment
     */
    public function setEnvironment(?string $environment): self
    {
        return $this->updateOptions(['environment' => $environment]);
    }

    /**
     * Gets the list of paths to exclude from in_app detection.
     *
     * @return string[]
     */
    public function getInAppExcludedPaths(): array
    {
        return $this->options['in_app_exclude'];
    }

    /**
     * Sets the list of paths to exclude from in_app detection.
     *
     * @param string[] $paths The list of paths
     */
    public function setInAppExcludedPaths(array $paths): self
    {
        return $this->updateOptions(['in_app_exclude' => $paths]);
    }

    /**
     * Gets the list of paths which has to be identified as in_app.
     *
     * @return string[]
     */
    public function getInAppIncludedPaths(): array
    {
        return $this->options['in_app_include'];
    }

    /**
     * Set the list of paths to include in in_app detection.
     *
     * @param string[] $paths The list of paths
     */
    public function setInAppIncludedPaths(array $paths): self
    {
        return $this->updateOptions(['in_app_include' => $paths]);
    }

    /**
     * Gets a PSR-3 compatible logger to log internal debug messages.
     */
    public function getLogger(): ?LoggerInterface
    {
        return $this->options['logger'] ?? null;
    }

    /**
     * Helper to always get a logger instance even if it was not set.
     *
     * It checks for a logger using the following order:
     * 1. the passed `$options`
     * 2. already configured `logger` option
     * 3. `NullLogger` as fallback
     *
     * @param array<string, mixed> $options
     */
    public function getLoggerOrNullLogger(array $options = []): LoggerInterface
    {
        if (isset($options['logger']) && $options['logger'] instanceof LoggerInterface) {
            return $options['logger'];
        }

        return $this->getLogger() ?? new NullLogger();
    }

    /**
     * Sets a PSR-3 compatible logger to log internal debug messages.
     */
    public function setLogger(LoggerInterface $logger): self
    {
        return $this->updateOptions(['logger' => $logger]);
    }

    public function isSpotlightEnabled(): bool
    {
        return \is_string($this->options['spotlight']) || $this->options['spotlight'] === true;
    }

    /**
     * @param bool|string $enable can be passed a boolean or the Spotlight URL (which will also enable Spotlight)
     */
    public function enableSpotlight($enable): self
    {
        return $this->updateOptions(['spotlight' => $enable]);
    }

    public function getSpotlightUrl(): string
    {
        if (\is_string($this->options['spotlight'])) {
            return $this->options['spotlight'];
        }

        return 'http://localhost:8969/stream';
    }

    /**
     * Gets the release tag to be passed with every event sent to Sentry.
     */
    public function getRelease(): ?string
    {
        /** @var string|null $release */
        $release = $this->options['release'];

        return $release;
    }

    /**
     * Sets the release tag to be passed with every event sent to Sentry.
     *
     * @param string|null $release The release
     */
    public function setRelease(?string $release): self
    {
        return $this->updateOptions(['release' => $release]);
    }

    /**
     * Gets the DSN of the Sentry server the authenticated user is bound to.
     */
    public function getDsn(): ?Dsn
    {
        return $this->options['dsn'];
    }

    /**
     * Gets the Org ID.
     */
    public function getOrgId(): ?int
    {
        return $this->options['org_id'];
    }

    /**
     * Sets the Org ID.
     */
    public function setOrgId(int $orgId): self
    {
        return $this->updateOptions(['org_id' => $orgId]);
    }

    /**
     * Gets the name of the server the SDK is running on (e.g. the hostname).
     */
    public function getServerName(): string
    {
        /** @var string $serverName */
        $serverName = $this->options['server_name'];

        return $serverName;
    }

    /**
     * Sets the name of the server the SDK is running on (e.g. the hostname).
     *
     * @param string $serverName The server name
     */
    public function setServerName(string $serverName): self
    {
        return $this->updateOptions(['server_name' => $serverName]);
    }

    /**
     * Gets a list of exceptions to be ignored and not sent to Sentry.
     *
     * @return string[]
     *
     * @phpstan-return list<class-string<\Throwable>>
     */
    public function getIgnoreExceptions(): array
    {
        return $this->options['ignore_exceptions'];
    }

    /**
     * Sets a list of exceptions to be ignored and not sent to Sentry.
     *
     * @param string[] $ignoreErrors The list of exceptions to be ignored
     */
    public function setIgnoreExceptions(array $ignoreErrors): self
    {
        return $this->updateOptions(['ignore_exceptions' => $ignoreErrors]);
    }

    /**
     * Gets a list of rules for spans to be ignored and not sent to Sentry.
     *
     * @return array<string|array{name?: string, attributes?: array<string, mixed>}>
     */
    public function getIgnoreSpans(): array
    {
        /** @var array<string|array{name?: string, attributes?: array<string, mixed>}> $ignoreSpans */
        $ignoreSpans = $this->options['ignore_spans'];

        return $ignoreSpans;
    }

    /**
     * Sets a list of rules for spans to be ignored and not sent to Sentry.
     *
     * @param array<string|array{name?: string, attributes?: array<string, mixed>}> $ignoreSpans The list of span ignore rules
     */
    public function setIgnoreSpans(array $ignoreSpans): self
    {
        return $this->updateOptions(['ignore_spans' => $ignoreSpans]);
    }

    /**
     * Returns the compiled span filter for the "ignore_spans" option, or null
     * when no rules are configured.
     *
     * @internal
     */
    public function getIgnoreSpansFilter(): ?SpanFilter
    {
        if (empty($this->options['ignore_spans'])) {
            return null;
        }

        if ($this->ignoreSpansFilter === null) {
            $this->ignoreSpansFilter = new SpanFilter($this->getIgnoreSpans(), $this->getLoggerOrNullLogger());
        }

        return $this->ignoreSpansFilter;
    }

    /**
     * Gets a list of transaction names to be ignored and not sent to Sentry.
     *
     * @return string[]
     */
    public function getIgnoreTransactions(): array
    {
        return $this->options['ignore_transactions'];
    }

    /**
     * Sets a list of transaction names to be ignored and not sent to Sentry.
     *
     * @param string[] $ignoreTransaction The list of transaction names to be ignored
     */
    public function setIgnoreTransactions(array $ignoreTransaction): self
    {
        return $this->updateOptions(['ignore_transactions' => $ignoreTransaction]);
    }

    /**
     * Gets the HTTP status codes of incoming requests whose transactions are
     * not sent to Sentry. Each entry is either a single status code or an
     * inclusive `[min, max]` range.
     *
     * @return array<int|array{int, int}>
     */
    public function getTraceIgnoreStatusCodes(): array
    {
        /** @var array<int|array{int, int}> $statusCodes */
        $statusCodes = $this->options['trace_ignore_status_codes'];

        return $statusCodes;
    }

    /**
     * Sets the HTTP status codes of incoming requests whose transactions are
     * not sent to Sentry. A transaction is discarded when the value of its
     * `http.response.status_code` data matches one of the entries.
     *
     * @param array<int|array{int, int}> $statusCodes A list of status codes or inclusive `[min, max]` ranges, e.g. `[404, [500, 599]]`
     */
    public function setTraceIgnoreStatusCodes(array $statusCodes): self
    {
        return $this->updateOptions(['trace_ignore_status_codes' => $statusCodes]);
    }

    /**
     * Gets a callback that will be invoked before an event is sent to the server.
     * If `null` is returned it won't be sent.
     *
     * @phpstan-return callable(Event, ?EventHint): ?Event
     */
    public function getBeforeSendCallback(): callable
    {
        return $this->options['before_send'];
    }

    /**
     * Sets a callable to be called to decide whether an event should
     * be captured or not.
     *
     * @param callable $callback The callable
     *
     * @phpstan-param callable(Event, ?EventHint): ?Event $callback
     */
    public function setBeforeSendCallback(callable $callback): self
    {
        return $this->updateOptions(['before_send' => $callback]);
    }

    /**
     * Gets a callback that will be invoked before an transaction is sent to the server.
     * If `null` is returned it won't be sent.
     *
     * @phpstan-return callable(Event, ?EventHint): ?Event
     */
    public function getBeforeSendTransactionCallback(): callable
    {
        return $this->options['before_send_transaction'];
    }

    /**
     * Sets a callable to be called to decide whether an transaction should
     * be captured or not.
     *
     * @param callable $callback The callable
     *
     * @phpstan-param callable(Event, ?EventHint): ?Event $callback
     */
    public function setBeforeSendTransactionCallback(callable $callback): self
    {
        return $this->updateOptions(['before_send_transaction' => $callback]);
    }

    /**
     * Gets a callback that will be invoked before a check-in is sent to the server.
     * If `null` is returned it won't be sent.
     *
     * @phpstan-return callable(Event, ?EventHint): ?Event
     */
    public function getBeforeSendCheckInCallback(): callable
    {
        return $this->options['before_send_check_in'];
    }

    /**
     * Sets a callable to be called to decide whether a check-in should
     * be captured or not.
     *
     * @param callable $callback The callable
     *
     * @phpstan-param callable(Event, ?EventHint): ?Event $callback
     */
    public function setBeforeSendCheckInCallback(callable $callback): self
    {
        return $this->updateOptions(['before_send_check_in' => $callback]);
    }

    /**
     * Gets a callback that will be invoked before an log is sent to the server.
     * If `null` is returned it won't be sent.
     *
     * @phpstan-return callable(Log): ?Log
     */
    public function getBeforeSendLogCallback(): callable
    {
        return $this->options['before_send_log'];
    }

    /**
     * Sets a callable to be called to decide whether a log should
     * be captured or not.
     *
     * @param callable $callback The callable
     *
     * @phpstan-param callable(Log): ?Log $callback
     */
    public function setBeforeSendLogCallback(callable $callback): self
    {
        return $this->updateOptions(['before_send_log' => $callback]);
    }

    /**
     * Gets a callback that will be invoked before a metric is added.
     * Returning `null` means that the metric will be discarded.
     *
     * @phpstan-return callable(Metric): ?Metric
     */
    public function getBeforeSendMetricCallback(): callable
    {
        /** @var callable(Metric): ?Metric $callback */
        $callback = $this->options['before_send_metric'];

        return $callback;
    }

    /**
     * Sets a new callback that is invoked before metrics are sent.
     * Returning `null` means that the metric will be discarded.
     *
     * @param callable $callback The callable
     *
     * @phpstan-param callable(Metric): ?Metric $callback
     *
     * @return $this
     */
    public function setBeforeSendMetricCallback(callable $callback): self
    {
        return $this->updateOptions(['before_send_metric' => $callback]);
    }

    /**
     * Gets a callback that will be invoked before a streamed span is sent to
     * the server. Only the name and attributes of the returned span are used;
     * spans cannot be dropped here.
     *
     * @phpstan-return null|callable(StreamedSpan): StreamedSpan
     */
    public function getBeforeSendSpanCallback(): ?callable
    {
        /** @var (callable(StreamedSpan): StreamedSpan)|null $callback */
        $callback = $this->options['before_send_span'];

        return $callback;
    }

    /**
     * Sets a callback that will be invoked before a streamed span is sent to
     * the server. Only the name and attributes of the returned span are used;
     * spans cannot be dropped here.
     *
     * @param callable|null $callback The callback
     *
     * @phpstan-param null|callable(StreamedSpan): StreamedSpan $callback
     *
     * @return $this
     */
    public function setBeforeSendSpanCallback(?callable $callback): self
    {
        return $this->updateOptions(['before_send_span' => $callback]);
    }

    /**
     * Gets an allow list of trace propagation targets.
     *
     * @return string[]|null
     */
    public function getTracePropagationTargets(): ?array
    {
        return $this->options['trace_propagation_targets'];
    }

    /**
     * Set an allow list of trace propagation targets.
     *
     * @param string[] $tracePropagationTargets Trace propagation targets
     */
    public function setTracePropagationTargets(array $tracePropagationTargets): self
    {
        return $this->updateOptions(['trace_propagation_targets' => $tracePropagationTargets]);
    }

    /**
     * Returns whether strict trace continuation is enabled or not.
     */
    public function isStrictTraceContinuationEnabled(): bool
    {
        /**
         * @var bool $result
         */
        $result = $this->options['strict_trace_continuation'];

        return $result;
    }

    /**
     * Sets if strict trace continuation should be enabled or not.
     */
    public function enableStrictTraceContinuation(bool $strictTraceContinuation): self
    {
        return $this->updateOptions(['strict_trace_continuation' => $strictTraceContinuation]);
    }

    /**
     * Gets a list of default tags for events.
     *
     * @return array<string, string>
     */
    public function getTags(): array
    {
        return $this->options['tags'];
    }

    /**
     * Sets a list of default tags for events.
     *
     * @param array<string, string> $tags A list of tags
     */
    public function setTags(array $tags): self
    {
        return $this->updateOptions(['tags' => $tags]);
    }

    /**
     * Gets a bit mask for error_reporting used in {@link ErrorListenerIntegration} to filter which errors to report.
     */
    public function getErrorTypes(): int
    {
        return $this->options['error_types'] ?? error_reporting();
    }

    /**
     * Sets a bit mask for error_reporting used in {@link ErrorListenerIntegration} to filter which errors to report.
     *
     * @param int $errorTypes The bit mask
     */
    public function setErrorTypes(int $errorTypes): self
    {
        return $this->updateOptions(['error_types' => $errorTypes]);
    }

    /**
     * Gets the maximum number of breadcrumbs sent with events.
     */
    public function getMaxBreadcrumbs(): int
    {
        return $this->options['max_breadcrumbs'];
    }

    /**
     * Sets the maximum number of breadcrumbs sent with events.
     *
     * @param int $maxBreadcrumbs The maximum number of breadcrumbs
     */
    public function setMaxBreadcrumbs(int $maxBreadcrumbs): self
    {
        return $this->updateOptions(['max_breadcrumbs' => $maxBreadcrumbs]);
    }

    /**
     * Gets a callback that will be invoked when adding a breadcrumb.
     *
     * @phpstan-return callable(Breadcrumb): ?Breadcrumb
     */
    public function getBeforeBreadcrumbCallback(): callable
    {
        return $this->options['before_breadcrumb'];
    }

    /**
     * Sets a callback that will be invoked when adding a breadcrumb, allowing
     * to optionally modify it before adding it to future events. Note that you
     * must return a valid breadcrumb from this callback. If you do not wish to
     * modify the breadcrumb, simply return it at the end. Returning `null` will
     * cause the breadcrumb to be dropped.
     *
     * @param callable $callback The callback
     *
     * @phpstan-param callable(Breadcrumb): ?Breadcrumb $callback
     */
    public function setBeforeBreadcrumbCallback(callable $callback): self
    {
        return $this->updateOptions(['before_breadcrumb' => $callback]);
    }

    /**
     * Sets the list of integrations that should be installed after SDK was
     * initialized or a function that receives default integrations and returns
     * a new, updated list.
     *
     * @param IntegrationInterface[]|callable(IntegrationInterface[]): IntegrationInterface[] $integrations The list or callable
     */
    public function setIntegrations($integrations): self
    {
        return $this->updateOptions(['integrations' => $integrations]);
    }

    /**
     * Returns all configured integrations that will be used by the Client.
     *
     * @return IntegrationInterface[]|callable(IntegrationInterface[]): IntegrationInterface[]
     */
    public function getIntegrations()
    {
        return $this->options['integrations'];
    }

    public function setTransport(TransportInterface $transport): self
    {
        return $this->updateOptions(['transport' => $transport]);
    }

    public function getTransport(): ?TransportInterface
    {
        return $this->options['transport'];
    }

    public function setHttpClient(HttpClientInterface $httpClient): self
    {
        return $this->updateOptions(['http_client' => $httpClient]);
    }

    public function getHttpClient(): ?HttpClientInterface
    {
        return $this->options['http_client'];
    }

    /**
     * Returns whether the SDK should record and send client reports about discarded telemetry.
     */
    public function shouldSendClientReports(): bool
    {
        return $this->options['send_client_reports'];
    }

    /**
     * Sets whether the SDK should record and send client reports about discarded telemetry.
     *
     * @param bool $enable Flag indicating if client reports will be sent
     */
    public function setSendClientReports(bool $enable): self
    {
        return $this->updateOptions(['send_client_reports' => $enable]);
    }

    /**
     * Returns whether the default integrations are enabled.
     */
    public function hasDefaultIntegrations(): bool
    {
        return $this->options['default_integrations'];
    }

    /**
     * Sets whether the default integrations are enabled.
     *
     * @param bool $enable Flag indicating whether the default integrations should be enabled
     */
    public function setDefaultIntegrations(bool $enable): self
    {
        return $this->updateOptions(['default_integrations' => $enable]);
    }

    /**
     * Gets the max length for values in the event payload,
     * or null if there is no limit.
     */
    public function getMaxValueLength(): ?int
    {
        /**
         * @var int|null $maxValueLength
         */
        $maxValueLength = $this->options['max_value_length'];

        return $maxValueLength;
    }

    /**
     * Sets the max length for specific values in the event payload.
     *
     * @param int|null $maxValueLength The number of characters after which the values containing text will be truncated, or null for no limit
     */
    public function setMaxValueLength(?int $maxValueLength): self
    {
        return $this->updateOptions(['max_value_length' => $maxValueLength]);
    }

    /**
     * Gets the maximum number of items serialized from an array or an object,
     * or null if there is no limit.
     */
    public function getMaxBreadth(): ?int
    {
        /** @var int|null $maxBreadth */
        $maxBreadth = $this->options['max_breadth'];

        return $maxBreadth;
    }

    /**
     * Sets the maximum number of items serialized from an array or an object,
     * such as the arguments of the stack frames.
     *
     * @param int|null $maxBreadth The number of items after which the next ones are left out, or null for no limit
     */
    public function setMaxBreadth(?int $maxBreadth): self
    {
        return $this->updateOptions(['max_breadth' => $maxBreadth]);
    }

    /**
     * Gets the http proxy setting.
     */
    public function getHttpProxy(): ?string
    {
        return $this->options['http_proxy'];
    }

    /**
     * Sets the http proxy. Be aware this option only works when curl client is used.
     *
     * @param string|null $httpProxy The http proxy
     */
    public function setHttpProxy(?string $httpProxy): self
    {
        return $this->updateOptions(['http_proxy' => $httpProxy]);
    }

    public function getHttpProxyAuthentication(): ?string
    {
        return $this->options['http_proxy_authentication'];
    }

    public function setHttpProxyAuthentication(?string $httpProxy): self
    {
        return $this->updateOptions(['http_proxy_authentication' => $httpProxy]);
    }

    /**
     * Gets the maximum number of seconds to wait while trying to connect to a server.
     */
    public function getHttpConnectTimeout(): float
    {
        return $this->options['http_connect_timeout'];
    }

    /**
     * Sets the maximum number of seconds to wait while trying to connect to a server.
     *
     * @param float $httpConnectTimeout The amount of time in seconds
     */
    public function setHttpConnectTimeout(float $httpConnectTimeout): self
    {
        return $this->updateOptions(['http_connect_timeout' => $httpConnectTimeout]);
    }

    /**
     * Gets the maximum execution time for the request+response as a whole.
     */
    public function getHttpTimeout(): float
    {
        return $this->options['http_timeout'];
    }

    /**
     * Sets the maximum execution time for the request+response as a whole. The
     * value should also include the time for the connect phase, so it should be
     * greater than the value set for the `http_connect_timeout` option.
     *
     * @param float $httpTimeout The amount of time in seconds
     */
    public function setHttpTimeout(float $httpTimeout): self
    {
        return $this->updateOptions(['http_timeout' => $httpTimeout]);
    }

    public function getHttpSslVerifyPeer(): bool
    {
        return $this->options['http_ssl_verify_peer'];
    }

    public function setHttpSslVerifyPeer(bool $httpSslVerifyPeer): self
    {
        return $this->updateOptions(['http_ssl_verify_peer' => $httpSslVerifyPeer]);
    }

    public function getHttpSslNativeCa(): bool
    {
        return $this->options['http_ssl_native_ca'];
    }

    public function setHttpSslNativeCa(bool $httpSslNativeCa): self
    {
        return $this->updateOptions(['http_ssl_native_ca' => $httpSslNativeCa]);
    }

    /**
     * Returns whether the requests should be compressed using GZIP or not.
     */
    public function isHttpCompressionEnabled(): bool
    {
        return $this->options['http_compression'];
    }

    /**
     * Sets whether the request should be compressed using JSON or not.
     */
    public function setEnableHttpCompression(bool $enabled): self
    {
        return $this->updateOptions(['http_compression' => $enabled]);
    }

    /**
     * Returns whether a shared curl handle should be used or not.
     *
     * For PHP 8.5 and above, this will use the persistent curl handle. For previous PHP versions, it will use the
     * regular share handle.
     */
    public function isShareHandleEnabled(): bool
    {
        /**
         * @var bool $shareHandleEnabled
         */
        $shareHandleEnabled = $this->options['http_enable_curl_share_handle'];

        return $shareHandleEnabled;
    }

    /**
     * Sets whether the persistent curl handle should be used or not.
     *
     * For PHP 8.5 and above, this will use the persistent curl handle. For previous PHP versions, it will use the
     * regular share handle.
     */
    public function setEnableShareHandle(bool $enabled): self
    {
        return $this->updateOptions(['http_enable_curl_share_handle' => $enabled]);
    }

    /**
     * Gets whether the silenced errors should be captured or not.
     *
     * @return bool If true, errors silenced through the @ operator will be reported,
     *              ignored otherwise
     */
    public function shouldCaptureSilencedErrors(): bool
    {
        return $this->options['capture_silenced_errors'];
    }

    /**
     * Sets whether the silenced errors should be captured or not.
     *
     * @param bool $shouldCapture If set to true, errors silenced through the @
     *                            operator will be reported, ignored otherwise
     */
    public function setCaptureSilencedErrors(bool $shouldCapture): self
    {
        return $this->updateOptions(['capture_silenced_errors' => $shouldCapture]);
    }

    /**
     * Gets the limit up to which integrations should capture the HTTP request
     * body.
     */
    public function getMaxRequestBodySize(): string
    {
        return $this->options['max_request_body_size'];
    }

    /**
     * Sets the limit up to which integrations should capture the HTTP request
     * body.
     *
     * @param string $maxRequestBodySize The limit up to which request body are
     *                                   captured. It can be set to one of the
     *                                   following values:
     *
     *                                    - never: request bodies are never sent
     *                                    - small: only small request bodies will
     *                                      be captured where the cutoff for small
     *                                      depends on the SDK (typically 4KB)
     *                                    - medium: medium-sized requests and small
     *                                      requests will be captured. (typically 10KB)
     *                                    - always: the SDK will always capture the
     *                                      request body for as long as sentry can
     *                                      make sense of it
     */
    public function setMaxRequestBodySize(string $maxRequestBodySize): self
    {
        return $this->updateOptions(['max_request_body_size' => $maxRequestBodySize]);
    }

    /**
     * Gets the callbacks used to customize how objects are serialized in the payload
     * of the event.
     *
     * @return array<string, callable>
     */
    public function getClassSerializers(): array
    {
        return $this->options['class_serializers'];
    }

    /**
     * Sets a list of callables that will be called to customize how objects are
     * serialized in the event's payload. The list must be a map of FQCN/callable
     * pairs. Use `object` as the key to register a serializer that matches any
     * object; return `null` from it to fall back to the default serialization.
     *
     * @param array<string, callable> $serializers The list of serializer callbacks
     */
    public function setClassSerializers(array $serializers): self
    {
        return $this->updateOptions(['class_serializers' => $serializers]);
    }

    /**
     * Gets a callback that will be invoked when we sample a Transaction.
     *
     * @phpstan-return null|callable(Tracing\SamplingContext): float
     */
    public function getTracesSampler(): ?callable
    {
        return $this->options['traces_sampler'];
    }

    /**
     * Sets a callback that will be invoked when we take the sampling decision for Transactions.
     * Return a number between 0 and 1 to define the sample rate for the provided SamplingContext.
     *
     * @param ?callable $sampler The sampler
     *
     * @phpstan-param null|callable(Tracing\SamplingContext): float $sampler
     */
    public function setTracesSampler(?callable $sampler): self
    {
        return $this->updateOptions(['traces_sampler' => $sampler]);
    }

    /**
     * Configures the options of the client.
     *
     * @param OptionsResolver $resolver The resolver for the options
     */
    private function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setAllowedTypes('prefixes', 'string[]');
        $resolver->setAllowedTypes('sample_rate', ['int', 'float']);
        $resolver->setAllowedTypes('log_flush_threshold', ['null', 'int']);
        $resolver->setAllowedTypes('metric_flush_threshold', ['null', 'int']);
        $resolver->setAllowedTypes('span_flush_threshold', 'int');
        $resolver->setAllowedTypes('traces_sample_rate', ['null', 'int', 'float']);
        $resolver->setAllowedTypes('traces_sampler', ['null', 'callable']);
        $resolver->setAllowedTypes('trace_lifecycle', 'string');
        $resolver->setAllowedTypes('profiles_sample_rate', ['null', 'int', 'float']);
        $resolver->setAllowedTypes('profiles_sampler', ['null', 'callable']);
        $resolver->setAllowedTypes('profile_session_sample_rate', ['null', 'int', 'float']);
        $resolver->setAllowedTypes('profile_lifecycle', 'string');
        $resolver->setAllowedTypes('profiler_factory', ['null', 'callable']);
        $resolver->setAllowedTypes('attach_stacktrace', 'bool');
        $resolver->setAllowedTypes('environment', ['null', 'string']);
        $resolver->setAllowedTypes('in_app_exclude', 'string[]');
        $resolver->setAllowedTypes('in_app_include', 'string[]');
        $resolver->setAllowedTypes('logger', ['null', LoggerInterface::class]);
        $resolver->setAllowedTypes('spotlight', ['bool', 'string', 'null']);
        $resolver->setAllowedTypes('release', ['null', 'string']);
        $resolver->setAllowedTypes('dsn', ['null', 'string', 'bool', Dsn::class]);
        $resolver->setAllowedTypes('org_id', ['null', 'int']);
        $resolver->setAllowedTypes('server_name', 'string');
        $resolver->setAllowedTypes('before_send', ['callable']);
        $resolver->setAllowedTypes('before_send_transaction', ['callable']);
        $resolver->setAllowedTypes('before_send_check_in', ['callable']);
        $resolver->setAllowedTypes('before_send_log', 'callable');
        $resolver->setAllowedTypes('before_send_metric', ['callable']);
        $resolver->setAllowedTypes('before_send_span', ['null', 'callable']);
        $resolver->setAllowedTypes('ignore_exceptions', 'string[]');
        $resolver->setAllowedTypes('ignore_spans', 'array');
        $resolver->setAllowedTypes('ignore_transactions', 'string[]');
        $resolver->setAllowedTypes('trace_ignore_status_codes', 'array');
        $resolver->setAllowedTypes('trace_propagation_targets', ['null', 'string[]']);
        $resolver->setAllowedTypes('strict_trace_continuation', 'bool');
        $resolver->setAllowedTypes('tags', 'string[]');
        $resolver->setAllowedTypes('error_types', ['null', 'int']);
        $resolver->setAllowedTypes('max_breadcrumbs', 'int');
        $resolver->setAllowedTypes('before_breadcrumb', ['callable']);
        $resolver->setAllowedTypes('integrations', ['Sentry\\Integration\\IntegrationInterface[]', 'callable']);
        $resolver->setAllowedTypes('send_client_reports', 'bool');
        $resolver->setAllowedTypes('default_integrations', 'bool');
        $resolver->setAllowedTypes('max_value_length', ['null', 'int']);
        $resolver->setAllowedTypes('max_breadth', ['null', 'int']);
        $resolver->setAllowedTypes('transport', ['null', TransportInterface::class]);
        $resolver->setAllowedTypes('http_client', ['null', HttpClientInterface::class]);
        $resolver->setAllowedTypes('http_proxy', ['null', 'string']);
        $resolver->setAllowedTypes('http_proxy_authentication', ['null', 'string']);
        $resolver->setAllowedTypes('http_connect_timeout', ['int', 'float']);
        $resolver->setAllowedTypes('http_timeout', ['int', 'float']);
        $resolver->setAllowedTypes('http_ssl_verify_peer', 'bool');
        $resolver->setAllowedTypes('http_ssl_native_ca', 'bool');
        $resolver->setAllowedTypes('http_compression', 'bool');
        $resolver->setAllowedTypes('http_enable_curl_share_handle', 'bool');
        $resolver->setAllowedTypes('capture_silenced_errors', 'bool');
        $resolver->setAllowedTypes('max_request_body_size', 'string');
        $resolver->setAllowedTypes('class_serializers', 'array');
        $resolver->setAllowedTypes('data_collection', ['array', DataCollectionOptions::class]);

        $resolver->setAllowedValues('max_request_body_size', ['never', 'small', 'medium', 'always']);
        $resolver->setAllowedValues('profile_lifecycle', ['manual', 'trace']);
        $resolver->setAllowedValues('trace_lifecycle', ['static', 'stream']);
        $resolver->setAllowedValues('dsn', \Closure::fromCallable([$this, 'validateDsnOption']));
        $resolver->setAllowedValues('max_breadcrumbs', \Closure::fromCallable([$this, 'validateMaxBreadcrumbsOptions']));
        $resolver->setAllowedValues('class_serializers', \Closure::fromCallable([$this, 'validateClassSerializersOption']));
        $resolver->setAllowedValues('ignore_spans', \Closure::fromCallable([$this, 'validateIgnoreSpansOption']));
        $resolver->setAllowedValues('trace_ignore_status_codes', \Closure::fromCallable([$this, 'validateTraceIgnoreStatusCodesOption']));
        $resolver->setAllowedValues('max_value_length', \Closure::fromCallable([$this, 'validateMaxValueLengthOption']));
        $resolver->setAllowedValues('max_breadth', \Closure::fromCallable([$this, 'validateMaxBreadthOption']));
        $resolver->setAllowedValues('log_flush_threshold', \Closure::fromCallable([$this, 'validateLogFlushThresholdOption']));
        $resolver->setAllowedValues('metric_flush_threshold', \Closure::fromCallable([$this, 'validateMetricFlushThresholdOption']));
        $resolver->setAllowedValues('span_flush_threshold', \Closure::fromCallable([$this, 'validateSpanFlushThresholdOption']));

        $resolver->setNormalizer('dsn', \Closure::fromCallable([$this, 'normalizeDsnOption']));
        $resolver->setNormalizer('data_collection', \Closure::fromCallable([$this, 'normalizeDataCollectionOption']));

        $resolver->setNormalizer('prefixes', function (array $value): array {
            return array_map([$this, 'normalizeAbsolutePath'], $value);
        });

        $resolver->setNormalizer('spotlight', \Closure::fromCallable([$this, 'normalizeBooleanOrUrl']));

        $resolver->setNormalizer('in_app_exclude', function (array $value): array {
            return array_map([$this, 'normalizeAbsolutePath'], $value);
        });

        $resolver->setNormalizer('in_app_include', function (array $value): array {
            return array_map([$this, 'normalizeAbsolutePath'], $value);
        });

        $resolver->setDefaults([
            'integrations' => [],
            'default_integrations' => true,
            'prefixes' => array_filter(explode(\PATH_SEPARATOR, get_include_path() ?: '')),
            'sample_rate' => 1,
            'log_flush_threshold' => null,
            'metric_flush_threshold' => null,
            'span_flush_threshold' => 1000,
            'traces_sample_rate' => null,
            'traces_sampler' => null,
            'trace_lifecycle' => 'static',
            'profiles_sample_rate' => null,
            'profiles_sampler' => null,
            'profile_session_sample_rate' => null,
            'profile_lifecycle' => 'manual',
            'profiler_factory' => null,
            'attach_stacktrace' => false,
            'environment' => $_SERVER['SENTRY_ENVIRONMENT'] ?? null,
            'logger' => null,
            'spotlight' => $_SERVER['SENTRY_SPOTLIGHT'] ?? null,
            'release' => $_SERVER['SENTRY_RELEASE'] ?? $_SERVER['AWS_LAMBDA_FUNCTION_VERSION'] ?? null,
            'dsn' => $_SERVER['SENTRY_DSN'] ?? null,
            'org_id' => null,
            'server_name' => gethostname(),
            'ignore_exceptions' => [],
            'ignore_spans' => [],
            'ignore_transactions' => [],
            'trace_ignore_status_codes' => [301, [305, 399], [401, 404]],
            'before_send' => static function (Event $event): Event {
                return $event;
            },
            'before_send_transaction' => static function (Event $transaction): Event {
                return $transaction;
            },
            'before_send_check_in' => static function (Event $checkIn): Event {
                return $checkIn;
            },
            'before_send_span' => null,
            'before_send_log' => static function (Log $log): Log {
                return $log;
            },
            'before_send_metric' => static function (Metric $metric): Metric {
                return $metric;
            },
            'trace_propagation_targets' => null,
            'strict_trace_continuation' => false,
            'tags' => [],
            'error_types' => null,
            'max_breadcrumbs' => self::DEFAULT_MAX_BREADCRUMBS,
            'before_breadcrumb' => static function (Breadcrumb $breadcrumb): Breadcrumb {
                return $breadcrumb;
            },
            'in_app_exclude' => [],
            'in_app_include' => [],
            'send_client_reports' => false,
            'max_value_length' => null,
            'max_breadth' => null,
            'transport' => null,
            'http_client' => null,
            'http_proxy' => null,
            'http_proxy_authentication' => null,
            'http_connect_timeout' => self::DEFAULT_HTTP_CONNECT_TIMEOUT,
            'http_timeout' => self::DEFAULT_HTTP_TIMEOUT,
            'http_ssl_verify_peer' => true,
            'http_ssl_native_ca' => false,
            'http_compression' => true,
            'http_enable_curl_share_handle' => true,
            'capture_silenced_errors' => false,
            'max_request_body_size' => 'medium',
            'class_serializers' => [],
            'data_collection' => [],
        ]);
    }

    /**
     * Normalizes the given path as an absolute path.
     *
     * @param string $value The path
     */
    private function normalizeAbsolutePath(string $value): string
    {
        $path = @realpath($value);

        if ($path === false) {
            $path = $value;
        }

        return $path;
    }

    /**
     * @param bool|string|null $booleanOrUrl
     *
     * @return bool|string
     */
    private function normalizeBooleanOrUrl($booleanOrUrl)
    {
        if (empty($booleanOrUrl)) {
            return false;
        }

        if (filter_var($booleanOrUrl, \FILTER_VALIDATE_URL)) {
            return $this->normalizeSpotlightUrl((string) $booleanOrUrl);
        }

        return filter_var($booleanOrUrl, \FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Adds `/stream` to a URL that is only the address of the Spotlight server, any other URL is used as it is.
     */
    private function normalizeSpotlightUrl(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false || isset($parts['query']) || isset($parts['fragment'])) {
            return $url;
        }

        if (\in_array($parts['path'] ?? '', ['', '/'], true)) {
            return rtrim($url, '/') . '/stream';
        }

        return $url;
    }

    /**
     * @param array<string, mixed>|DataCollectionOptions $value
     */
    private function normalizeDataCollectionOption($value): DataCollectionOptions
    {
        if ($value instanceof DataCollectionOptions) {
            return $value;
        }

        return new DataCollectionOptions($value, $this->getLoggerOrNullLogger());
    }

    /**
     * Normalizes the DSN option by parsing the host, public and secret keys and
     * an optional path.
     *
     * @param string|bool|Dsn|null $value The actual value of the option to normalize
     */
    private function normalizeDsnOption($value): ?Dsn
    {
        if ($value === null || \is_bool($value)) {
            return null;
        }

        if ($value instanceof Dsn) {
            return $value;
        }

        switch (strtolower($value)) {
            case '':
            case 'false':
            case '(false)':
            case 'empty':
            case '(empty)':
            case 'null':
            case '(null)':
                return null;
        }

        return Dsn::createFromString($value);
    }

    /**
     * Validates the DSN option ensuring that all required pieces are set and
     * that the URL is valid.
     *
     * @param string|bool|Dsn|null $dsn The value of the option
     */
    private function validateDsnOption($dsn): bool
    {
        if ($dsn === null || $dsn instanceof Dsn) {
            return true;
        }

        if (\is_bool($dsn)) {
            return $dsn === false;
        }

        switch (strtolower($dsn)) {
            case '':
            case 'false':
            case '(false)':
            case 'empty':
            case '(empty)':
            case 'null':
            case '(null)':
                return true;
        }

        try {
            Dsn::createFromString($dsn);

            return true;
        } catch (\InvalidArgumentException $exception) {
            return false;
        }
    }

    /**
     * Validates if the value of the max_breadcrumbs option is valid.
     *
     * @param int $value The value to validate
     */
    private function validateMaxBreadcrumbsOptions(int $value): bool
    {
        return $value >= 0;
    }

    /**
     * Validates that the values passed to the `class_serializers` option are valid.
     *
     * @param mixed[] $serializers The value to validate
     */
    private function validateClassSerializersOption(array $serializers): bool
    {
        foreach (array_keys($serializers) as $class) {
            if (!\is_string($class) || !\is_callable($serializers[$class])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validates that the value passed to the "ignore_spans" option is a list of
     * span name patterns or rule arrays with "name" and/or "attributes".
     *
     * @param mixed[] $rules The value to validate
     */
    private function validateIgnoreSpansOption(array $rules): bool
    {
        foreach (array_keys($rules) as $key) {
            if (!\is_int($key) || !self::isValidIgnoreSpanRule($rules[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks whether the given value is a valid entry for the "ignore_spans" option.
     *
     * @param mixed $rule The value to check
     */
    private static function isValidIgnoreSpanRule($rule): bool
    {
        if (\is_string($rule)) {
            return true;
        }

        if (!\is_array($rule) || empty($rule)) {
            return false;
        }

        foreach (array_keys($rule) as $key) {
            if ($key !== 'name' && $key !== 'attributes') {
                return false;
            }
        }

        if (\array_key_exists('name', $rule) && !\is_string($rule['name'])) {
            return false;
        }

        if (\array_key_exists('attributes', $rule)) {
            if (!\is_array($rule['attributes']) || empty($rule['attributes'])) {
                return false;
            }

            foreach (array_keys($rule['attributes']) as $attributeKey) {
                if (!\is_string($attributeKey)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Validates that the value passed to the "trace_ignore_status_codes" option
     * is a list of status codes or inclusive `[min, max]` ranges.
     *
     * @param mixed[] $statusCodes The value to validate
     */
    private function validateTraceIgnoreStatusCodesOption(array $statusCodes): bool
    {
        foreach (array_keys($statusCodes) as $key) {
            if (\is_int($statusCodes[$key])) {
                continue;
            }

            if (!self::isStatusCodeRange($statusCodes[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks whether the given value is an inclusive `[min, max]` range of status codes.
     *
     * @param mixed $range The value to check
     */
    private static function isStatusCodeRange($range): bool
    {
        return \is_array($range)
            && array_keys($range) === [0, 1]
            && \is_int($range[0])
            && \is_int($range[1])
            && $range[0] <= $range[1];
    }

    /**
     * Validates that the value passed to the "max_value_length" option is valid.
     *
     * @param int|null $maxValueLength The value to validate
     */
    private function validateMaxValueLengthOption(?int $maxValueLength): bool
    {
        return $maxValueLength === null || $maxValueLength > 0;
    }

    /**
     * Validates that the value passed to the "max_breadth" option is valid.
     *
     * @param int|null $maxBreadth The value to validate
     */
    private function validateMaxBreadthOption(?int $maxBreadth): bool
    {
        return $maxBreadth === null || $maxBreadth > 0;
    }

    /**
     * Validates that the value passed to the "log_flush_threshold" option is valid.
     *
     * @param int|null $logFlushThreshold The value to validate
     */
    private function validateLogFlushThresholdOption(?int $logFlushThreshold): bool
    {
        return $logFlushThreshold === null || $logFlushThreshold > 0;
    }

    /**
     * Validates that the value passed to the "metric_flush_threshold" option is valid.
     *
     * @param int|null $metricFlushThreshold The value to validate
     */
    private function validateMetricFlushThresholdOption(?int $metricFlushThreshold): bool
    {
        return $metricFlushThreshold === null || $metricFlushThreshold > 0;
    }

    /**
     * Validates that the value passed to the "span_flush_threshold" option is valid.
     *
     * @param int $spanFlushThreshold The value to validate
     */
    private function validateSpanFlushThresholdOption(int $spanFlushThreshold): bool
    {
        return $spanFlushThreshold > 0;
    }

    /**
     * Merges the passed options with the current options and resolves them.
     * The result is stored back onto the class field.
     *
     * @param array<string, mixed> $override
     *
     * @return $this
     *
     * @internal
     */
    public function updateOptions(array $override = []): self
    {
        $resolved = $this->resolver->resolveOnly(
            $override,
            $this->options,
            $this->getLoggerOrNullLogger($override)
        );

        $this->options = array_merge($this->options, $resolved);

        if (\array_key_exists('ignore_spans', $resolved)) {
            $this->ignoreSpansFilter = null;
        }

        return $this;
    }

    /**
     * Logs a warning for each option that has no effect in the selected `trace_lifecycle` mode.
     *
     * @internal
     */
    public function warnAboutIncompatibleOptions(): void
    {
        $traceLifecycle = $this->getTraceLifecycle();
        $defaults = $this->resolver->resolve();

        foreach (self::INCOMPATIBLE_OPTIONS[$traceLifecycle] as $option => $hint) {
            // An empty list turns the option off, so there is nothing to warn about
            if ($this->options[$option] === $defaults[$option] || $this->options[$option] === []) {
                continue;
            }

            $this->getLoggerOrNullLogger()->warning(\sprintf('The "%s" option has no effect when "trace_lifecycle" is set to "%s". %s', $option, $traceLifecycle, $hint));
        }
    }
}
