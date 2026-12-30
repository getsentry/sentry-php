<?php

declare(strict_types=1);

namespace Sentry\Integration;

use Psr\Http\Message\ServerRequestInterface;
use Sentry\Attributes\AttributeBag;
use Sentry\DataCollection\HttpBodyCollector;
use Sentry\DataCollection\HttpCookieCollector;
use Sentry\DataCollection\HttpHeaderCollector;
use Sentry\DataCollection\HttpMessageType;
use Sentry\DataCollection\HttpSpanDataCollector;
use Sentry\DataCollection\HttpUrlCollector;
use Sentry\Event;
use Sentry\EventType;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\UserDataBag;

/**
 * This integration collects information from the request and attaches them to
 * the event.
 *
 * @author Stefano Arlandini <sarlandini@alice.it>
 */
final class RequestIntegration implements IntegrationInterface
{
    /**
     * @var RequestFetcherInterface PSR-7 request fetcher
     */
    private $requestFetcher;

    /**
     * @param RequestFetcherInterface|null $requestFetcher PSR-7 request fetcher
     */
    public function __construct(?RequestFetcherInterface $requestFetcher = null)
    {
        $this->requestFetcher = $requestFetcher ?? new RequestFetcher();
    }

    /**
     * {@inheritdoc}
     */
    public function setupOnce(): void
    {
        SentrySdk::getGlobalScope()->addEventProcessor(function (Event $event): Event {
            $client = SentrySdk::getClient();
            $integration = $client->getIntegration(self::class);

            if ($integration === null) {
                return $event;
            }

            $this->processEvent($event, $client->getOptions());

            return $event;
        });
    }

    /**
     * Gets the attributes that are added to every streamed span.
     *
     * @internal
     */
    public function getSpanAttributes(Options $options): AttributeBag
    {
        $request = $this->tryFetchRequest($options);

        if ($request === null) {
            return new AttributeBag();
        }

        return AttributeBag::fromNonEmpty([
            'user_agent.original' => $request->getHeaderLine('User-Agent'),
            'user.ip_address' => self::getIpAddress($options, $request),
        ]);
    }

    /**
     * Gets the attributes that are only added to streamed service spans.
     *
     * @internal
     */
    public function getSegmentAttributes(Options $options): AttributeBag
    {
        $request = $this->tryFetchRequest($options);

        if ($request === null) {
            return new AttributeBag();
        }

        $uri = $request->getUri();
        $attributes = [
            'http.request.method' => $request->getMethod(),
            'url.full' => HttpUrlCollector::collect($options, $uri),
            'url.query' => HttpUrlCollector::collectQueryString($options, $uri->getQuery()),
            'client.address' => self::getIpAddress($options, $request),
        ];

        // Streamed spans need the headers as lists, HttpSpanDataCollector joins their values
        $headers = HttpHeaderCollector::collect($options, HttpMessageType::incomingRequest(), $request->getHeaders());
        foreach ($headers ?? [] as $name => $values) {
            if (implode('', $values) !== '') {
                $attributes['http.request.header.' . strtolower((string) $name)] = array_values($values);
            }
        }

        return AttributeBag::fromNonEmpty($attributes + HttpSpanDataCollector::collectServerRequest($options, $request));
    }

    /**
     * Fetches the request for a streamed span. Errors are logged, because they
     * would be thrown in the code that ends the span.
     */
    private function tryFetchRequest(Options $options): ?ServerRequestInterface
    {
        try {
            return $this->requestFetcher->fetchRequest();
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $options->getLoggerOrNullLogger()->error(
                \sprintf('Fetching the request for a streamed span failed with exception: "%s".', $exception->getMessage())
            );

            return null;
        }
    }

    private static function getIpAddress(Options $options, ServerRequestInterface $request): ?string
    {
        $serverParams = $request->getServerParams();

        if (!isset($serverParams['REMOTE_ADDR']) || !\is_string($serverParams['REMOTE_ADDR']) || !$options->getDataCollection()->shouldCollectUserInfo()) {
            return null;
        }

        return $serverParams['REMOTE_ADDR'];
    }

    private function processEvent(Event $event, Options $options): void
    {
        $request = $this->requestFetcher->fetchRequest();

        if ($request === null) {
            return;
        }

        $uri = $request->getUri();

        $requestData = [
            'url' => HttpUrlCollector::collect($options, $uri),
            'method' => $request->getMethod(),
        ];

        $queryString = HttpUrlCollector::collectQueryString($options, $uri->getQuery());
        if ($queryString !== null) {
            $requestData['query_string'] = $queryString;
        }

        $serverParams = $request->getServerParams();
        if (!empty($serverParams['REMOTE_ADDR']) && $options->getDataCollection()->shouldCollectUserInfo()) {
            /** @var string $ipAddress */
            $ipAddress = $serverParams['REMOTE_ADDR'];
            $this->addRequestUserInfo($event, $ipAddress, $requestData);
        }

        $cookies = HttpCookieCollector::collect($options, $request->getCookieParams());
        if ($cookies !== null) {
            $requestData['cookies'] = $cookies;
        }

        $headers = HttpHeaderCollector::collect($options, HttpMessageType::incomingRequest(), $request->getHeaders());
        if ($headers !== null) {
            $requestData['headers'] = $headers;
        }

        // Request bodies attached here are only relevant for error events, other events would
        // needlessly read the body only to be discarded later on
        if ($event->getType() === EventType::event() && !\array_key_exists('data', $event->getRequest())) {
            $requestBody = HttpBodyCollector::collectServerRequest($options, $request);
            if ($requestBody !== null) {
                $requestData['data'] = $requestBody;
            }
        }

        $event->setRequest($event->getRequest() + $requestData);
    }

    /**
     * @param array<string, mixed> $requestData
     */
    private function addRequestUserInfo(Event $event, string $ipAddress, array &$requestData): void
    {
        $user = $event->getUser();
        $requestData['env'] = ['REMOTE_ADDR' => $ipAddress];

        if ($user === null) {
            $user = UserDataBag::createFromUserIpAddress($ipAddress);
        } elseif ($user->getIpAddress() === null) {
            $user->setIpAddress($ipAddress);
        }

        $event->setUser($user);
    }
}
