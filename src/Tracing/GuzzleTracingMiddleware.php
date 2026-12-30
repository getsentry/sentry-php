<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Sentry\Attributes\AttributeBag;
use Sentry\Breadcrumb;
use Sentry\ClientInterface;
use Sentry\DataCollection\HttpMessageType;
use Sentry\DataCollection\HttpSpanDataCollector;
use Sentry\DataCollection\HttpUrlCollector;
use Sentry\NoOpClient;
use Sentry\SentrySdk;
use Sentry\State\BreadcrumbRecorder;
use Sentry\State\IsolationScope;

use function Sentry\getBaggage;
use function Sentry\getTraceparent;

/**
 * This handler traces each outgoing HTTP request by recording performance data.
 */
final class GuzzleTracingMiddleware
{
    public static function trace(?IsolationScope $scope = null): \Closure
    {
        return static function (callable $handler) use ($scope): \Closure {
            return static function (RequestInterface $request, array $options) use ($handler, $scope) {
                $scope = $scope ?? SentrySdk::getIsolationScope();
                $client = SentrySdk::getClient($scope);
                $sdkOptions = $client->getOptions();
                $parentSpan = $scope->getSpan();
                $parentStreamedSpan = $scope->getStreamedSpan();
                $requestUri = $request->getUri();

                $partialUri = Uri::fromParts([
                    'scheme' => $requestUri->getScheme(),
                    'host' => $requestUri->getHost(),
                    'port' => $requestUri->getPort(),
                    'path' => $requestUri->getPath(),
                ]);

                $requestBodySize = $request->getBody()->getSize();
                $spanAndBreadcrumbData = [
                    'http.request.method' => $request->getMethod(),
                    'http.request.body.size' => $requestBodySize,
                ];

                $queryString = HttpUrlCollector::collectQueryString($sdkOptions, $requestUri->getQuery());
                if ($queryString !== null) {
                    $spanAndBreadcrumbData['http.query'] = $queryString;
                }

                $fragment = $requestUri->getFragment();
                if ($fragment !== '') {
                    $spanAndBreadcrumbData['http.fragment'] = $fragment;
                }

                $fullUrl = HttpUrlCollector::collect($sdkOptions, $requestUri);
                if ($fullUrl !== null) {
                    $spanAndBreadcrumbData['url.full'] = $fullUrl;
                }

                $breadcrumbUrl = $fullUrl ?? (string) $partialUri;
                $childSpan = null;
                $childStreamedSpan = null;

                if ($parentStreamedSpan !== null) {
                    $childStreamedSpan = SpanSampler::startSpan($request->getMethod() . ' ' . (string) $partialUri, array_filter([
                        'sentry.op' => 'http.client',
                        'sentry.origin' => 'auto.http.guzzle',
                        'http.request.method' => $request->getMethod(),
                        'http.request.body.size' => $requestBodySize,
                        'url.query' => $queryString,
                        'url.fragment' => $fragment !== '' ? $fragment : null,
                        'url.full' => $fullUrl,
                    ], static function ($value): bool {
                        return $value !== null;
                    }), $parentStreamedSpan, true, null, $scope);

                    // The headers and the body are only collected for spans that are sent
                    if (!$childStreamedSpan instanceof NoOpStreamedSpan) {
                        $childStreamedSpan->getAttributes()->addMissing(AttributeBag::fromNonEmpty(
                            HttpSpanDataCollector::collectPsr7MessageWithHeaderLists($sdkOptions, HttpMessageType::outgoingRequest(), $request)
                        ));
                    }
                } elseif ($parentSpan !== null && $parentSpan->getSampled()) {
                    $spanData = array_merge($spanAndBreadcrumbData, HttpSpanDataCollector::collectPsr7Request($sdkOptions, HttpMessageType::outgoingRequest(), $request));

                    $spanContext = new SpanContext();
                    $spanContext->setOp('http.client');
                    $spanContext->setData($spanData);
                    $spanContext->setOrigin('auto.http.guzzle');
                    $spanContext->setDescription($request->getMethod() . ' ' . (string) $partialUri);

                    $childSpan = $parentSpan->startChild($spanContext);

                    $scope->setSpan($childSpan);
                }

                if (self::shouldAttachTracingHeaders($client, $request)) {
                    $traceParent = getTraceparent($scope);
                    if ($traceParent !== '') {
                        $request = $request->withHeader('sentry-trace', $traceParent);
                    }

                    $baggage = getBaggage($scope);
                    if ($baggage !== '') {
                        $request = $request->withHeader('baggage', self::mergeBaggage($request->getHeaderLine('baggage'), $baggage));
                    }
                }

                $handlerPromiseCallback = static function ($responseOrException) use ($client, $scope, $spanAndBreadcrumbData, $childSpan, $childStreamedSpan, $breadcrumbUrl, $sdkOptions) {
                    $endTimestamp = $childStreamedSpan !== null ? microtime(true) : null;

                    if ($childSpan !== null) {
                        // We finish the span first to keep the measured duration as close as possible to the HTTP request time.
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
                    $statusCode = null;
                    $responseBodySize = null;

                    if ($response instanceof ResponseInterface) {
                        $statusCode = $response->getStatusCode();
                        $responseBodySize = $response->getBody()->getSize();
                        $spanAndBreadcrumbData['http.response.body.size'] = $responseBodySize;
                        $spanAndBreadcrumbData['http.response.status_code'] = $statusCode;

                        if ($statusCode >= 400 && $statusCode < 500) {
                            $breadcrumbLevel = Breadcrumb::LEVEL_WARNING;
                        } elseif ($statusCode >= 500) {
                            $breadcrumbLevel = Breadcrumb::LEVEL_ERROR;
                        }
                    }

                    if ($childSpan !== null) {
                        if ($response instanceof ResponseInterface && $statusCode !== null) {
                            $spanData = array_merge($spanAndBreadcrumbData, HttpSpanDataCollector::collectPsr7Response($sdkOptions, HttpMessageType::incomingResponse(), $response));

                            $childSpan->setStatus(SpanStatus::createFromHttpStatusCode($statusCode));
                            $childSpan->setData(array_merge($spanData, $childSpan->getData()));
                        } else {
                            $childSpan->setStatus(SpanStatus::internalError());
                        }
                    }

                    if ($childStreamedSpan !== null && !$childStreamedSpan instanceof NoOpStreamedSpan) {
                        if ($response instanceof ResponseInterface && $statusCode !== null) {
                            $childStreamedSpan->getAttributes()->addMissing(AttributeBag::fromNonEmpty([
                                'http.response.body.size' => $responseBodySize,
                                'http.response.status_code' => $statusCode,
                            ] + HttpSpanDataCollector::collectPsr7MessageWithHeaderLists($sdkOptions, HttpMessageType::incomingResponse(), $response)));
                            $childStreamedSpan->setStatus($statusCode >= 400 ? StreamedSpanStatus::error() : StreamedSpanStatus::ok());
                        } else {
                            $childStreamedSpan->setStatus(StreamedSpanStatus::error());
                        }

                        $childStreamedSpan->end($endTimestamp);
                    }

                    BreadcrumbRecorder::record($client, $scope, new Breadcrumb(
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
                } catch (\Throwable $exception) {
                    if ($childStreamedSpan !== null && !$childStreamedSpan instanceof NoOpStreamedSpan) {
                        $childStreamedSpan->setStatus(StreamedSpanStatus::error());
                        $childStreamedSpan->end();
                    }

                    throw $exception;
                } finally {
                    // The span is the current span only while the next handlers run, so that their spans
                    // are its children. The promise can resolve after other requests started (e.g.
                    // concurrent requests): those must not become children of this span
                    if ($childSpan !== null) {
                        $scope->setSpan($parentSpan);
                    }

                    if ($childStreamedSpan !== null) {
                        $scope->setStreamedSpan($parentStreamedSpan);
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

    private static function shouldAttachTracingHeaders(ClientInterface $client, RequestInterface $request): bool
    {
        // Without an initialized SDK there is no trace_propagation_targets option that could
        // restrict the destinations, so no tracing headers are attached at all.
        if ($client instanceof NoOpClient) {
            return false;
        }

        $tracePropagationTargets = $client->getOptions()->getTracePropagationTargets();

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
