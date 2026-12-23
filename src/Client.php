<?php

declare(strict_types=1);

namespace Sentry;

use Psr\Log\LoggerInterface;
use Sentry\ClientReport\ClientReportAggregator;
use Sentry\ClientReport\Reason;
use Sentry\Integration\IntegrationInterface;
use Sentry\Integration\IntegrationRegistry;
use Sentry\Serializer\RepresentationSerializer;
use Sentry\Serializer\RepresentationSerializerInterface;
use Sentry\State\IsolationScope;
use Sentry\Transport\DataCategory;
use Sentry\Transport\HttpTransport;
use Sentry\Transport\Result;
use Sentry\Transport\TransportInterface;
use Sentry\Util\Random;

/**
 * Default implementation of the {@see ClientInterface} interface.
 */
class Client implements ClientInterface
{
    /**
     * The version of the protocol to communicate with the Sentry server.
     */
    public const PROTOCOL_VERSION = '7';

    /**
     * The identifier of the SDK.
     */
    public const SDK_IDENTIFIER = 'sentry.php';

    /**
     * The version of the SDK.
     */
    public const SDK_VERSION = '5.0.0';

    /**
     * Regex pattern to detect if a string is a regex pattern (starts and ends with / optionally followed by flags).
     * Supported flags: i (case-insensitive), m (multiline), s (dotall), u (unicode).
     */
    private const REGEX_PATTERN_DETECTION = '/^\/.*\/[imsu]*$/';

    /**
     * @var Options The client options
     */
    private $options;

    /**
     * @var TransportInterface The transport
     */
    private $transport;

    /**
     * @var array<string, IntegrationInterface> The stack of integrations
     *
     * @phpstan-var array<class-string<IntegrationInterface>, IntegrationInterface>
     */
    private $integrations;

    /**
     * @var StacktraceBuilder
     */
    private $stacktraceBuilder;

    /**
     * @var string The Sentry SDK identifier
     */
    private $sdkIdentifier;

    /**
     * @var string The SDK version of the Client
     */
    private $sdkVersion;

    /**
     * Constructor.
     *
     * @param Options                                $options                  The client configuration
     * @param TransportInterface                     $transport                The transport
     * @param string|null                            $sdkIdentifier            The Sentry SDK identifier
     * @param string|null                            $sdkVersion               The Sentry SDK version
     * @param RepresentationSerializerInterface|null $representationSerializer The serializer for function arguments
     */
    public function __construct(
        Options $options,
        TransportInterface $transport,
        ?string $sdkIdentifier = null,
        ?string $sdkVersion = null,
        ?RepresentationSerializerInterface $representationSerializer = null
    ) {
        $this->options = $options;
        $this->transport = $transport;
        $this->sdkIdentifier = $sdkIdentifier ?? self::SDK_IDENTIFIER;
        $this->sdkVersion = $sdkVersion ?? self::SDK_VERSION;
        $this->stacktraceBuilder = new StacktraceBuilder($options, $representationSerializer ?? new RepresentationSerializer($this->options));

        $this->integrations = IntegrationRegistry::getInstance()->setupIntegrations($options, $this->getLogger());
    }

    /**
     * {@inheritdoc}
     */
    public function getOptions(): Options
    {
        return $this->options;
    }

    /**
     * {@inheritdoc}
     */
    public function getCspReportUrl(): ?string
    {
        $dsn = $this->options->getDsn();

        if ($dsn === null) {
            return null;
        }

        $endpoint = $dsn->getCspReportEndpointUrl();
        $query = array_filter([
            'sentry_release' => $this->options->getRelease(),
            'sentry_environment' => $this->options->getEnvironment(),
        ]);

        if (!empty($query)) {
            $endpoint .= '&' . http_build_query($query, '', '&');
        }

        return $endpoint;
    }

    /**
     * {@inheritdoc}
     */
    public function captureMessage(string $message, ?Severity $level = null, ?IsolationScope $scope = null, ?EventHint $hint = null): ?EventId
    {
        $event = Event::createEvent();
        $event->setMessage($message);
        $event->setLevel($level);

        return $this->captureEvent($event, $hint, $scope);
    }

