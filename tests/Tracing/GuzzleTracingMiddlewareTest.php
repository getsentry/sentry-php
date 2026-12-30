<?php

declare(strict_types=1);

namespace Sentry\Tests\Tracing;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Promise\RejectionException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventType;
use Sentry\NoOpClient;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\State\GlobalScope;
use Sentry\State\IsolationScope;
use Sentry\State\Scope;
use Sentry\Tests\ClientReport\ClientReportAssertions;
use Sentry\Tests\StubTransport;
use Sentry\Tracing\GuzzleTracingMiddleware;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanSampler;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\StreamedSpanStatus;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Sentry\Tracing\TransactionSampler;

final class GuzzleTracingMiddlewareTest extends TestCase
{
    use ClientReportAssertions;

    public function testTraceCreatesBreadcrumbIfSpanIsNotSet(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn(new Options([
                'traces_sample_rate' => 0,
            ]));

        SentrySdk::init($client);

        $transaction = \Sentry\startTransaction(TransactionContext::make());

        $this->assertFalse($transaction->getSampled());

        $expectedPromiseResult = new Response();

        $middleware = GuzzleTracingMiddleware::trace();
        $function = $middleware(static function () use ($expectedPromiseResult): PromiseInterface {
            return new FulfilledPromise($expectedPromiseResult);
        });

        /** @var PromiseInterface $promise */
        $promise = $function(new Request('GET', 'https://www.example.com'), []);

        try {
            $promiseResult = $promise->wait();
        } catch (\Throwable $exception) {
            $promiseResult = $exception;
        }

        $this->assertSame($expectedPromiseResult, $promiseResult);

        $this->assertNull($transaction->getSpanRecorder());

        $event = Event::createEvent();

        (new GlobalScope())->merge(SentrySdk::getIsolationScope())->applyToEvent($event);

        $this->assertCount(1, $event->getBreadcrumbs());
    }

    public function testTraceCreatesBreadcrumbIfSpanIsRecorded(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn(new Options([
                'traces_sample_rate' => 1,
            ]));

        SentrySdk::init($client);

        $transaction = \Sentry\startTransaction(TransactionContext::make());

        $this->assertTrue($transaction->getSampled());

        $expectedPromiseResult = new Response();

        $middleware = GuzzleTracingMiddleware::trace();
        $function = $middleware(static function () use ($expectedPromiseResult): PromiseInterface {
            return new FulfilledPromise($expectedPromiseResult);
        });

        /** @var PromiseInterface $promise */
        $promise = $function(new Request('GET', 'https://www.example.com'), []);

        try {
            $promiseResult = $promise->wait();
        } catch (\Throwable $exception) {
            $promiseResult = $exception;
        }

        $this->assertSame($expectedPromiseResult, $promiseResult);

        $this->assertNotNull($transaction->getSpanRecorder());
        $this->assertCount(1, $transaction->getSpanRecorder()->getSpans());

        $event = Event::createEvent();

        (new GlobalScope())->merge(SentrySdk::getIsolationScope())->applyToEvent($event);

        $this->assertCount(1, $event->getBreadcrumbs());
    }

    public function testTraceUsesProvidedIsolationScope(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->atLeastOnce())
            ->method('getOptions')
            ->willReturn(new Options([
                'trace_propagation_targets' => [
                    'www.example.com',
                ],
            ]));

        SentrySdk::init($client);

        $currentScope = SentrySdk::getIsolationScope();

        $providedScope = new IsolationScope();
        $providedScope->setClient($client);

        $request = new Request('GET', 'https://www.example.com');
        $expectedPromiseResult = new Response();

        $middleware = GuzzleTracingMiddleware::trace($providedScope);
        $function = $middleware(function (Request $request) use ($expectedPromiseResult): PromiseInterface {
            $this->assertNotEmpty($request->getHeader('sentry-trace'));
            $this->assertNotEmpty($request->getHeader('baggage'));

            return new FulfilledPromise($expectedPromiseResult);
        });

        /** @var PromiseInterface $promise */
        $promise = $function($request, []);

        try {
            $promiseResult = $promise->wait();
        } catch (\Throwable $exception) {
            $promiseResult = $exception;
        }

        $this->assertSame($expectedPromiseResult, $promiseResult);

        $currentEvent = Event::createEvent();
        (new GlobalScope())->merge($currentScope)->applyToEvent($currentEvent);

        $providedEvent = Event::createEvent();
        (new GlobalScope())->merge($providedScope)->applyToEvent($providedEvent);

