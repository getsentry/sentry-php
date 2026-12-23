<?php

declare(strict_types=1);

namespace Sentry\Transport;

use Psr\Log\LoggerInterface;
use Sentry\ClientReport\ClientReportAggregator;
use Sentry\ClientReport\Reason;
use Sentry\Event;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\HttpClient\Request;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Serializer\PayloadSerializerInterface;
use Sentry\Spotlight\SpotlightClient;

/**
 * @internal
 */
class HttpTransport implements TransportInterface
{
    /**
     * How long to skip Spotlight after a failure, so that a server that hangs doesn't hold up every event.
     */
    private const SPOTLIGHT_RETRY_DELAY_SECONDS = 2;

    /**
     * @var Options
     */
    private $options;

    /**
     * @var HttpClientInterface The HTTP client
     */
    private $httpClient;

    /**
     * @var PayloadSerializerInterface The event serializer
     */
    private $payloadSerializer;

    /**
     * @var LoggerInterface A PSR-3 logger
     */
    private $logger;

    /**
     * @var RateLimiter The rate limiter
     */
    private $rateLimiter;

    /**
     * @var float|null When Spotlight can be tried again, or null if the last request to it worked
     */
    private $spotlightRetryAt;

    /**
     * @param Options                    $options           The options
     * @param HttpClientInterface        $httpClient        The HTTP client
     * @param PayloadSerializerInterface $payloadSerializer The event serializer
     */
    public function __construct(
        Options $options,
        HttpClientInterface $httpClient,
        PayloadSerializerInterface $payloadSerializer
    ) {
        $this->options = $options;
        $this->httpClient = $httpClient;
        $this->payloadSerializer = $payloadSerializer;
        $this->logger = $options->getLoggerOrNullLogger();
        $this->rateLimiter = new RateLimiter($this->logger);
    }

    /**
     * {@inheritdoc}
     */
    public function send(Event $event): Result
    {
        $this->sendToSpotlight($event);

        $eventDescription = \sprintf(
            '%s%s [%s]',
            $event->getLevel() !== null ? $event->getLevel() . ' ' : '',
            (string) $event->getType(),
            (string) $event->getId()
        );

        $dsn = $this->options->getDsn();
        if ($dsn === null) {
            $this->logger->info(\sprintf('Skipping %s, because no DSN is set.', $eventDescription), ['event' => $event]);

            return new Result(ResultStatus::skipped(), $event);
        }

        $targetDescription = \sprintf(
            '%s [project:%s]',
            $dsn->getHost(),
            $dsn->getProjectId()
        );

        $this->logger->info(\sprintf('Sending %s to %s.', $eventDescription, $targetDescription), ['event' => $event]);

        $eventType = $event->getType();
        if ($eventType->requiresRateLimiting()) {
            if ($this->rateLimiter->isRateLimited((string) $eventType)) {
                $this->logger->warning(
                    \sprintf('Rate limit exceeded for sending requests of type "%s".', (string) $eventType),
                    ['event' => $event]
                );

                ClientReportAggregator::getInstance()->addEvent($event, Reason::ratelimitBackoff());

                return new Result(ResultStatus::rateLimit());
            }

            // Since profiles are attached to transaction we have to check separately if they are rate limited.
            // We can do this after transactions have been checked because if transactions are rate limited,
            // so are profiles but not the other way around.
            if ($event->getSdkMetadata('profile') !== null) {
                if ($this->rateLimiter->isRateLimited(RateLimiter::DATA_CATEGORY_PROFILE)) {
                    // Just remove profiling data so the normal transaction can be sent.
                    $event->setSdkMetadata('profile', null);
                    ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::ratelimitBackoff(), 1);
                    $this->logger->warning(
                        'Rate limit exceeded for sending requests of type "profile". The profile has been dropped.',
                        ['event' => $event]
                    );
                }
            }

            // Attachments are rate limited independently of the event they belong to,
            // so only the attachments are dropped and the event is still sent.
            if ($event->getAttachments() !== [] && $this->rateLimiter->isRateLimited(RateLimiter::DATA_CATEGORY_ATTACHMENT)) {
                $event->setAttachments([]);
                $this->logger->warning(
                    'Rate limit exceeded for sending requests of type "attachment". The attachments have been dropped.',
                    ['event' => $event]
                );
            }
        }