    /**
     * {@inheritdoc}
     */
    public function captureException(\Throwable $exception, ?IsolationScope $scope = null, ?EventHint $hint = null): ?EventId
    {
        $className = \get_class($exception);
        if ($this->shouldIgnoreException($className)) {
            $this->getLogger()->info(
                'The exception will be discarded because it matches an entry in "ignore_exceptions".',
                ['className' => $className]
            );

            ClientReportAggregator::getInstance()->add(DataCategory::error(), Reason::eventProcessor(), 1, $this);

            return null; // short circuit to avoid unnecessary processing
        }

        $hint = $hint ?? new EventHint();

        if ($hint->exception === null) {
            $hint->exception = $exception;
        }

        return $this->captureEvent(Event::createEvent(), $hint, $scope);
    }

    /**
     * {@inheritdoc}
     */
    public function captureEvent(Event $event, ?EventHint $hint = null, ?IsolationScope $scope = null): ?EventId
    {
        // Client reports don't need to be augmented in the prepareEvent pipeline.
        if ($event->getType() !== EventType::clientReport()) {
            $event = $this->prepareEvent($event, $hint, $scope);
        }

        if ($event === null) {
            return null;
        }

        try {
            $result = $this->transport->send($event);
            $event = $result->getEvent();

            if ($event !== null) {
                return $event->getId();
            }
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $this->getLogger()->error(
                \sprintf('Failed to send the event to Sentry. Reason: "%s".', $exception->getMessage()),
                ['exception' => $exception, 'event' => $event]
            );
        }

        return null;
    }

