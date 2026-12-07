<?php

declare(strict_types=1);

namespace Sentry\Transport;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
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
     * @param Options                    $options           The options
     * @param HttpClientInterface        $httpClient        The HTTP client
     * @param PayloadSerializerInterface $payloadSerializer The event serializer
     * @param LoggerInterface|null       $logger            An instance of a PSR-3 logger
     */
    public function __construct(
        Options $options,
        HttpClientInterface $httpClient,
        PayloadSerializerInterface $payloadSerializer,
        ?LoggerInterface $logger = null
    ) {
        $this->options = $options;
        $this->httpClient = $httpClient;
        $this->payloadSerializer = $payloadSerializer;
        $this->logger = $logger ?? new NullLogger();
        $this->rateLimiter = new RateLimiter($this->logger);
    }

    /**
     * {@inheritdoc}
     */
    public function send(Event $event): Result
    {
        $this->sendRequestToSpotlight($event);

        $eventDescription = \sprintf(
            '%s%s [%s]',
            $event->getLevel() !== null ? $event->getLevel() . ' ' : '',
            (string) $event->getType(),
            (string) $event->getId()
        );

        if ($this->options->getDsn() === null) {
            $this->logger->info(\sprintf('Skipping %s, because no DSN is set.', $eventDescription), ['event' => $event]);

            return new Result(ResultStatus::skipped(), $event);
        }

        $targetDescription = \sprintf(
            '%s [project:%s]',
            $this->options->getDsn()->getHost(),
            $this->options->getDsn()->getProjectId()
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

    private function sendRequestToSpotlight(Event $event): void
    {
        if (!$this->options->isSpotlightEnabled()) {
            return;
        }

        $eventDescription = \sprintf(
            '%s%s [%s]',
            $event->getLevel() !== null ? $event->getLevel() . ' ' : '',
            (string) $event->getType(),
            (string) $event->getId()
        );

        $this->logger->info(\sprintf('Sending %s to Spotlight.', $eventDescription), ['event' => $event]);

        $request = new Request();
        $request->setStringBody($this->payloadSerializer->serialize($event));

        try {
            $spotLightResponse = SpotlightClient::sendRequest(
                $request,
                $this->options->getSpotlightUrl() . '/stream'
            );

            if ($spotLightResponse->hasError()) {
                $this->logger->info(
                    \sprintf('Failed to send the event to Spotlight. Reason: "%s".', $spotLightResponse->getError()),
                    ['event' => $event]
                );
            }
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $this->logger->info(
                \sprintf('Failed to send the event to Spotlight. Reason: "%s".', $exception->getMessage()),
                ['exception' => $exception, 'event' => $event]
            );
        }
    }
}