        try {
            $payload = $this->payloadSerializer->serialize($event);
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $this->logger->error(
                \sprintf('Failed to serialize %s. Reason: "%s".', $eventDescription, $exception->getMessage()),
                ['exception' => $exception, 'event' => $event]
            );

            ClientReportAggregator::getInstance()->addEvent($event, Reason::internalSdkError());

            return new Result(ResultStatus::failed());
        }

        $request = new Request();
        $request->setStringBody($payload);

        try {
            $response = $this->httpClient->sendRequest($request, $this->options);
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $this->logger->error(
                \sprintf('Failed to send %s to %s. Reason: "%s".', $eventDescription, $targetDescription, $exception->getMessage()),
                ['exception' => $exception, 'event' => $event]
            );

            // No response was received, so this is recorded like a failed connection
            ClientReportAggregator::getInstance()->addEvent($event, Reason::networkError());

            return new Result(ResultStatus::failed());
        }

        // Sentry replies to rate limited requests with an error body, so the rate limits
        // must be recorded before bailing out on error responses.
        $this->rateLimiter->handleResponse($response);

        // Sentry already records the outcome of rate limited requests, so a 429 isn't counted again
        if ($response->getStatusCode() >= 400 && $response->getStatusCode() !== 429) {
            ClientReportAggregator::getInstance()->addEvent($event, Reason::sendError());
        }

        if ($response->hasError()) {
            // A status code of 0 means that no response was received, e.g. the connection failed
            if ($response->getStatusCode() === 0) {
                ClientReportAggregator::getInstance()->addEvent($event, Reason::networkError());
            }

            $this->logger->error(
                \sprintf('Failed to send %s to %s. Reason: "%s".', $eventDescription, $targetDescription, $response->getError()),
                ['event' => $event]
            );

            return new Result(ResultStatus::unknown());
        }

        $resultStatus = ResultStatus::createFromHttpStatusCode($response->getStatusCode());

        $this->logger->info(
            \sprintf('Sent %s to %s. Result: "%s" (status: %s).', $eventDescription, $targetDescription, strtolower((string) $resultStatus), $response->getStatusCode()),
            ['response' => $response, 'event' => $event]
        );

        return new Result($resultStatus, $event);
    }

    /**
     * {@inheritdoc}
     */
    public function close(?int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }

    /**
     * @internal
     */
    public function getHttpClient(): HttpClientInterface
    {
        return $this->httpClient;
    }

    /**
     * Sends the event to Spotlight, if it's enabled, and never to Sentry.
     *
     * @internal
     */
    public function sendToSpotlight(Event $event): void
    {
        if (!$this->options->isSpotlightEnabled()) {
            return;
        }

        if ($this->spotlightRetryAt !== null && microtime(true) < $this->spotlightRetryAt) {
            return;
        }

        $eventDescription = \sprintf(
            '%s%s [%s]',
            $event->getLevel() !== null ? $event->getLevel() . ' ' : '',
            (string) $event->getType(),
            (string) $event->getId()
        );

        $this->logger->info(\sprintf('Sending %s to Spotlight.', $eventDescription), ['event' => $event]);

        try {
            $request = new Request();
            $request->setStringBody($this->payloadSerializer->serialize($event));

            $spotLightResponse = SpotlightClient::sendRequest(
                $request,
                $this->options->getSpotlightUrl()
            );

            if ($spotLightResponse->hasError()) {
                $this->handleSpotlightFailure($spotLightResponse->getError());
            } else {
                $this->spotlightRetryAt = null;
            }
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $this->handleSpotlightFailure($exception->getMessage());
        }
    }

    private function handleSpotlightFailure(string $reason): void
    {
        $isFirstFailure = $this->spotlightRetryAt === null;
        $this->spotlightRetryAt = microtime(true) + self::SPOTLIGHT_RETRY_DELAY_SECONDS;

        if (!$isFirstFailure) {
            return;
        }

        $message = \sprintf('Failed to send the event to Spotlight. Reason: "%s".', $reason);

        if ($this->options->getLogger() !== null) {
            $this->logger->warning($message);
        } else {
            // Most apps don't set a logger, and without this they get no hint why Spotlight stays empty
            error_log("[Sentry] $message");
        }
    }
}