        $this->assertCount(0, $currentEvent->getBreadcrumbs());
        $this->assertCount(1, $providedEvent->getBreadcrumbs());
    }

    /**
     * @dataProvider traceHeadersDataProvider
     */
    public function testTraceHeaders(Request $request, Options $options, bool $headersShouldBePresent): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn($options);

        SentrySdk::init($client);

        $expectedPromiseResult = new Response();

        $middleware = GuzzleTracingMiddleware::trace();
        $function = $middleware(function (Request $request) use ($expectedPromiseResult, $headersShouldBePresent): PromiseInterface {
            if ($headersShouldBePresent) {
                $this->assertNotEmpty($request->getHeader('sentry-trace'));
                $this->assertNotEmpty($request->getHeader('baggage'));
            } else {
                $this->assertEmpty($request->getHeader('sentry-trace'));
                $this->assertEmpty($request->getHeader('baggage'));
            }

            return new FulfilledPromise($expectedPromiseResult);
        });

        /** @var PromiseInterface $promise */
        $function($request, []);
    }

    /**
     * @dataProvider traceHeadersDataProvider
     */
    public function testTraceHeadersWithTransaction(Request $request, Options $options, bool $headersShouldBePresent): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn($options);

        SentrySdk::init($client);

        $transaction = \Sentry\startTransaction(new TransactionContext());

        SentrySdk::getIsolationScope()->setSpan($transaction);

        $expectedPromiseResult = new Response();

        $middleware = GuzzleTracingMiddleware::trace();
        $function = $middleware(function (Request $request) use ($expectedPromiseResult, $headersShouldBePresent): PromiseInterface {
            if ($headersShouldBePresent) {
                $this->assertNotEmpty($request->getHeader('sentry-trace'));
                $this->assertNotEmpty($request->getHeader('baggage'));
            } else {
                $this->assertEmpty($request->getHeader('sentry-trace'));
                $this->assertEmpty($request->getHeader('baggage'));
            }

            return new FulfilledPromise($expectedPromiseResult);
        });

        /** @var PromiseInterface $promise */
        $function($request, []);

        $transaction->finish();
    }

    public function testTraceHeadersAreNotAddedWhenSdkIsNotInitialized(): void
    {
        SentrySdk::init(new NoOpClient());

        $middleware = GuzzleTracingMiddleware::trace();
        $function = $middleware(function (Request $request): PromiseInterface {
            $this->assertEmpty($request->getHeader('sentry-trace'));
            $this->assertEmpty($request->getHeader('baggage'));

            return new FulfilledPromise(new Response());
        });

        $function(new Request('GET', 'https://www.example.com'), []);
    }

    public function testTraceHeadersAreNotAddedWhenExternalPropagationContextIsActive(): void
    {
        Scope::registerExternalPropagationContext(static function (): array {
            return [
                'trace_id' => '771a43a4192642f0b136d5159a501700',
                'span_id' => '1234567890abcdef',
            ];
        });

        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn(new Options([
                'trace_propagation_targets' => null,
            ]));

        SentrySdk::init($client);
        $expectedPromiseResult = new Response();

        $middleware = GuzzleTracingMiddleware::trace();
        $function = $middleware(function (Request $request) use ($expectedPromiseResult): PromiseInterface {
            $this->assertEmpty($request->getHeader('sentry-trace'));
            $this->assertEmpty($request->getHeader('baggage'));

            return new FulfilledPromise($expectedPromiseResult);
        });

        $function(new Request('GET', 'https://www.example.com'), []);

        Scope::clearExternalPropagationContext();
    }

    public static function traceHeadersDataProvider(): iterable
    {
        // Test cases here are duplicated with sampling enabled and disabled because trace headers hould be added regardless of the sample decision

        yield [
            new Request('GET', 'https://www.example.com'),
            new Options([
                'traces_sample_rate' => 0,
            ]),
            true,
        ];
        yield [
            new Request('GET', 'https://www.example.com'),
            new Options([
                'traces_sample_rate' => 1,
            ]),
            true,
        ];

        yield [
            new Request('GET', 'https://www.example.com'),
            new Options([
                'traces_sample_rate' => 0,
                'trace_propagation_targets' => null,
            ]),
            true,
        ];
        yield [
            new Request('GET', 'https://www.example.com'),
            new Options([
                'traces_sample_rate' => 1,
                'trace_propagation_targets' => null,
            ]),
            true,
        ];

        yield [
            new Request('GET', 'https://www.example.com'),
            new Options([
                'traces_sample_rate' => 0,
                'trace_propagation_targets' => [
                    'www.example.com',
                ],
            ]),
            true,
        ];
        yield [
            new Request('GET', 'https://www.example.com'),
            new Options([
                'traces_sample_rate' => 1,
                'trace_propagation_targets' => [
                    'www.example.com',
                ],
            ]),
            true,
        ];

        yield [
            new Request('GET', 'https://www.example.com'),
            new Options([
                'traces_sample_rate' => 0,
                'trace_propagation_targets' => [],
            ]),
            false,
        ];
        yield [
            new Request('GET', 'https://www.example.com'),
            new Options([
                'traces_sample_rate' => 1,
                'trace_propagation_targets' => [],
            ]),
            false,
        ];

        yield [
            new Request('GET', 'https://www.example.com'),
            new Options([
                'traces_sample_rate' => 0,
                'trace_propagation_targets' => [
                    'example.com',
                ],
            ]),
            false,
        ];
        yield [
            new Request('GET', 'https://www.example.com'),
            new Options([
                'traces_sample_rate' => 1,
                'trace_propagation_targets' => [
                    'example.com',
                ],
            ]),
            false,
        ];
    }

    /**
     * @dataProvider traceDataProvider
     */
    public function testTrace(Request $request, $expectedPromiseResult, array $expectedBreadcrumbData, array $expectedSpanData): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn(new Options([
                'traces_sample_rate' => 1,
                'trace_propagation_targets' => [
                    'www.example.com',
                ],
            ]));

        SentrySdk::init($client);
        $scope = SentrySdk::getIsolationScope();

        $client->expects($this->once())
            ->method('captureEvent')
            ->with($this->callback(function (Event $eventArg) use ($scope, $request, $expectedPromiseResult, $expectedBreadcrumbData, $expectedSpanData): bool {
                $this->assertSame(EventType::transaction(), $eventArg->getType());

                (new GlobalScope())->merge($scope)->applyToEvent($eventArg);

                $spans = $eventArg->getSpans();
                $breadcrumbs = $eventArg->getBreadcrumbs();

                $this->assertCount(1, $spans);
                $this->assertCount(1, $breadcrumbs);

                $guzzleSpan = $spans[0];
                $guzzleBreadcrumb = $breadcrumbs[0];

                $partialUri = Uri::fromParts([
                    'scheme' => $request->getUri()->getScheme(),
                    'host' => $request->getUri()->getHost(),
                    'port' => $request->getUri()->getPort(),
                    'path' => $request->getUri()->getPath(),
                ]);

                $this->assertSame('http.client', $guzzleSpan->getOp());
                $this->assertSame("{$request->getMethod()} {$partialUri}", $guzzleSpan->getDescription());

                if ($expectedPromiseResult instanceof Response) {
                    $this->assertSame(SpanStatus::createFromHttpStatusCode($expectedPromiseResult->getStatusCode()), $guzzleSpan->getStatus());
                } else {
                    $this->assertSame(SpanStatus::internalError(), $guzzleSpan->getStatus());
                }

                $this->assertSame($expectedSpanData, $guzzleSpan->getData());
                $this->assertSame($expectedBreadcrumbData, $guzzleBreadcrumb->getMetadata());

                return true;
            }));

        $transaction = \Sentry\startTransaction(new TransactionContext());

        $scope->setSpan($transaction);

        $middleware = GuzzleTracingMiddleware::trace();
        $function = $middleware(function (Request $request) use ($expectedPromiseResult): PromiseInterface {
            $this->assertNotEmpty($request->getHeader('sentry-trace'));
            $this->assertNotEmpty($request->getHeader('baggage'));

            if ($expectedPromiseResult instanceof \Throwable) {
                return new RejectedPromise($expectedPromiseResult);
            }

            return new FulfilledPromise($expectedPromiseResult);
        });

        /** @var PromiseInterface $promise */
        $promise = $function($request, []);

        try {
            $promiseResult = $promise->wait();
        } catch (\Throwable $exception) {
            $promiseResult = $exception;
        }

        $this->assertSame($expectedPromiseResult, $promiseResult);

        $transaction->finish();
    }

    public function testTraceCollectsConfiguredMetadata(): void
    {
        [$spanData, $breadcrumbData] = $this->traceExchange(
            [],
            new Request('GET', 'https://user:password@www.example.com/path?search=hello%20world&password=secret#fragment', [
                'Authorization' => 'Bearer secret',
                'Cookie' => 'session_id=secret; theme=dark',
            ]),
            new Response(200, [
                'Content-Type' => 'application/json',
                'Set-Cookie' => ['session_id=secret; HttpOnly', 'theme=light; Path=/'],
            ])
        );

        $this->assertSame('https://[Filtered]:[Filtered]@www.example.com/path?search=hello%20world&password=[Filtered]#fragment', $spanData['url.full']);
        $this->assertSame('search=hello%20world&password=[Filtered]', $spanData['http.query']);
        $this->assertSame('[Filtered]', $spanData['http.request.header.authorization']);
        $this->assertSame('application/json', $spanData['http.response.header.content-type']);
        $this->assertSame(['session_id=[Filtered]', 'theme=dark'], $spanData['http.request.header.cookie']);
        $this->assertSame(['session_id=[Filtered]', 'theme=light'], $spanData['http.response.header.set-cookie']);
        $this->assertSame([
            'url' => $spanData['url.full'],
            'http.request.method' => 'GET',
            'http.request.body.size' => 0,
            'http.query' => $spanData['http.query'],
            'http.fragment' => 'fragment',
            'url.full' => $spanData['url.full'],
            'http.response.body.size' => 0,
            'http.response.status_code' => 200,
        ], $breadcrumbData);
    }

    public function testTraceCollectsCookiesWhenHeadersAreDisabled(): void
    {
        [$spanData] = $this->traceExchange(
            ['data_collection' => ['http_headers' => ['mode' => 'off']]],
            new Request('GET', 'https://www.example.com', [
                'Authorization' => 'Bearer secret',
                'Cookie' => 'theme=dark',
            ]),
            new Response(200, [
                'Content-Type' => 'application/json',
                'Set-Cookie' => 'theme=light; Path=/',
            ])
        );

        $this->assertSame(['theme=dark'], $spanData['http.request.header.cookie']);
        $this->assertSame(['theme=light'], $spanData['http.response.header.set-cookie']);
        $this->assertArrayNotHasKey('http.request.header.authorization', $spanData);
        $this->assertArrayNotHasKey('http.response.header.content-type', $spanData);
    }

    public function testTraceUsesSeparateRequestAndResponseHeaderRules(): void
    {
        [$spanData] = $this->traceExchange(
            ['data_collection' => [
                'http_headers' => [
                    'request' => ['mode' => 'allowList', 'terms' => ['x-request-id']],
                    'response' => ['mode' => 'allowList', 'terms' => ['x-response-id']],
                ],
                'cookies' => ['mode' => 'off'],
            ]],
            new Request('GET', 'https://www.example.com', [
                'X-Request-ID' => ['request-id', 'second-request-id'],
                'X-Response-ID' => 'request-value',
                'Cookie' => 'theme=dark',
            ]),
            new Response(200, [
                'X-Request-ID' => 'response-value',
                'X-Response-ID' => ['response-id', 'second-response-id'],
                'Set-Cookie' => 'theme=light',
            ])
        );

        $this->assertSame('request-id, second-request-id', $spanData['http.request.header.x-request-id']);
        $this->assertSame('[Filtered]', $spanData['http.request.header.x-response-id']);
        $this->assertSame('[Filtered]', $spanData['http.response.header.x-request-id']);
        $this->assertSame('response-id, second-response-id', $spanData['http.response.header.x-response-id']);
        $this->assertArrayNotHasKey('http.request.header.cookie', $spanData);
        $this->assertArrayNotHasKey('http.response.header.set-cookie', $spanData);
    }

    public function testTraceUsesConfiguredQueryFiltering(): void
    {
        [$spanData, $breadcrumbData] = $this->traceExchange(
            ['data_collection' => ['url_query_params' => ['mode' => 'allowList', 'terms' => ['search']]]],
            new Request('GET', 'https://www.example.com?search=hello%20world&custom=value'),
            new Response()
        );

        $this->assertSame('search=hello%20world&custom=[Filtered]', $spanData['http.query']);
        $this->assertSame('https://www.example.com?' . $spanData['http.query'], $spanData['url.full']);
        $this->assertSame($spanData['http.query'], $breadcrumbData['http.query']);
        $this->assertSame($spanData['url.full'], $breadcrumbData['url']);
    }

    public function testTraceRespectsDisabledMetadataCollection(): void
    {
        [$spanData, $breadcrumbData] = $this->traceExchange(
            ['data_collection' => [
                'cookies' => ['mode' => 'off'],
                'http_headers' => ['mode' => 'off'],
                'http_bodies' => [],
                'url_query_params' => ['mode' => 'off'],
            ]],
            new Request('GET', 'https://www.example.com?password=secret', [
                'Authorization' => 'Bearer secret',
                'Cookie' => 'theme=dark',
            ]),
            new Response(200, ['Content-Type' => 'application/json', 'Set-Cookie' => 'theme=light'])
        );

        $expected = [
            'http.request.method' => 'GET',
            'http.request.body.size' => 0,
            'url.full' => 'https://www.example.com',
            'http.response.body.size' => 0,
            'http.response.status_code' => 200,
        ];
        $this->assertSame($expected, $spanData);
        $this->assertSame(array_merge(['url' => 'https://www.example.com'], $expected), $breadcrumbData);
    }

    public function testTraceSupportsNumericHeaderNames(): void
    {
        [$spanData] = $this->traceExchange(
            [],
            new Request('GET', 'https://www.example.com/', ['123' => 'request']),
            new Response(200, ['456' => 'response'])
        );

        $this->assertSame('request', $spanData['http.request.header.123']);
        $this->assertSame('response', $spanData['http.response.header.456']);
    }

    public function testTraceConcurrentRequests(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options(['traces_sample_rate' => 1]));
        SentrySdk::init($client);
        $scope = SentrySdk::getIsolationScope();
        $transaction = \Sentry\startTransaction(new TransactionContext());
        $scope->setSpan($transaction);

        $sentRequests = [];
        $pendingPromises = [];
        $function = (GuzzleTracingMiddleware::trace($scope))(static function (Request $request) use ($scope, &$sentRequests, &$pendingPromises): PromiseInterface {
            $sentRequests[] = [$request, $scope->getSpan()];

            return $pendingPromises[] = new Promise();
        });

        $promise1 = $function(new Request('GET', 'https://www.example.com/1'), []);
        $promise2 = $function(new Request('GET', 'https://www.example.com/2'), []);

        $pendingPromises[0]->resolve(new Response(200));
        $pendingPromises[1]->resolve(new Response(200));
        $promise1->wait();
        $promise2->wait();

        $recorder = $transaction->getSpanRecorder();
        $this->assertNotNull($recorder);
        $spans = $recorder->getSpans();
        $this->assertCount(3, $spans);

        foreach ([1, 2] as $i) {
            [$request, $currentSpanDuringRequest] = $sentRequests[$i - 1];
            $span = $spans[$i];

            $this->assertSame('GET https://www.example.com/' . $i, $span->getDescription());
            $this->assertEquals($transaction->getSpanId(), $span->getParentSpanId());
            $this->assertSame($span, $currentSpanDuringRequest);
            $this->assertSame($span->toTraceparent(), $request->getHeaderLine('sentry-trace'));
            $this->assertNotNull($span->getEndTimestamp());
        }

        $this->assertSame($transaction, $scope->getSpan());
    }

    public function testTraceHeadersUseTheSpanOfTheGivenIsolationScope(): void
    {
        $currentClient = $this->createMock(ClientInterface::class);
        $currentClient->method('getOptions')->willReturn(new Options(['traces_sample_rate' => 1]));
        SentrySdk::init($currentClient);
        SentrySdk::getIsolationScope()->setSpan(\Sentry\startTransaction(new TransactionContext()));

        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options(['traces_sample_rate' => 1]));
        $scope = new IsolationScope();
        $scope->setClient($client);
        $transaction = TransactionSampler::startTransaction($client->getOptions(), new TransactionContext());
        $scope->setSpan($transaction);

        $sentRequests = [];
        $function = (GuzzleTracingMiddleware::trace($scope))(static function (Request $request) use ($scope, &$sentRequests): PromiseInterface {
            $sentRequests[] = [$request, $scope->getSpan()];

            return new FulfilledPromise(new Response());
        });

        $function(new Request('GET', 'https://www.example.com'), []);

        [$request, $span] = $sentRequests[0];

        $this->assertNotSame($transaction, $span);
        $this->assertSame($span->toTraceparent(), $request->getHeaderLine('sentry-trace'));
        $this->assertSame($span->toBaggage(), $request->getHeaderLine('baggage'));
    }

    /**
     * @dataProvider existingBaggageDataProvider
     *
     * @param string[] $existingBaggage
     */
    public function testTraceKeepsExistingBaggageOfOtherVendors(array $existingBaggage, string $expectedPrefix): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options(['traces_sample_rate' => 1]));
        $scope = new IsolationScope();
        $scope->setClient($client);
        $scope->setSpan(TransactionSampler::startTransaction($client->getOptions(), new TransactionContext()));

        $sentRequests = [];
        $function = (GuzzleTracingMiddleware::trace($scope))(static function (Request $request) use ($scope, &$sentRequests): PromiseInterface {
            $sentRequests[] = [$request, $scope->getSpan()];

            return new FulfilledPromise(new Response());
        });

        $function(new Request('GET', 'https://www.example.com', ['baggage' => $existingBaggage]), []);

        [$request, $span] = $sentRequests[0];

        $this->assertSame($expectedPrefix . $span->toBaggage(), $request->getHeaderLine('baggage'));
    }

    public static function existingBaggageDataProvider(): iterable
    {
        yield 'members of another vendor are kept' => [
            ['vendor=blue, other=1;property'],
            'vendor=blue,other=1;property,',
        ];

        yield 'several baggage headers are combined' => [
            ['vendor=blue', 'other=1'],
            'vendor=blue,other=1,',
        ];

        yield 'existing Sentry members are replaced' => [
            ['sentry-trace_id=771a43a4192642f0b136d5159a501700,vendor=blue,sentry-sample_rate=1'],
            'vendor=blue,',
        ];

        yield 'an empty header adds nothing' => [
            [''],
            '',
        ];
    }

    public function testTraceRestoresTheCurrentSpanWhenTheHandlerThrows(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options(['traces_sample_rate' => 1]));
        SentrySdk::init($client);
        $scope = SentrySdk::getIsolationScope();
        $transaction = \Sentry\startTransaction(new TransactionContext());
        $scope->setSpan($transaction);
        $exception = new \RuntimeException('Handler error');
        $function = (GuzzleTracingMiddleware::trace($scope))(static function () use ($exception): PromiseInterface {
            throw $exception;
        });

        try {
            $function(new Request('GET', 'https://www.example.com'), []);
            $this->fail('The handler exception must be rethrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame($exception, $e);
        }

        $this->assertSame($transaction, $scope->getSpan());
    }

    public function testTraceKeepsARejectionWhoseReasonIsNotAThrowable(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options(['traces_sample_rate' => 1]));
        $scope = new IsolationScope();
        $scope->setClient($client);
        $transaction = TransactionSampler::startTransaction($client->getOptions(), new TransactionContext());
        $scope->setSpan($transaction);
        $function = (GuzzleTracingMiddleware::trace($scope))(static function (): PromiseInterface {
            return new RejectedPromise('Connection refused');
        });

        /** @var PromiseInterface $promise */
        $promise = $function(new Request('GET', 'https://www.example.com'), []);

        try {
            $promise->wait();
            $this->fail('The promise must stay rejected.');
        } catch (RejectionException $exception) {
            $this->assertSame('Connection refused', $exception->getReason());
        }

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertNotNull($spans[1]->getEndTimestamp());
        $this->assertSame(SpanStatus::internalError(), $spans[1]->getStatus());
    }

    public function testTracePreservesExplicitSpanData(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options(['traces_sample_rate' => 1]));
        SentrySdk::init($client);
        $scope = SentrySdk::getIsolationScope();
        $transaction = \Sentry\startTransaction(new TransactionContext());
        $scope->setSpan($transaction);
        $function = (GuzzleTracingMiddleware::trace($scope))(function () use ($scope): PromiseInterface {
            $span = $scope->getSpan();
            $this->assertNotNull($span);
            $span->setData([
                'http.query' => 'explicit',
                'http.response.header.authorization' => ['Bearer explicit'],
            ]);

            return new FulfilledPromise(new Response(200, [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer automatic',
            ]));
        });

        $function(new Request('GET', 'https://www.example.com/?token=secret'), [])->wait();

        $data = $this->getHttpSpan($transaction)->getData();
        $this->assertSame('explicit', $data['http.query']);
        $this->assertSame(['Bearer explicit'], $data['http.response.header.authorization']);
        $this->assertSame('application/json', $data['http.response.header.content-type']);
    }

    /**
     * @dataProvider enabledBodyCollectionProvider
     *
     * @param array<string, mixed> $options
     */
    public function testTraceCollectsConfiguredBodies(array $options): void
    {
        $request = new Request('POST', 'https://www.example.com', ['Content-Type' => 'application/json'], '{"name":"Alice","password":"secret"}');
        $response = new Response(200, ['Content-Type' => 'application/x-www-form-urlencoded'], 'status=ok&token=secret');
        $request->getBody()->seek(4);
        $response->getBody()->seek(5);

        [$spanData, $breadcrumbData] = $this->traceExchange($options, $request, $response);

        $this->assertSame('{"name":"Alice","password":"[Filtered]"}', $spanData['http.request.body.data']);
        $this->assertSame('{"status":"ok","token":"[Filtered]"}', $spanData['http.response.body.data']);
        $this->assertArrayNotHasKey('http.request.body.data', $breadcrumbData);
        $this->assertArrayNotHasKey('http.response.body.data', $breadcrumbData);
        $this->assertSame(4, $request->getBody()->tell());
        $this->assertSame(5, $response->getBody()->tell());
    }

    public static function enabledBodyCollectionProvider(): \Generator
    {
        yield 'defaults' => [[]];
        yield 'bodies independent of headers and cookies' => [['data_collection' => ['http_headers' => ['mode' => 'off'], 'cookies' => ['mode' => 'off']]]];
    }

    /**
     * @dataProvider disabledBodyCollectionProvider
     *
     * @param array<string, mixed> $options
     */
    public function testTraceDoesNotCollectDisabledBodies(array $options): void
    {
        [$spanData, $breadcrumbData] = $this->traceExchange(
            $options,
            new Request('POST', 'https://www.example.com', ['Content-Type' => 'application/json'], '{"name":"Alice","password":"secret"}'),
            new Response(200, ['Content-Type' => 'application/x-www-form-urlencoded'], 'status=ok&token=secret')
        );

        $this->assertArrayNotHasKey('http.request.body.data', $spanData);
        $this->assertArrayNotHasKey('http.response.body.data', $spanData);
        $this->assertArrayNotHasKey('http.request.body.data', $breadcrumbData);
        $this->assertArrayNotHasKey('http.response.body.data', $breadcrumbData);
    }

    public static function disabledBodyCollectionProvider(): \Generator
    {
        yield 'bodies disabled' => [['data_collection' => ['http_bodies' => []]]];
    }

    public function testTraceCollectsOnlyOutgoingRequestBody(): void
    {
        [$spanData, $breadcrumbData] = $this->traceExchange(
            ['data_collection' => ['http_bodies' => ['outgoingRequest']]],
            new Request('POST', 'https://www.example.com', ['Content-Type' => 'application/json'], '{"name":"Alice","password":"secret"}'),
            new Response(200, ['Content-Type' => 'application/x-www-form-urlencoded'], 'status=ok&token=secret')
        );

        $this->assertSame('{"name":"Alice","password":"[Filtered]"}', $spanData['http.request.body.data']);
        $this->assertArrayNotHasKey('http.response.body.data', $spanData);
        $this->assertArrayNotHasKey('http.request.body.data', $breadcrumbData);
        $this->assertArrayNotHasKey('http.response.body.data', $breadcrumbData);
    }

    /**
     * @dataProvider responseOnlyBodyCollectionProvider
     *
     * @param array<string, mixed> $options
     */
    public function testTraceCollectsOnlyIncomingResponseBody(array $options): void
    {
        [$spanData, $breadcrumbData] = $this->traceExchange(
            $options,
            new Request('POST', 'https://www.example.com', ['Content-Type' => 'application/json'], '{"name":"Alice","password":"secret"}'),
            new Response(200, ['Content-Type' => 'application/x-www-form-urlencoded'], 'status=ok&token=secret')
        );

        $this->assertArrayNotHasKey('http.request.body.data', $spanData);
        $this->assertSame('{"status":"ok","token":"[Filtered]"}', $spanData['http.response.body.data']);
        $this->assertArrayNotHasKey('http.request.body.data', $breadcrumbData);
        $this->assertArrayNotHasKey('http.response.body.data', $breadcrumbData);
    }

    public static function responseOnlyBodyCollectionProvider(): \Generator
    {
        yield 'incoming response only' => [['data_collection' => ['http_bodies' => ['incomingResponse']]]];
        yield 'request size never does not disable response bodies' => [['max_request_body_size' => 'never']];
    }

    public function testTraceCollectsBodiesFromRejectedRequests(): void
    {
        $request = new Request('POST', 'https://www.example.com', ['Content-Type' => 'application/json'], '{"name":"Alice","password":"secret"}');
        $response = new Response(503, ['Content-Type' => 'application/json'], '{"error":"unavailable","token":"secret"}');

        [$spanData, $breadcrumbData] = $this->traceExchange(
            [],
            $request,
            RequestException::create($request, $response)
        );

        $this->assertSame('{"name":"Alice","password":"[Filtered]"}', $spanData['http.request.body.data']);
        $this->assertSame('{"error":"unavailable","token":"[Filtered]"}', $spanData['http.response.body.data']);
        $this->assertArrayNotHasKey('http.request.body.data', $breadcrumbData);
        $this->assertArrayNotHasKey('http.response.body.data', $breadcrumbData);
    }

    /**
     * @dataProvider unreadBodyProvider
     *
     * @param array<string, mixed> $options
     */
    public function testTraceDoesNotReadUncollectedBodies(array $options, bool $attachSpan): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getSize')->willReturn(2);
        $stream->method('isReadable')->willReturn(true);
        $stream->method('isSeekable')->willReturn(true);
        $stream->expects($this->never())->method('read');
        $stream->expects($this->never())->method('getContents');
        $stream->expects($this->never())->method('rewind');
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options($options + ['traces_sample_rate' => 1]));
        SentrySdk::init($client);
        $scope = SentrySdk::getIsolationScope();
        $transaction = \Sentry\startTransaction(new TransactionContext());
        if ($attachSpan) {
            $scope->setSpan($transaction);
        }
        $response = new Response(200, ['Content-Type' => 'application/json'], $stream);
        $function = (GuzzleTracingMiddleware::trace($scope))(static function () use ($response): PromiseInterface {
            return new FulfilledPromise($response);
        });

        $this->assertSame($response, $function(new Request('POST', 'https://www.example.com', ['Content-Type' => 'application/json'], $stream), [])->wait());
    }

    public static function unreadBodyProvider(): \Generator
    {
        yield 'no parent span' => [[], false];
        yield 'unsampled parent' => [['traces_sample_rate' => 0], true];
    }

    /**
     * @param array<string, mixed>      $options
     * @param RequestException|Response $responseOrException
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function traceExchange(array $options, Request $request, $responseOrException): array
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options($options + ['traces_sample_rate' => 1]));
        SentrySdk::init($client);
        $scope = SentrySdk::getIsolationScope();
        $transaction = \Sentry\startTransaction(new TransactionContext());
        $scope->setSpan($transaction);
        $requestPosition = $request->getBody()->tell();
        $function = (GuzzleTracingMiddleware::trace($scope))(function (Request $forwardedRequest) use ($request, $responseOrException, $requestPosition): PromiseInterface {
            $this->assertSame($requestPosition, $forwardedRequest->getBody()->tell());
            $this->assertSame((string) $request->getUri(), (string) $forwardedRequest->getUri());
            $this->assertSame($request->getHeader('Cookie'), $forwardedRequest->getHeader('Cookie'));

            return $responseOrException instanceof RequestException ? new RejectedPromise($responseOrException) : new FulfilledPromise($responseOrException);
        });

        try {
            $response = $function($request, [])->wait();
            if ($responseOrException instanceof RequestException) {
                $this->fail('The original request exception must be rethrown.');
            }

            $this->assertSame($responseOrException, $response);
        } catch (RequestException $exception) {
            $this->assertSame($responseOrException, $exception);
        }

        $event = Event::createEvent();
        SentrySdk::getGlobalScope()->merge($scope)->applyToEvent($event);
        $this->assertCount(1, $event->getBreadcrumbs());

        return [$this->getHttpSpan($transaction)->getData(), $event->getBreadcrumbs()[0]->getMetadata()];
    }

    private function getHttpSpan(Transaction $transaction): Span
    {
        $recorder = $transaction->getSpanRecorder();
        $this->assertNotNull($recorder);
        $spans = $recorder->getSpans();
        $this->assertCount(2, $spans);

        return $spans[1];
    }

    public static function traceDataProvider(): iterable
    {
        yield [
            new Request('GET', 'https://www.example.com'),
            new Response(),
            [
                'url' => 'https://www.example.com',
                'http.request.method' => 'GET',
                'http.request.body.size' => 0,
                'url.full' => 'https://www.example.com',
                'http.response.body.size' => 0,
                'http.response.status_code' => 200,
            ],
            [
                'http.request.method' => 'GET',
                'http.request.body.size' => 0,
                'url.full' => 'https://www.example.com',
                'http.request.header.host' => 'www.example.com',
                'http.response.body.size' => 0,
                'http.response.status_code' => 200,
            ],
        ];

        yield [
            new Request('GET', 'https://user:password@www.example.com?query=string#fragment=1', [
                'Authorization' => 'Bearer secret',
                'Cookie' => 'theme=dark',
            ]),
            new Response(200, ['Content-Type' => 'application/json', 'Set-Cookie' => 'theme=light']),
            [
                'url' => 'https://[Filtered]:[Filtered]@www.example.com?query=string#fragment=1',
                'http.request.method' => 'GET',
                'http.request.body.size' => 0,
                'http.query' => 'query=string',
                'http.fragment' => 'fragment=1',
                'url.full' => 'https://[Filtered]:[Filtered]@www.example.com?query=string#fragment=1',
                'http.response.body.size' => 0,
                'http.response.status_code' => 200,
            ],
            [
                'http.request.method' => 'GET',
                'http.request.body.size' => 0,
                'http.query' => 'query=string',
                'http.fragment' => 'fragment=1',
                'url.full' => 'https://[Filtered]:[Filtered]@www.example.com?query=string#fragment=1',
                'http.request.header.host' => 'www.example.com',
                'http.request.header.authorization' => '[Filtered]',
                'http.request.header.cookie' => ['theme=dark'],
                'http.response.body.size' => 0,
                'http.response.status_code' => 200,
                'http.response.header.content-type' => 'application/json',
                'http.response.header.set-cookie' => ['theme=light'],
            ],
        ];

        yield [
            new Request('POST', 'https://www.example.com', [], 'not-sentry'),
            new Response(403, [], 'sentry'),
            [
                'url' => 'https://www.example.com',
                'http.request.method' => 'POST',
                'http.request.body.size' => 10,
                'url.full' => 'https://www.example.com',
                'http.response.body.size' => 6,
                'http.response.status_code' => 403,
            ],
            [
                'http.request.method' => 'POST',
                'http.request.body.size' => 10,
                'url.full' => 'https://www.example.com',
                'http.request.header.host' => 'www.example.com',
                'http.request.body.data' => '[Filtered]',
                'http.response.body.size' => 6,
                'http.response.status_code' => 403,
                'http.response.body.data' => '[Filtered]',
            ],
        ];

        yield [
            new Request('GET', 'https://www.example.com'),
            new \Exception(),
            [
                'url' => 'https://www.example.com',
                'http.request.method' => 'GET',
                'http.request.body.size' => 0,
                'url.full' => 'https://www.example.com',
            ],
            [
                'http.request.method' => 'GET',
                'http.request.body.size' => 0,
                'url.full' => 'https://www.example.com',
                'http.request.header.host' => 'www.example.com',
            ],
        ];
    }

    /**
     * @dataProvider streamModeTraceDataProvider
     *
     * @param Response|\Throwable  $responseOrException
     * @param array<string, mixed> $expectedAttributes
     * @param array<string, mixed> $expectedBreadcrumbData
     */
    public function testStreamModeTraceCreatesChildSpanAndBreadcrumb(
        Request $request,
        $responseOrException,
        StreamedSpanStatus $expectedStatus,
        array $expectedAttributes,
        array $expectedBreadcrumbData
    ): void {
        $this->initStreamMode(['trace_propagation_targets' => ['www.example.com']]);

        $scope = SentrySdk::getIsolationScope();
        $segment = SpanSampler::startSpan('GET /checkout');
        $sentRequest = $this->sendRequest($request, $responseOrException);

        $this->assertSame($segment, $scope->getStreamedSpan());

        $segment->end();

        $this->assertCount(1, StubTransport::$events);
        [$guzzleSpan] = StubTransport::$events[0]->getStreamedSpans();

        $partialUri = Uri::fromParts([
            'scheme' => $request->getUri()->getScheme(),
            'host' => $request->getUri()->getHost(),
            'port' => $request->getUri()->getPort(),
            'path' => $request->getUri()->getPath(),
        ]);

        $this->assertSame($request->getMethod() . ' ' . (string) $partialUri, $guzzleSpan->getName());
        $this->assertEquals($segment->getTraceId(), $guzzleSpan->getTraceId());
        $this->assertEquals($segment->getSpanId(), $guzzleSpan->getParentSpanId());
        $this->assertFalse($guzzleSpan->isSegment());
        $this->assertSame($expectedStatus, $guzzleSpan->getStatus());
        $this->assertNotNull($guzzleSpan->getEndTimestamp());

        $this->assertSame($guzzleSpan->toTraceparent(), $sentRequest->getHeaderLine('sentry-trace'));
        $this->assertNotEmpty($sentRequest->getHeaderLine('baggage'));

        $attributes = $guzzleSpan->getAttributes();
        $simple = $attributes->toSimpleArray();
        foreach ($expectedAttributes as $key => $value) {
            $this->assertArrayHasKey($key, $simple);
            $this->assertSame($value, $simple[$key]);

            if (\is_array($value)) {
                $attr = $attributes->get($key);
                $this->assertNotNull($attr);
                $this->assertSame('array', $attr->getType());
            }
        }

        $event = Event::createEvent();
        SentrySdk::getGlobalScope()->merge($scope)->applyToEvent($event);
        $this->assertCount(1, $event->getBreadcrumbs());
        $this->assertSame($expectedBreadcrumbData, $event->getBreadcrumbs()[0]->getMetadata());
    }

    public static function streamModeTraceDataProvider(): iterable
    {
        yield '200 response with query, fragment, headers, cookies and bodies' => [
            new Request('POST', 'https://user:password@www.example.com/items?token=secret&q=1#top', [
                'Authorization' => 'Bearer secret',
                'X-Request-ID' => ['req-1', 'req-2'],
                'Content-Type' => 'application/json',
                'Cookie' => 'theme=dark; session_id=secret',
            ], '{"name":"Alice","password":"secret"}'),
            new Response(200, [
                'Content-Type' => 'application/json',
                'X-Trace' => ['a', 'b'],
                'Set-Cookie' => ['theme=light; Path=/', 'session_id=secret; HttpOnly'],
            ], '{"status":"ok","token":"secret"}'),
            StreamedSpanStatus::ok(),
            [
                'sentry.op' => 'http.client',
                'sentry.origin' => 'auto.http.guzzle',
                'http.request.method' => 'POST',
                'http.request.body.size' => 36,
                'url.query' => 'token=[Filtered]&q=1',
                'url.fragment' => 'top',
                'url.full' => 'https://[Filtered]:[Filtered]@www.example.com/items?token=[Filtered]&q=1#top',
                'http.request.header.host' => ['www.example.com'],
                'http.request.header.authorization' => ['[Filtered]'],
                'http.request.header.x-request-id' => ['req-1', 'req-2'],
                'http.request.header.content-type' => ['application/json'],
                'http.request.header.cookie' => ['theme=dark', 'session_id=[Filtered]'],
                'http.request.body.data' => '{"name":"Alice","password":"[Filtered]"}',
                'http.response.status_code' => 200,
                'http.response.body.size' => 32,
                'http.response.header.content-type' => ['application/json'],
                'http.response.header.x-trace' => ['a', 'b'],
                'http.response.header.set-cookie' => ['theme=light', 'session_id=[Filtered]'],
                'http.response.body.data' => '{"status":"ok","token":"[Filtered]"}',
            ],
            [
                'url' => 'https://[Filtered]:[Filtered]@www.example.com/items?token=[Filtered]&q=1#top',
                'http.request.method' => 'POST',
                'http.request.body.size' => 36,
                'http.query' => 'token=[Filtered]&q=1',
                'http.fragment' => 'top',
                'url.full' => 'https://[Filtered]:[Filtered]@www.example.com/items?token=[Filtered]&q=1#top',
                'http.response.body.size' => 32,
                'http.response.status_code' => 200,
            ],
        ];

        yield '302 response has ok status' => [
            new Request('GET', 'https://www.example.com/redirect'),
            new Response(302),
            StreamedSpanStatus::ok(),
            [
                'sentry.op' => 'http.client',
                'sentry.origin' => 'auto.http.guzzle',
                'http.request.method' => 'GET',
                'http.response.status_code' => 302,
            ],
            [
                'url' => 'https://www.example.com/redirect',
                'http.request.method' => 'GET',
                'http.request.body.size' => 0,
                'url.full' => 'https://www.example.com/redirect',
                'http.response.body.size' => 0,
                'http.response.status_code' => 302,
            ],
        ];

        yield '404 response has error status' => [
            new Request('GET', 'https://www.example.com/missing'),
            new Response(404),
            StreamedSpanStatus::error(),
            [
                'sentry.op' => 'http.client',
                'sentry.origin' => 'auto.http.guzzle',
                'http.request.method' => 'GET',
                'http.response.status_code' => 404,
            ],
            [
                'url' => 'https://www.example.com/missing',
                'http.request.method' => 'GET',
                'http.request.body.size' => 0,
                'url.full' => 'https://www.example.com/missing',
                'http.response.body.size' => 0,
                'http.response.status_code' => 404,
            ],
        ];

        $request503 = new Request('POST', 'https://www.example.com/fail', ['Content-Type' => 'application/json'], '{"name":"Alice"}');
        $response503 = new Response(503, ['Content-Type' => 'application/json'], '{"error":"unavailable","token":"secret"}');

        yield 'rejected RequestException with 503 response captures response attributes and error status' => [
            $request503,
            RequestException::create($request503, $response503),
            StreamedSpanStatus::error(),
            [
                'sentry.op' => 'http.client',
                'sentry.origin' => 'auto.http.guzzle',
                'http.request.method' => 'POST',
                'http.response.status_code' => 503,
                'http.response.body.data' => '{"error":"unavailable","token":"[Filtered]"}',
            ],
            [
                'url' => 'https://www.example.com/fail',
                'http.request.method' => 'POST',
                'http.request.body.size' => 16,
                'url.full' => 'https://www.example.com/fail',
                'http.response.body.size' => 40,
                'http.response.status_code' => 503,
            ],
        ];

        yield 'network exception without response has error status' => [
            new Request('GET', 'https://www.example.com/timeout'),
            new \RuntimeException('Connection timed out'),
            StreamedSpanStatus::error(),
            [
                'sentry.op' => 'http.client',
                'sentry.origin' => 'auto.http.guzzle',
                'http.request.method' => 'GET',
                'url.full' => 'https://www.example.com/timeout',
            ],
            [
                'url' => 'https://www.example.com/timeout',
                'http.request.method' => 'GET',
                'http.request.body.size' => 0,
                'url.full' => 'https://www.example.com/timeout',
            ],
        ];
    }

    public function testStreamModeDoesNothingWhenNoSpanIsActive(): void
    {
        $client = $this->initStreamMode(['send_client_reports' => true]);
        $scope = SentrySdk::getIsolationScope();

        // A leftover legacy span on the scope must be ignored in stream mode
        $scope->setSpan(new Span());

        $sentRequest = $this->sendRequest(
            new Request('POST', 'https://www.example.com', ['Content-Type' => 'application/json'], $this->createUnreadBody()),
            new Response(200, ['Content-Type' => 'application/json'], $this->createUnreadBody())
        );
        SentrySdk::flush();

        $this->assertSame([], StubTransport::$events);
        $this->assertClientReports([], $client);
        $this->assertNull($scope->getStreamedSpan());
        $this->assertNotEmpty($sentRequest->getHeaderLine('sentry-trace'));
        $this->assertNotEmpty($sentRequest->getHeaderLine('baggage'));

        $event = Event::createEvent();
        SentrySdk::getGlobalScope()->merge($scope)->applyToEvent($event);
        $this->assertCount(1, $event->getBreadcrumbs());
    }

    public function testStreamModeWithUnsampledParentRecordsClientReportAndDoesNotReadBodies(): void
    {
        $client = $this->initStreamMode(['traces_sample_rate' => 0.0, 'send_client_reports' => true]);
        $segment = SpanSampler::startSpan('GET /unsampled');

        $sentRequest = $this->sendRequest(
            new Request('POST', 'https://www.example.com', ['Content-Type' => 'application/json'], $this->createUnreadBody()),
            new Response(200, ['Content-Type' => 'application/json'], $this->createUnreadBody())
        );

        $this->assertSame($segment, SentrySdk::getIsolationScope()->getStreamedSpan());
        $segment->end();

        $this->assertSame([], StubTransport::$events);
        $this->assertClientReports(['span' => ['sample_rate' => 2]], $client);
        $this->assertStringEndsWith('-0', $sentRequest->getHeaderLine('sentry-trace'));
    }

    public function testStreamModeRespectsIgnoreSpansAndDoesNotReadBodies(): void
    {
        $client = $this->initStreamMode([
            'send_client_reports' => true,
            'ignore_spans' => [
                ['attributes' => ['sentry.op' => 'http.client', 'url.full' => '/\/health$/']],
            ],
        ]);
        $segment = SpanSampler::startSpan('GET /status');

        $sentRequest = $this->sendRequest(
            new Request('POST', 'https://www.example.com/health', ['Content-Type' => 'application/json'], $this->createUnreadBody()),
            new Response(200, ['Content-Type' => 'application/json'], $this->createUnreadBody())
        );

        $this->assertSame($segment, SentrySdk::getIsolationScope()->getStreamedSpan());
        $this->assertSame($segment->toTraceparent(), $sentRequest->getHeaderLine('sentry-trace'));

        $segment->end();

        $spans = StubTransport::$events[0]->getStreamedSpans();
        $this->assertCount(1, $spans);
        $this->assertSame('GET /status', $spans[0]->getName());
        $this->assertClientReports(['span' => ['ignored' => 1]], $client);
    }

    public function testStreamModeConcurrentPromisesAndRejections(): void
    {
        $this->initStreamMode();
        $scope = SentrySdk::getIsolationScope();

        $segment = SpanSampler::startSpan('GET /dashboard');

        $sentRequests = [];
        $pendingPromises = [];
        $function = (GuzzleTracingMiddleware::trace())(static function (Request $request) use ($scope, &$sentRequests, &$pendingPromises): PromiseInterface {
            $sentRequests[] = [$request, $scope->getStreamedSpan()];

            return $pendingPromises[] = new Promise();
        });

        $promise1 = $function(new Request('GET', 'https://www.example.com/1'), []);
        $this->assertSame($segment, $scope->getStreamedSpan());

        $promise2 = $function(new Request('GET', 'https://www.example.com/2'), []);
        $this->assertSame($segment, $scope->getStreamedSpan());

        $pendingPromises[0]->resolve(new Response(200));
        $pendingPromises[1]->reject('Connection refused');

        $promise1->wait();

        try {
            $promise2->wait();
            $this->fail('The second promise must stay rejected.');
        } catch (RejectionException $exception) {
            $this->assertSame('Connection refused', $exception->getReason());
        }

        $segment->end();

        $this->assertCount(1, StubTransport::$events);
        $spans = StubTransport::$events[0]->getStreamedSpans();
        $this->assertCount(3, $spans);

        [$span1, $span2, $sentSegment] = $spans;
        $this->assertSame('GET /dashboard', $sentSegment->getName());

        $this->assertSame('GET https://www.example.com/1', $span1->getName());
        $this->assertEquals($segment->getSpanId(), $span1->getParentSpanId());
        $this->assertSame(StreamedSpanStatus::ok(), $span1->getStatus());
        $this->assertSame($sentRequests[0][1]->getSpanId(), $span1->getSpanId());
        $this->assertSame($span1->toTraceparent(), $sentRequests[0][0]->getHeaderLine('sentry-trace'));

        $this->assertSame('GET https://www.example.com/2', $span2->getName());
        $this->assertEquals($segment->getSpanId(), $span2->getParentSpanId());
        $this->assertSame(StreamedSpanStatus::error(), $span2->getStatus());
        $this->assertSame($sentRequests[1][1]->getSpanId(), $span2->getSpanId());
        $this->assertSame($span2->toTraceparent(), $sentRequests[1][0]->getHeaderLine('sentry-trace'));

        $this->assertNull($scope->getStreamedSpan());
    }

    public function testStreamModeSynchronousHandlerExceptionEndsSpanWithErrorAndRestoresActiveSpan(): void
    {
        $this->initStreamMode();
        $scope = SentrySdk::getIsolationScope();

        $segment = SpanSampler::startSpan('GET /users');
        $exception = new \RuntimeException('Handler error');

        $function = (GuzzleTracingMiddleware::trace())(static function () use ($exception): PromiseInterface {
            throw $exception;
        });

        try {
            $function(new Request('GET', 'https://www.example.com'), []);
            $this->fail('The handler exception must be rethrown.');
        } catch (\RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }

        $this->assertSame($segment, $scope->getStreamedSpan());

        $segment->end();

        $this->assertCount(1, StubTransport::$events);
        [$guzzleSpan] = StubTransport::$events[0]->getStreamedSpans();
        $this->assertSame('GET https://www.example.com', $guzzleSpan->getName());
        $this->assertSame(StreamedSpanStatus::error(), $guzzleSpan->getStatus());
        $this->assertNotNull($guzzleSpan->getEndTimestamp());
    }

    public function testStreamModeCapturesEndTimestampBeforeResponseEnrichment(): void
    {
        $this->initStreamMode();

        $segment = SpanSampler::startSpan('GET /users');
        $afterBodyRead = null;

        $responseStream = $this->createMock(StreamInterface::class);
        $responseStream->method('getSize')->willReturn(15);
        $responseStream->method('isReadable')->willReturn(true);
        $responseStream->method('isSeekable')->willReturn(true);
        $responseStream->method('tell')->willReturn(0);
        $read = false;
        $responseStream->method('eof')->willReturnCallback(static function () use (&$read): bool {
            return $read;
        });
        $responseStream->method('read')->willReturnCallback(static function () use (&$read, &$afterBodyRead): string {
            $read = true;
            usleep(20000);
            $afterBodyRead = microtime(true);

            return '{"status":"ok"}';
        });

        $response = new Response(200, ['Content-Type' => 'application/json'], $responseStream);

        $this->sendRequest(new Request('GET', 'https://www.example.com'), $response);
        $segment->end();

        $this->assertIsFloat($afterBodyRead);
        [$guzzleSpan] = StubTransport::$events[0]->getStreamedSpans();
        $this->assertSame('{"status":"ok"}', $guzzleSpan->getAttributes()->toSimpleArray()['http.response.body.data']);
        $this->assertNotNull($guzzleSpan->getEndTimestamp());
        $this->assertLessThan($afterBodyRead - 0.01, $guzzleSpan->getEndTimestamp());
    }

    public function testStreamModePreservesExplicitAttributesAndOmitsNullBodySizes(): void
    {
        $this->initStreamMode();
        $scope = SentrySdk::getIsolationScope();

        $segment = SpanSampler::startSpan('GET /users');

        $unknownSizeStream = $this->createMock(StreamInterface::class);
        $unknownSizeStream->method('getSize')->willReturn(null);
        $unknownSizeStream->method('isReadable')->willReturn(false);

        $function = (GuzzleTracingMiddleware::trace())(function () use ($scope, $unknownSizeStream): PromiseInterface {
            $span = $scope->getStreamedSpan();
            $this->assertInstanceOf(StreamedSpan::class, $span);
            $span->setAttributes([
                'url.query' => 'explicit',
                'http.response.header.authorization' => ['Bearer explicit'],
            ]);

            return new FulfilledPromise(new Response(200, [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer automatic',
            ], $unknownSizeStream));
        });

        $function(new Request('GET', 'https://www.example.com/?token=secret', [], $unknownSizeStream), [])->wait();
        $segment->end();

        [$guzzleSpan] = StubTransport::$events[0]->getStreamedSpans();
        $attributes = $guzzleSpan->getAttributes()->toSimpleArray();

        $this->assertArrayNotHasKey('http.request.body.size', $attributes);
        $this->assertArrayNotHasKey('http.response.body.size', $attributes);
        $this->assertSame('explicit', $attributes['url.query']);
        $this->assertSame(['Bearer explicit'], $attributes['http.response.header.authorization']);
        $this->assertSame(['application/json'], $attributes['http.response.header.content-type']);
    }

    public function testStreamModeUsesProvidedIsolationScope(): void
    {
        $this->initStreamMode();
        $currentSpan = SpanSampler::startSpan('current-scope-segment');

        $providedEvents = [];
        $providedClient = $this->createMock(ClientInterface::class);
        $providedClient->method('getOptions')->willReturn(new Options([
            'dsn' => 'http://public@o1.example.com/1',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
        ]));
        $providedClient->expects($this->once())
            ->method('captureEvent')
            ->willReturnCallback(static function (Event $event) use (&$providedEvents) {
                $providedEvents[] = $event;

                return null;
            });

        $providedScope = new IsolationScope();
        $providedScope->setClient($providedClient);
        $providedSegment = SpanSampler::startSpan('provided-scope-segment', [], false, true, null, $providedScope);

        $sentRequest = null;
        $activeInProvidedScope = null;
        $function = (GuzzleTracingMiddleware::trace($providedScope))(static function (Request $request) use ($providedScope, &$sentRequest, &$activeInProvidedScope): PromiseInterface {
            $sentRequest = $request;
            $activeInProvidedScope = $providedScope->getStreamedSpan();

            return new FulfilledPromise(new Response(200));
        });

        $function(new Request('GET', 'https://www.example.com/scoped'), [])->wait();

        $this->assertSame($currentSpan, SentrySdk::getIsolationScope()->getStreamedSpan());
        $this->assertSame($providedSegment, $providedScope->getStreamedSpan());
        $this->assertInstanceOf(StreamedSpan::class, $activeInProvidedScope);
        $this->assertNotSame($providedSegment, $activeInProvidedScope);
        $this->assertInstanceOf(Request::class, $sentRequest);
        $this->assertSame($activeInProvidedScope->toTraceparent(), $sentRequest->getHeaderLine('sentry-trace'));
        $this->assertNotEmpty($sentRequest->getHeaderLine('baggage'));

        $providedSegment->end();

        $this->assertSame([], StubTransport::$events);
        $this->assertCount(1, $providedEvents);
        $spans = $providedEvents[0]->getStreamedSpans();
        $this->assertCount(2, $spans);
        $this->assertSame('GET https://www.example.com/scoped', $spans[0]->getName());
        $this->assertEquals($providedSegment->getSpanId(), $spans[0]->getParentSpanId());
        $this->assertSame('provided-scope-segment', $spans[1]->getName());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function initStreamMode(array $options = []): Client
    {
        StubTransport::$events = [];

        $client = new Client(new Options($options + [
            'dsn' => 'http://public@o1.example.com/1',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
        ]), StubTransport::getInstance());
        SentrySdk::init($client);

        return $client;
    }

    /**
     * Sends the request through the middleware and returns the request that the next handler received.
     *
     * @param Response|\Throwable $responseOrException
     */
    private function sendRequest(Request $request, $responseOrException): Request
    {
        $sentRequest = null;
        $function = (GuzzleTracingMiddleware::trace())(static function (Request $request) use ($responseOrException, &$sentRequest): PromiseInterface {
            $sentRequest = $request;

            return $responseOrException instanceof \Throwable
                ? new RejectedPromise($responseOrException)
                : new FulfilledPromise($responseOrException);
        });

        try {
            $result = $function($request, [])->wait();
        } catch (\Throwable $exception) {
            $result = $exception;
        }

        $this->assertSame($responseOrException, $result);
        $this->assertInstanceOf(Request::class, $sentRequest);

        return $sentRequest;
    }

    private function createUnreadBody(): StreamInterface
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getSize')->willReturn(2);
        $stream->method('isReadable')->willReturn(true);
        $stream->method('isSeekable')->willReturn(true);
        $stream->expects($this->never())->method('read');
        $stream->expects($this->never())->method('getContents');
        $stream->expects($this->never())->method('rewind');

        return $stream;
    }
}
