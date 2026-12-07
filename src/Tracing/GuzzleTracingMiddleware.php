<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Sentry\Breadcrumb;
use Sentry\DataCollection\DataCollectionPolicy;
use Sentry\DataCollection\HttpMessageType;
use Sentry\DataCollection\HttpSpanDataCollector;
use Sentry\DataCollection\HttpUrlCollector;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\State\HubInterface;

use function Sentry\getBaggage;
use function Sentry\getTraceparent;

/**
 * This handler traces each outgoing HTTP request by recording performance data.
 */
final class GuzzleTracingMiddleware
{
    public static function trace(?HubInterface $hub = null): \Closure
    {
        return static function (callable $handler) use ($hub): \Closure {
            return static function (RequestInterface $request, array $options) use ($hub, $handler) {
                $hub = $hub ?? SentrySdk::getCurrentHub();
                $client = $hub->getClient();
                $parentSpan = $hub->getSpan();
                $requestUri = $request->getUri();

                $partialUri = Uri::fromParts([
                    'scheme' => $requestUri->getScheme(),
                    'host' => $requestUri->getHost(),
                    'port' => $requestUri->getPort(),
                    'path' => $requestUri->getPath(),
                ]);

                $sdkOptions = $client !== null ? $client->getOptions() : null;
                $policy = DataCollectionPolicy::fromOptions($sdkOptions);
                $spanAndBreadcrumbData = [
                    'http.request.method' => $request->getMethod(),
                    'http.request.body.size' => $request->getBody()->getSize(),
                ];

                $queryString = HttpUrlCollector::collectQueryString($policy, $requestUri->getQuery());
                if ($queryString !== null) {
                    $spanAndBreadcrumbData['http.query'] = $queryString;
                }

                if ($requestUri->getFragment() !== '') {
                    $spanAndBreadcrumbData['http.fragment'] = $requestUri->getFragment();
                }

                $fullUrl = HttpUrlCollector::collect($policy, HttpMessageType::outgoingRequest(), $requestUri);
                if ($fullUrl !== null) {
                    $spanAndBreadcrumbData['url.full'] = $fullUrl;
                }

                $breadcrumbUrl = $fullUrl ?? (string) $partialUri;
                $childSpan = null;

                if ($parentSpan !== null && $parentSpan->getSampled()) {
                    $spanData = array_merge($spanAndBreadcrumbData, HttpSpanDataCollector::collectPsr7Request($policy, HttpMessageType::outgoingRequest(), $request));

                    $spanContext = new SpanContext();
                    $spanContext->setOp('http.client');
                    $spanContext->setData($spanData);
                    $spanContext->setOrigin('auto.http.guzzle');
                    $spanContext->setDescription($request->getMethod() . ' ' . (string) $partialUri);

                    $childSpan = $parentSpan->startChild($spanContext);

                    $hub->setSpan($childSpan);
                }

                if (self::shouldAttachTracingHeaders($sdkOptions, $request)) {
                    $traceParent = getTraceparent($hub);
                    if ($traceParent !== '') {
                        $request = $request->withHeader('sentry-trace', $traceParent);
                    }

                    $baggage = getBaggage($hub);
                    if ($baggage !== '') {
                        $request = $request->withHeader('baggage', self::mergeBaggage($request->getHeaderLine('baggage'), $baggage));
                    }
                }

                $handlerPromiseCallback = static function ($responseOrException) use ($hub, $spanAndBreadcrumbData, $childSpan, $breadcrumbUrl, $policy) {
                    if ($childSpan !== null) {
                        // We finish the span (which means setting the span end timestamp) first to ensure the measured time
                        // the span spans is as close to only the HTTP request time and do the data collection afterwards
                        $childSpan->finish();
                    }

                    $response = null;

                    if ($responseOrException instanceof ResponseInterface) {
                        $response = $responseOrException;
                    } elseif ($responseOrException instanceof GuzzleRequestException && method_exists($responseOrException, 'getResponse')) {
                        /** @var ResponseInterface|null $response */
                        $response = $responseOrException->getResponse();
                    }

                    $breadcrumbLevel = Breadcrumb::LEVEL_INFO;

                    if ($response instanceof ResponseInterface) {
                        $statusCode = $response->getStatusCode();
                        $spanAndBreadcrumbData['http.response.body.size'] = $response->getBody()->getSize();
                        $spanAndBreadcrumbData['http.response.status_code'] = $statusCode;

                        if ($statusCode >= 400 && $statusCode < 500) {
                            $breadcrumbLevel = Breadcrumb::LEVEL_WARNING;
                        } elseif ($statusCode >= 500) {
                            $breadcrumbLevel = Breadcrumb::LEVEL_ERROR;
                        }
                    }

                    if ($childSpan !== null) {
                        if ($response instanceof ResponseInterface) {
                            $spanData = array_merge($spanAndBreadcrumbData, HttpSpanDataCollector::collectPsr7Response($policy, HttpMessageType::incomingResponse(), $response));

                            $childSpan->setStatus(SpanStatus::createFromHttpStatusCode($response->getStatusCode()));
                            $childSpan->setData(array_merge($spanData, $childSpan->getData()));
                        } else {
                            $childSpan->setStatus(SpanStatus::internalError());
                        }
                    }

                    $hub->addBreadcrumb(new Breadcrumb(
                        $breadcrumbLevel,
                        Breadcrumb::TYPE_HTTP,
                        'http',
                        null,
                        array_merge([
                            'url' => $breadcrumbUrl,
                        ], $spanAndBreadcrumbData)
                    ));

                    if ($responseOrException instanceof \Throwable) {
                        throw $responseOrException;
                    }

                    return $responseOrException;
                };

                try {
                    /** @var PromiseInterface $promise */
                    $promise = $handler($request, $options);
                } finally {
                    // The span is the current span only while the next handlers run, so that their spans
                    // are its children. The promise can resolve after other requests started (e.g.
                    // concurrent requests): those must not become children of this span
                    if ($childSpan !== null) {
                        $hub->setSpan($parentSpan);
                    }
                }

                return $promise->then(
                    $handlerPromiseCallback,
                    static function ($reason) use ($handlerPromiseCallback): PromiseInterface {
                        // A rejection reason does not have to be a throwable. Returning it from this callback
                        // would fulfill the promise, so it is rejected again with the same reason.
                        return Create::rejectionFor($handlerPromiseCallback($reason));
                    }
                );
            };
        };
    }

    private static function shouldAttachTracingHeaders(?Options $options, RequestInterface $request): bool
    {
        if ($options === null) {
            return false;
        }

        $tracePropagationTargets = $options->getTracePropagationTargets();

        // Check if the request destination is allow listed in the trace_propagation_targets option.
        return $tracePropagationTargets === null
               || \in_array($request->getUri()->getHost(), $tracePropagationTargets);
    }

    /**
     * Keeps the baggage members of other vendors that are already set on the request
     * and replaces only the Sentry ones.
     */
    private static function mergeBaggage(string $existingBaggage, string $sentryBaggage): string
    {
        $members = [];

        foreach (explode(',', $existingBaggage) as $member) {
            $member = trim($member);

            if ($member !== '' && strncmp($member, 'sentry-', 7) !== 0) {
                $members[] = $member;
            }
        }

        $members[] = $sentryBaggage;

        return implode(',', $members);
    }
}