    /**
     * Sends an event that sampling dropped to Spotlight, and never to Sentry. The event
     * already counts as lost, so nothing that happens here is recorded in client reports.
     *
     * @internal
     */
    public function captureUnsampledEvent(Event $event, ?EventHint $hint = null, ?IsolationScope $scope = null): void
    {
        $transport = $this->transport;

        if (!$this->options->isSpotlightEnabled() || !$transport instanceof HttpTransport) {
            return;
        }

        $event = $this->prepareEvent($event, $hint, $scope, false);

        if ($event !== null) {
            $transport->sendToSpotlight($event);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function captureLastError(?IsolationScope $scope = null, ?EventHint $hint = null): ?EventId
    {
        $error = error_get_last();

        if ($error === null || !isset($error['message'][0])) {
            return null;
        }

        $exception = new \ErrorException(@$error['message'], 0, @$error['type'], @$error['file'], @$error['line']);

        return $this->captureException($exception, $scope, $hint);
    }

    /**
     * {@inheritdoc}
     *
     * @phpstan-template T of IntegrationInterface
     *
     * @phpstan-param class-string<T> $className
     *
     * @phpstan-return T|null
     */
    public function getIntegration(string $className): ?IntegrationInterface
    {
        /** @phpstan-var T|null */
        return $this->integrations[$className] ?? null;
    }

    /**
     * {@inheritdoc}
     */
    public function flush(?int $timeout = null): Result
    {
        return $this->transport->close($timeout);
    }

    /**
     * {@inheritdoc}
     */
    public function getStacktraceBuilder(): StacktraceBuilder
    {
        return $this->stacktraceBuilder;
    }

    /**
     * @internal
     */
    public function getLogger(): LoggerInterface
    {
        return $this->options->getLoggerOrNullLogger();
    }

    /**
     * @internal
     */
    public function getTransport(): TransportInterface
    {
        return $this->transport;
    }

    public function getSdkIdentifier(): string
    {
        return $this->sdkIdentifier;
    }

    public function getSdkVersion(): string
    {
        return $this->sdkVersion;
    }

    /**
     * Assembles an event and prepares it to be sent of to Sentry.
     *
     * @param Event               $event     The payload that will be converted to an Event
     * @param EventHint|null      $hint      May contain additional information about the event
     * @param IsolationScope|null $scope     Optional scope which enriches the Event
     * @param bool                $isSampled False if sampling already dropped the event
     *
     * @return Event|null The prepared event object or null if it must be discarded
     */
    private function prepareEvent(Event $event, ?EventHint $hint = null, ?IsolationScope $scope = null, bool $isSampled = true): ?Event
    {
        if ($isSampled && EventType::event() === $event->getType() && !$this->isSampled($this->options->getSampleRate())) {
            $this->getLogger()->info(\sprintf('The %s will be discarded because it has been sampled.', $this->getEventDescription($event)), ['event' => $event]);

            ClientReportAggregator::getInstance()->addEvent($event, Reason::sampleRate(), $this);
            $this->captureUnsampledEvent($event, $hint, $scope);

            return null;
        }

        if ($hint !== null) {
            if ($hint->exception !== null && empty($event->getExceptions())) {
                $this->addThrowableToEvent($event, $hint->exception, $hint);
            }

            if ($hint->stacktrace !== null && $event->getStacktrace() === null) {
                $event->setStacktrace($hint->stacktrace);
            }
        }

        $this->addMissingStacktraceToEvent($event);

        $event->setSdkIdentifier($this->sdkIdentifier);
        $event->setSdkVersion($this->sdkVersion);

        $event->setTags(array_replace($this->options->getTags(), $event->getTags()));

        if ($event->getServerName() === null) {
            $event->setServerName($this->options->getServerName());
        }

        if ($event->getRelease() === null) {
            $event->setRelease($this->options->getRelease());
        }

        if ($event->getEnvironment() === null) {
            $event->setEnvironment($this->options->getEnvironment() ?? Event::DEFAULT_ENVIRONMENT);
        }

        $eventDescription = $this->getEventDescription($event);

        $beforeIgnoreOptions = $event;
        $event = $this->applyIgnoreOptions($event, $eventDescription);

        if ($event === null) {
            if ($isSampled) {
                ClientReportAggregator::getInstance()->addEvent($beforeIgnoreOptions, Reason::eventProcessor(), $this);
            }

            return null;
        }

        $beforeEventProcessors = $event;
        $spanCountBeforeEventProcessors = \count($event->getSpans());
        $globalScope = SentrySdk::getGlobalScope();
        $scope = $scope ?? SentrySdk::getIsolationScope();
        $event = $globalScope->merge($scope)->applyToEvent($event, $hint, $this->options);

        if ($event === null) {
            $this->getLogger()->info(
                \sprintf('The %s will be discarded because one of the event processors returned "null".', $eventDescription),
                ['event' => $beforeEventProcessors]
            );

            if ($isSampled) {
                ClientReportAggregator::getInstance()->addEvent($beforeEventProcessors, Reason::eventProcessor(), $this);
            }

            return null;
        }

        if ($isSampled) {
            $this->recordRemovedSpans($spanCountBeforeEventProcessors, $event, Reason::eventProcessor());
        }

        $beforeSendCallback = $event;
        $spanCountBeforeSendCallback = \count($event->getSpans());
        $event = $this->applyBeforeSendCallback($event, $hint);

        if ($event === null) {
            $this->getLogger()->info(
                \sprintf(
                    'The %s will be discarded because the "%s" callback returned "null".',
                    $eventDescription,
                    $this->getBeforeSendCallbackName($beforeSendCallback)
                ),
                ['event' => $beforeSendCallback]
            );

            if ($isSampled) {
                ClientReportAggregator::getInstance()->addEvent($beforeSendCallback, Reason::beforeSend(), $this);
            }

            return null;
        }

        if ($isSampled) {
            $this->recordRemovedSpans($spanCountBeforeSendCallback, $event, Reason::beforeSend());
        }

        return $event;
    }

    private function recordRemovedSpans(int $spanCountBefore, Event $event, Reason $reason): void
    {
        $removedSpans = $spanCountBefore - \count($event->getSpans());

        if ($removedSpans > 0) {
            ClientReportAggregator::getInstance()->add(DataCategory::span(), $reason, $removedSpans, $this);
        }
    }

    private function getEventDescription(Event $event): string
    {
        $level = $event->getLevel();

        return \sprintf(
            '%s%s [%s]',
            $level !== null ? $level . ' ' : '',
            (string) $event->getType(),
            (string) $event->getId()
        );
    }

    /**
     * Checks if an exception should be ignored based on configured patterns.
     * Supports both class hierarchy matching and regex patterns.
     * Patterns starting and ending with '/' are treated as regex patterns.
     */
    private function shouldIgnoreException(string $className): bool
    {
        foreach ($this->options->getIgnoreExceptions() as $pattern) {
            // Check for regex pattern (starts with / and ends with / optionally followed by flags)
            if (preg_match(self::REGEX_PATTERN_DETECTION, $pattern)) {
                try {
                    if (preg_match($pattern, $className)) {
                        return true;
                    }
                } catch (\Throwable $e) {
                    // Invalid regex pattern, log and skip
                    $this->getLogger()->warning(
                        \sprintf('Invalid regex pattern in ignore_exceptions: "%s". Error: %s', $pattern, $e->getMessage())
                    );
                    continue;
                }
            } else {
                // Class hierarchy check
                if (is_a($className, $pattern, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Checks if a transaction should be ignored based on configured patterns.
     * Supports both exact string matching and regex patterns.
     * Patterns starting and ending with '/' are treated as regex patterns.
     */
    private function shouldIgnoreTransaction(string $transactionName): bool
    {
        foreach ($this->options->getIgnoreTransactions() as $pattern) {
            // Check for regex pattern (starts with / and ends with / optionally followed by flags)
            if (preg_match(self::REGEX_PATTERN_DETECTION, $pattern)) {
                try {
                    if (preg_match($pattern, $transactionName)) {
                        return true;
                    }
                } catch (\Throwable $e) {
                    // Invalid regex pattern, log and skip
                    $this->getLogger()->warning(
                        \sprintf('Invalid regex pattern in ignore_transactions: "%s". Error: %s', $pattern, $e->getMessage())
                    );
                    continue;
                }
            } else {
                // Exact string match
                if ($transactionName === $pattern) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Gets the HTTP status code of the response from the transaction data.
     */
    private function getTransactionHttpStatusCode(Event $event): ?int
    {
        $traceData = $event->getContexts()['trace']['data'] ?? null;
        $statusCode = \is_array($traceData) ? $traceData['http.response.status_code'] ?? null : null;

        if (\is_int($statusCode)) {
            return $statusCode;
        }

        return null;
    }

    /**
     * Checks if an HTTP status code matches one of the status codes or
     * inclusive ranges configured in the "trace_ignore_status_codes" option.
     */
    private function shouldIgnoreStatusCode(int $statusCode): bool
    {
        foreach ($this->options->getTraceIgnoreStatusCodes() as $ignoredStatusCode) {
            if (\is_int($ignoredStatusCode)) {
                if ($statusCode === $ignoredStatusCode) {
                    return true;
                }

                continue;
            }

            [$min, $max] = $ignoredStatusCode;

            if ($min <= $statusCode && $statusCode <= $max) {
                return true;
            }
        }

        return false;
    }

    private function applyIgnoreOptions(Event $event, string $eventDescription): ?Event
    {
        if ($event->getType() === EventType::event()) {
            $exceptions = $event->getExceptions();

            if (empty($exceptions)) {
                return $event;
            }

            foreach ($exceptions as $exception) {
                if ($this->shouldIgnoreException($exception->getType())) {
                    $this->getLogger()->info(
                        \sprintf('The %s will be discarded because it matches an entry in "ignore_exceptions".', $eventDescription),
                        ['event' => $event]
                    );

                    return null;
                }
            }
        }

        if ($event->getType() === EventType::transaction()) {
            $transactionName = $event->getTransaction();

            if ($transactionName !== null && $this->shouldIgnoreTransaction($transactionName)) {
                $this->getLogger()->info(
                    \sprintf('The %s will be discarded because it matches a entry in "ignore_transactions".', $eventDescription),
                    ['event' => $event]
                );

                return null;
            }

            $statusCode = $this->getTransactionHttpStatusCode($event);

            if ($statusCode !== null && $this->shouldIgnoreStatusCode($statusCode)) {
                $this->getLogger()->info(
                    \sprintf('The %s will be discarded because its HTTP status code %d matches an entry in "trace_ignore_status_codes".', $eventDescription, $statusCode),
                    ['event' => $event]
                );

                return null;
            }
        }

        return $event;
    }

    private function applyBeforeSendCallback(Event $event, ?EventHint $hint): ?Event
    {
        switch ($event->getType()) {
            case EventType::event():
                try {
                    return ($this->options->getBeforeSendCallback())($event, $hint);
                } catch (\Throwable $exception) {
                    if (SentrySdk::isCancellation($exception)) {
                        throw $exception;
                    }

                    $this->getLogger()->error(\sprintf('The "before_send" callback failed with exception: "%s".', $exception->getMessage()));

                    return null;
                }
            case EventType::transaction():
                try {
                    return ($this->options->getBeforeSendTransactionCallback())($event, $hint);
                } catch (\Throwable $exception) {
                    if (SentrySdk::isCancellation($exception)) {
                        throw $exception;
                    }

                    $this->getLogger()->error(\sprintf('The "before_send_transaction" callback failed with exception: "%s".', $exception->getMessage()));

                    return null;
                }
            case EventType::checkIn():
                try {
                    return ($this->options->getBeforeSendCheckInCallback())($event, $hint);
                } catch (\Throwable $exception) {
                    if (SentrySdk::isCancellation($exception)) {
                        throw $exception;
                    }

                    $this->getLogger()->error(\sprintf('The "before_send_check_in" callback failed with exception: "%s".', $exception->getMessage()));

                    return null;
                }
            default:
                return $event;
        }
    }

    private function getBeforeSendCallbackName(Event $event): string
    {
        switch ($event->getType()) {
            case EventType::transaction():
                return 'before_send_transaction';
            case EventType::checkIn():
                return 'before_send_check_in';
            default:
                return 'before_send';
        }
    }

    /**
     * Optionally adds a missing stacktrace to the Event if the client is configured to do so.
     *
     * @param Event $event The Event to add the missing stacktrace to
     */
    private function addMissingStacktraceToEvent(Event $event): void
    {
        if (!$this->options->shouldAttachStacktrace()) {
            return;
        }

        // Only error events carry a stacktrace, for any other type it would be discarded
        if ($event->getType() !== EventType::event()) {
            return;
        }

        // We should not add a stacktrace when the event already has one or contains exceptions
        if ($event->getStacktrace() !== null || !empty($event->getExceptions())) {
            return;
        }

        $event->setStacktrace($this->stacktraceBuilder->buildFromBacktrace(
            debug_backtrace(0),
            __FILE__,
            __LINE__ - 3
        ));
    }

    /**
     * Stores the given exception in the passed event.
     *
     * @param Event      $event     The event that will be enriched with the exception
     * @param \Throwable $exception The exception that will be processed and added to the event
     * @param EventHint  $hint      Contains additional information about the event
     */
    private function addThrowableToEvent(Event $event, \Throwable $exception, EventHint $hint): void
    {
        if ($event->getLevel() === null) {
            $event->setLevel($exception instanceof \ErrorException ? Severity::fromError($exception->getSeverity()) : Severity::error());
        }

        $exceptions = [];

        do {
            $exceptions[] = new ExceptionDataBag(
                $exception,
                $this->stacktraceBuilder->buildFromException($exception),
                $hint->mechanism ?? new ExceptionMechanism(ExceptionMechanism::TYPE_GENERIC, true, ['code' => $exception->getCode()])
            );
        } while ($exception = $exception->getPrevious());

        $event->setExceptions($exceptions);
    }

    private function isSampled(float $sampleRate): bool
    {
        if ($sampleRate <= 0.0) {
            return false;
        }

        if ($sampleRate >= 1.0) {
            return true;
        }

        return Random::float() < $sampleRate;
    }
}
