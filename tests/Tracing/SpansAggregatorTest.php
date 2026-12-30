<?php

declare(strict_types=1);

namespace Sentry\Tests\Tracing;

use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\Integration\EnvironmentIntegration;
use Sentry\Integration\IntegrationInterface;
use Sentry\Integration\RequestFetcherInterface;
use Sentry\Integration\RequestIntegration;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Serializer\EnvelopItems\SpansItem;
use Sentry\Serializer\PayloadSerializer;
use Sentry\Tests\ClientReport\ClientReportAssertions;
use Sentry\Tests\StubLogger;
use Sentry\Tests\StubTransport;
use Sentry\Tracing\DynamicSamplingContext;
use Sentry\Tracing\NoOpStreamedSpan;
use Sentry\Tracing\SpanBuffer;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\SpansAggregator;
use Sentry\Tracing\SpanSampler;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\StreamedSpanStatus;
use Sentry\Tracing\TraceId;
use Sentry\UserDataBag;
use Sentry\Util\PHPVersion;

use function Sentry\getCurrentSpan;
use function Sentry\startSpan;

final class SpansAggregatorTest extends TestCase
{
    use ClientReportAssertions;

    /**
     * @var SpansAggregator
     */
    private $aggregator;

    /**
     * @var ClientInterface
     */
    private $client;

    protected function setUp(): void
    {
        StubLogger::$logs = [];
        StubTransport::$events = [];

        $this->aggregator = new SpansAggregator();
        $this->client = new Client(new Options(), StubTransport::getInstance());
    }

    public function testChildrenAreSentWithTheirSegment(): void
    {
        $segment = $this->createSegment();
        $child = $this->createChild($segment);

        $this->aggregator->add($child, $this->client);
        $this->assertSame([], $this->getSentSpanIds());

        $this->aggregator->add($segment, $this->client);
        $this->assertSame([[$child->getSpanId(), $segment->getSpanId()]], $this->getSentSpanIds());

        // A child can end after its segment
        $lateChild = $this->createChild($segment);
        $this->aggregator->add($lateChild, $this->client);
        $this->aggregator->flush();

        $this->assertSame([[$child->getSpanId(), $segment->getSpanId()], [$lateChild->getSpanId()]], $this->getSentSpanIds());
    }

    /**
     * @dataProvider flushThresholdDataProvider
     *
     * @param int[] $expectedBeforeSegment
     * @param int[] $expectedAfterSegment
     */
    public function testAllSpansAreSentRegardlessOfTheFlushThreshold(array $options, array $expectedBeforeSegment, array $expectedAfterSegment): void
    {
        $client = new Client(new Options($options), StubTransport::getInstance());
        $segment = $this->createSegment();
        $spanIds = [];

        for ($i = 0; $i < 2500; ++$i) {
            $child = $this->createChild($segment);
            $spanIds[] = $child->getSpanId();
            $this->aggregator->add($child, $client);
        }

        $this->assertSame($expectedBeforeSegment, array_map('count', $this->getSentSpanIds()));

        $spanIds[] = $segment->getSpanId();
        $this->aggregator->add($segment, $client);

        $this->assertSame($expectedAfterSegment, array_map('count', $this->getSentSpanIds()));
        $this->assertSame($spanIds, array_merge(...$this->getSentSpanIds()));
    }

    public static function flushThresholdDataProvider(): iterable
    {
        yield 'default' => [
            [],
            [1000, 1000],
            [1000, 1000, 501],
        ];

        yield 'lower than the envelope limit' => [
            ['span_flush_threshold' => 800],
            [800, 800, 800],
            [800, 800, 800, 101],
        ];

        yield 'higher than the envelope limit' => [
            ['span_flush_threshold' => 2200],
            [1000, 1000, 200],
            [1000, 1000, 200, 301],
        ];
    }

    public function testSegmentOnlySendsTheSpansOfItsTrace(): void
    {
        $segmentA = $this->createSegment();
        $segmentB = $this->createSegment();
        $childA = $this->createChild($segmentA);
        $childB = $this->createChild($segmentB);

        $this->aggregator->add($childA, $this->client);
        $this->aggregator->add($childB, $this->client);
        $this->aggregator->add($segmentA, $this->client);

        $this->assertSame([[$childA->getSpanId(), $segmentA->getSpanId()]], $this->getSentSpanIds());

        $this->aggregator->flush();

        $this->assertSame([[$childA->getSpanId(), $segmentA->getSpanId()], [$childB->getSpanId()]], $this->getSentSpanIds());
    }

    public function testSpansAreSentByTheClientTheyWereAddedFor(): void
    {
        $segment = $this->createSegment();
        $spanIds = [];
        $sentSpanIds = [];

        foreach (['a', 'b'] as $name) {
            $client = $this->createMock(ClientInterface::class);
            $client->method('getOptions')
                ->willReturn(new Options());
            $client->expects($this->once())
                ->method('captureEvent')
                ->willReturnCallback(static function (Event $event) use (&$sentSpanIds, $name) {
                    $sentSpanIds[$name] = self::getSpanIds($event);

                    return null;
                });

            $child = $this->createChild($segment);
            $spanIds[$name] = [$child->getSpanId()];
            $this->aggregator->add($child, $client);
        }

        $this->aggregator->flush();

        $this->assertSame($spanIds, $sentSpanIds);
    }

    public function testAddSetsCommonAttributes(): void
    {
        $client = new Client(new Options([
            'release' => '1.0.0',
            'environment' => 'test',
            'server_name' => 'web-1',
        ]), StubTransport::getInstance(), 'sentry.php.test', '1.2.3');

        SentrySdk::getIsolationScope()->setUser(['id' => 42, 'email' => 'foo@example.com', 'username' => 'foo', 'ip_address' => '127.0.0.1']);

        $segment = new StreamedSpan('/users/1', TraceId::generate());
        $child = new StreamedSpan('SELECT', $segment->getTraceId(), [], $segment->getSpanId(), $segment);

        $segment->setName('GET /users/{id}');
        $child->end();
        $this->aggregator->add($child, $client);
        $segment->end();
        $this->aggregator->add($segment, $client);

        $this->assertCount(1, StubTransport::$events);

        $spans = StubTransport::$events[0]->getStreamedSpans();
        $expectedAttributes = [
            'sentry.origin' => 'manual',
            'sentry.trace_lifecycle' => 'stream',
            'sentry.segment.id' => (string) $segment->getSpanId(),
            'sentry.segment.name' => 'GET /users/{id}',
            'sentry.platform' => 'php',
            'sentry.sdk.name' => 'sentry.php.test',
            'sentry.sdk.version' => '1.2.3',
            'sentry.release' => '1.0.0',
            'sentry.environment' => 'test',
            'server.address' => 'web-1',
            'process.runtime.name' => 'php',
            'process.runtime.version' => PHPVersion::parseVersion(),
            'runtime.sapi' => \PHP_SAPI,
            'os.name' => php_uname('s'),
            'user.id' => '42',
            'user.email' => 'foo@example.com',
            'user.name' => 'foo',
            'user.ip_address' => '127.0.0.1',
        ];
        $expectedSegmentAttributes = [
            'sentry.segment.name.source' => 'custom',
            'os.version' => php_uname('r'),
            'os.build_id' => php_uname('v'),
            'os.kernel_version' => php_uname('a'),
        ];

        $this->assertCount(2, $spans);
        $this->assertSame('SELECT', $spans[0]->getName());
        $this->assertEquals($expectedAttributes, $spans[0]->getAttributes()->toSimpleArray());
        $this->assertSame('GET /users/{id}', $spans[1]->getName());
        $this->assertEquals($expectedAttributes + $expectedSegmentAttributes, $spans[1]->getAttributes()->toSimpleArray());
    }

    /**
     * @dataProvider disabledEnvironmentIntegrationDataProvider
     *
     * @param array<string, mixed> $options
     */
    public function testAddOmitsRuntimeAndOsAttributesWhenEnvironmentIntegrationIsDisabled(array $options): void
    {
        $client = new Client(new Options($options), StubTransport::getInstance());

        $segment = new StreamedSpan('GET /users', TraceId::generate());
        $child = new StreamedSpan('SELECT', $segment->getTraceId(), [], $segment->getSpanId(), $segment);

        $child->end();
        $this->aggregator->add($child, $client);
        $segment->end();
        $this->aggregator->add($segment, $client);

        $this->assertCount(1, StubTransport::$events);

        $spans = StubTransport::$events[0]->getStreamedSpans();
        $this->assertCount(2, $spans);

        foreach ($spans as $sentSpan) {
            $attributes = $sentSpan->getAttributes()->toSimpleArray();

            foreach (['process.runtime.name', 'process.runtime.version', 'runtime.sapi', 'os.name', 'os.version', 'os.build_id', 'os.kernel_version'] as $key) {
                $this->assertArrayNotHasKey($key, $attributes);
            }
        }
    }

    public static function disabledEnvironmentIntegrationDataProvider(): iterable
    {
        yield 'default integrations disabled' => [
            ['default_integrations' => false],
        ];

        yield 'EnvironmentIntegration removed via callback' => [
            [
                'integrations' => static function (array $integrations): array {
                    return array_values(array_filter($integrations, static function (IntegrationInterface $integration): bool {
                        return !$integration instanceof EnvironmentIntegration;
                    }));
                },
            ],
        ];
    }

    public function testAddKeepsExplicitRuntimeAndOsAttributes(): void
    {
        $attributes = [
            'process.runtime.name' => 'custom-php',
            'os.name' => 'CustomOS',
            'os.build_id' => 'custom-build',
        ];
        $segment = new StreamedSpan('GET /users', TraceId::generate(), $attributes);

        $segment->end();
        $this->aggregator->add($segment, $this->client);

        $sentAttributes = StubTransport::$events[0]->getStreamedSpans()[0]->getAttributes()->toSimpleArray();

        $this->assertSame($attributes, array_intersect_key($sentAttributes, $attributes));
        $this->assertSame(PHPVersion::parseVersion(), $sentAttributes['process.runtime.version']);
        $this->assertSame(php_uname('r'), $sentAttributes['os.version']);
    }

    public function testAddSetsRequestAttributes(): void
    {
        $request = new ServerRequest('GET', 'https://www.example.com/users', ['User-Agent' => 'Mozilla/5.0'], null, '1.1', ['REMOTE_ADDR' => '127.0.0.1']);
        $fetcher = $this->createMock(RequestFetcherInterface::class);
        $fetcher->method('fetchRequest')->willReturn($request);

        $options = new Options(['integrations' => [new RequestIntegration($fetcher)]]);
        $client = new Client($options, StubTransport::getInstance());

        $segment = new StreamedSpan('GET /users', TraceId::generate());
        $child = new StreamedSpan('SELECT', $segment->getTraceId(), [], $segment->getSpanId(), $segment);

        $child->end();
        $this->aggregator->add($child, $client);
        $segment->end();
        $this->aggregator->add($segment, $client);

        $envelope = (new PayloadSerializer($options))->serialize(StubTransport::$events[0]);
        [$sentChild, $sentSegment] = json_decode(explode("\n", $envelope)[2], true)['items'];

        foreach ([$sentChild, $sentSegment] as $span) {
            $this->assertSame(['type' => 'string', 'value' => 'Mozilla/5.0'], $span['attributes']['user_agent.original']);
            $this->assertSame(['type' => 'string', 'value' => '127.0.0.1'], $span['attributes']['user.ip_address']);
            $this->assertSame(['type' => 'boolean', 'value' => true], $span['attributes']['sentry.is_localhost']);
        }

        $this->assertSame(['type' => 'string', 'value' => 'GET'], $sentSegment['attributes']['http.request.method']);
        $this->assertSame(['type' => 'array', 'value' => ['www.example.com']], $sentSegment['attributes']['http.request.header.host']);

        foreach (['http.request.method', 'url.full', 'client.address', 'http.request.header.host'] as $key) {
            $this->assertArrayNotHasKey($key, $sentChild['attributes']);
        }
    }

    public function testAddKeepsExplicitRequestAndScopeUserAttributes(): void
    {
        $request = (new ServerRequest(
            'POST',
            'https://automatic.example/users?q=1',
            [
                'User-Agent' => 'AutomaticAgent/1.0',
            ],
            null,
            '1.1',
            ['REMOTE_ADDR' => '127.0.0.1']
        ))->withCookieParams(['theme' => 'dark']);

        $fetcher = $this->createMock(RequestFetcherInterface::class);
        $fetcher->method('fetchRequest')->willReturn($request);

        $client = new Client(new Options([
            'integrations' => [new RequestIntegration($fetcher)],
        ]), StubTransport::getInstance());

        SentrySdk::getIsolationScope()->setUser(['ip_address' => '10.0.0.1']);

        $segment = new StreamedSpan('POST /users', TraceId::generate(), [
            'http.request.method' => 'PUT',
            'url.full' => 'https://manual.example/users',
            'client.address' => '10.0.0.2',
            'http.request.header.host' => 'manual.example',
            'sentry.is_localhost' => false,
        ]);
        $segment->end();
        $this->aggregator->add($segment, $client);

        $attributes = StubTransport::$events[0]->getStreamedSpans()[0]->getAttributes()->toSimpleArray();

        $this->assertSame('PUT', $attributes['http.request.method']);
        $this->assertSame('https://manual.example/users', $attributes['url.full']);
        $this->assertSame('10.0.0.1', $attributes['user.ip_address']);
        $this->assertSame('10.0.0.2', $attributes['client.address']);
        $this->assertSame('manual.example', $attributes['http.request.header.host']);
        $this->assertFalse($attributes['sentry.is_localhost']);
        $this->assertSame('q=1', $attributes['url.query']);
        $this->assertSame('AutomaticAgent/1.0', $attributes['user_agent.original']);
        $this->assertSame(['theme=dark'], $attributes['http.request.header.cookie']);
    }

    public function testAddKeepsExplicitAttributesAndOmitsEmptyOnes(): void
    {
        $client = new Client(new Options(['release' => null, 'server_name' => 'web-1']), StubTransport::getInstance());
        SentrySdk::getGlobalScope()->setUser(['email' => 'foo@example.com', 'username' => 'foo']);

        $span = new StreamedSpan('GET /users', TraceId::generate(), [
            'server.address' => 'example.com',
            'sentry.segment.id' => 'invalid',
            'sentry.segment.name.source' => 'route',
            'user.email' => 'bar@example.com',
        ]);
        $span->end();
        $this->aggregator->add($span, $client);

        $attributes = StubTransport::$events[0]->getStreamedSpans()[0]->getAttributes()->toSimpleArray();

        $this->assertSame('example.com', $attributes['server.address']);
        $this->assertSame((string) $span->getSpanId(), $attributes['sentry.segment.id']);
        $this->assertSame('route', $attributes['sentry.segment.name.source']);
        $this->assertSame('bar@example.com', $attributes['user.email']);
        $this->assertSame(Event::DEFAULT_ENVIRONMENT, $attributes['sentry.environment']);
        $this->assertArrayNotHasKey('sentry.release', $attributes);
        $this->assertSame('foo', $attributes['user.name']);
        $this->assertArrayNotHasKey('user.id', $attributes);
        $this->assertArrayNotHasKey('user.ip_address', $attributes);
    }

    public function testChangesAfterAddAreNotSent(): void
    {
        $segment = new StreamedSpan('job', TraceId::generate());
        $child = new StreamedSpan('SELECT', $segment->getTraceId(), ['foo' => 'bar'], $segment->getSpanId(), $segment);
        $child->end();
        $this->aggregator->add($child, $this->client);

        $child->setName('changed')->setAttribute('foo', 'changed');
        $this->assertNull($child->getAttributes()->get('sentry.segment.id'));

        $this->aggregator->flush();

        $sentSpan = StubTransport::$events[0]->getStreamedSpans()[0];

        $this->assertSame('SELECT', $sentSpan->getName());
        $this->assertSame('bar', $sentSpan->getAttributes()->toSimpleArray()['foo']);
        $this->assertSame($segment, $sentSpan->getSegment());
    }

    public function testUserResolverCanAddSpans(): void
    {
        $sentSpans = [];
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn(new Options(['span_flush_threshold' => 1]));
        $client->method('captureEvent')
            ->willReturnCallback(static function (Event $event) use (&$sentSpans) {
                $sentSpans[] = $event->getStreamedSpans()[0];

                return null;
            });

        $segment = $this->createSegment();
        $child = $this->createChild($segment);
        $resolverChild = $this->createChild($segment);

        SentrySdk::getIsolationScope()->setUserResolver(function () use ($resolverChild, $client): UserDataBag {
            $this->aggregator->add($resolverChild, $client);

            return new UserDataBag('42');
        });

        $this->aggregator->add($child, $client);

        $this->assertCount(2, $sentSpans);
        $this->assertSame($resolverChild->getSpanId(), $sentSpans[0]->getSpanId());
        $this->assertSame($child->getSpanId(), $sentSpans[1]->getSpanId());
        $this->assertSame('42', $sentSpans[1]->getAttributes()->toSimpleArray()['user.id']);
    }

    public function testEarlyAndLateFlushesCarryFrozenSegmentDynamicSamplingContext(): void
    {
        $options = new Options([
            'dsn' => 'http://public@o1.example.com/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'span_flush_threshold' => 2,
        ]);
        $client = new Client($options, StubTransport::getInstance());

        $traceId = new TraceId('566e3688a61d4bc888951642d6f14a19');
        $segment = (new StreamedSpan('/users/1', $traceId, ['sentry.segment.name.source' => 'url']))
            ->setSamplingMetadata(0.5, 0.25);

        $child1 = $this->createChild($segment);
        $this->aggregator->add($child1, $client);
        $this->assertCount(0, StubTransport::$events);

        // Updating the segment name before the first flush is reflected in the frozen DSC
        $segment->setName('GET /users/{id}')->setAttribute('sentry.segment.name.source', 'route');

        $child2 = $this->createChild($segment);
        $this->aggregator->add($child2, $client);
        $this->assertCount(1, StubTransport::$events);

        // Renaming after the first flush must not mutate the already-frozen DSC
        $segment->setName('GET /renamed-after-flush');
        $segment->end();
        $this->aggregator->add($segment, $client);
        $this->assertCount(2, StubTransport::$events);

        // A child that finishes after its segment also receives the exact same frozen DSC
        $lateChild = $this->createChild($segment);
        $this->aggregator->add($lateChild, $client);
        $this->aggregator->flush();
        $this->assertCount(3, StubTransport::$events);

        $expectedTraceHeader = [
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'sample_rate' => '0.5',
            'transaction' => 'GET /users/{id}',
            'public_key' => 'public',
            'org_id' => '1',
            'release' => '1.0.0',
            'environment' => 'test',
            'sampled' => 'true',
            'sample_rand' => '0.25',
        ];

        $serializer = new PayloadSerializer($options);
        foreach (StubTransport::$events as $event) {
            $dsc = $event->getSdkMetadata('dynamic_sampling_context');
            $this->assertInstanceOf(DynamicSamplingContext::class, $dsc);
            $this->assertTrue($dsc->isFrozen());
            $this->assertSame($expectedTraceHeader, $dsc->getEntries());

            $envelope = $serializer->serialize($event);
            $header = json_decode(explode("\n", $envelope, 2)[0], true);
            $this->assertSame($expectedTraceHeader, $header['trace']);
        }
    }

    public function testBeforeSendSpanCanModifyNameAndAttributesIncludingCommonAttributes(): void
    {
        $returnedSpan = null;
        $seenAttributes = null;

        $client = new Client(new Options([
            'release' => '1.0.0',
            'environment' => 'test',
            'server_name' => 'web-1',
            'before_send_span' => static function (StreamedSpan $span) use (&$returnedSpan, &$seenAttributes): StreamedSpan {
                $seenAttributes = $span->getAttributes()->toSimpleArray();
                $returnedSpan = $span
                    ->setName('GET /users/{id}')
                    ->setAttribute('secret', '[Filtered]')
                    ->setAttribute('added', true)
                    ->removeAttribute('server.address')
                    ->removeAttribute('user.email');

                return $returnedSpan;
            },
        ]), StubTransport::getInstance());

        SentrySdk::getIsolationScope()->setUser(['id' => '42', 'email' => 'secret@example.com']);

        $span = new StreamedSpan('GET /users/42', TraceId::generate(), ['secret' => 'token']);
        $span->end();

        $this->aggregator->add($span, $client);

        // Mutating the span after before_send_span returned must not change the sent span
        $this->assertNotNull($returnedSpan);
        $returnedSpan->setName('mutated-later')->setAttribute('added', false);

        // Original caller span must remain untouched
        $this->assertSame('GET /users/42', $span->getName());
        $this->assertSame('token', $span->getAttributes()->toSimpleArray()['secret']);

        // Common attributes were already present when before_send_span ran
        $this->assertIsArray($seenAttributes);
        $this->assertSame('1.0.0', $seenAttributes['sentry.release']);
        $this->assertSame('web-1', $seenAttributes['server.address']);
        $this->assertSame('secret@example.com', $seenAttributes['user.email']);
        $this->assertSame((string) $span->getSpanId(), $seenAttributes['sentry.segment.id']);

        $this->assertCount(1, StubTransport::$events);
        $sentSpan = StubTransport::$events[0]->getStreamedSpans()[0];
        $sentAttributes = $sentSpan->getAttributes()->toSimpleArray();

        $this->assertSame('GET /users/{id}', $sentSpan->getName());
        $this->assertSame('[Filtered]', $sentAttributes['secret']);
        $this->assertTrue($sentAttributes['added']);
        $this->assertSame('42', $sentAttributes['user.id']);
        $this->assertArrayNotHasKey('server.address', $sentAttributes);
        $this->assertArrayNotHasKey('user.email', $sentAttributes);
    }

    public function testBeforeSendSpanUsesOnlyNameAndAttributesOfReturnedSpan(): void
    {
        $traceId = TraceId::generate();
        $parentSpanId = SpanId::generate();
        $segment = new StreamedSpan('segment', $traceId, [], null, null, 1598660000.0);

        $child = new StreamedSpan('original-child', $traceId, ['foo' => 'bar'], $parentSpanId, $segment, 1598660001.0);
        $child->end(1598660002.0);
        $segment->end(1598660003.0);

        $client = new Client(new Options([
            'before_send_span' => static function (StreamedSpan $span): StreamedSpan {
                if ($span->getName() === 'original-child') {
                    return $span
                        ->setName('scrubbed-child')
                        ->setStatus(StreamedSpanStatus::error())
                        ->setAttribute('foo', 'scrubbed');
                }

                // Returning a completely new StreamedSpan must only apply its name and attributes
                return (new StreamedSpan('replaced-segment', TraceId::generate(), ['only' => 'this'], SpanId::generate(), null, 1000.0))
                    ->setStatus(StreamedSpanStatus::error());
            },
        ]), StubTransport::getInstance());

        $this->aggregator->add($child, $client);
        $this->aggregator->add($segment, $client);

        $this->assertCount(1, StubTransport::$events);
        [$sentChild, $sentSegment] = StubTransport::$events[0]->getStreamedSpans();

        $this->assertSame('scrubbed-child', $sentChild->getName());
        $this->assertSame('scrubbed', $sentChild->getAttributes()->toSimpleArray()['foo']);
        $this->assertSame($traceId, $sentChild->getTraceId());
        $this->assertSame($child->getSpanId(), $sentChild->getSpanId());
        $this->assertSame($parentSpanId, $sentChild->getParentSpanId());
        $this->assertSame(StreamedSpanStatus::ok(), $sentChild->getStatus());
        $this->assertSame(1598660001.0, $sentChild->getStartTimestamp());
        $this->assertSame(1598660002.0, $sentChild->getEndTimestamp());

        $this->assertSame('replaced-segment', $sentSegment->getName());
        $this->assertSame('this', $sentSegment->getAttributes()->toSimpleArray()['only']);
        $this->assertSame($traceId, $sentSegment->getTraceId());
        $this->assertSame($segment->getSpanId(), $sentSegment->getSpanId());
        $this->assertNull($sentSegment->getParentSpanId());
        $this->assertTrue($sentSegment->isSegment());
        $this->assertSame(StreamedSpanStatus::ok(), $sentSegment->getStatus());
        $this->assertSame(1598660000.0, $sentSegment->getStartTimestamp());
        $this->assertSame(1598660003.0, $sentSegment->getEndTimestamp());
    }

    /**
     * @dataProvider invalidBeforeSendSpanReturnDataProvider
     *
     * @param mixed $returnValue
     */
    public function testBeforeSendSpanInvalidReturnKeepsOriginalSpanAndLogsWarning($returnValue): void
    {
        $client = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'logger' => StubLogger::getInstance(),
            'send_client_reports' => true,
            'before_send_span' => static function (StreamedSpan $span) use ($returnValue) {
                $span->setName('mutated-before-invalid-return')->setAttribute('foo', 'mutated');

                return $returnValue;
            },
        ]), StubTransport::getInstance());

        $span = new StreamedSpan('GET /users', TraceId::generate(), ['foo' => 'bar']);
        $span->end();

        $this->aggregator->add($span, $client);

        $this->assertCount(1, StubTransport::$events);
        $sentSpan = StubTransport::$events[0]->getStreamedSpans()[0];
        $this->assertSame('GET /users', $sentSpan->getName());
        $this->assertSame('bar', $sentSpan->getAttributes()->toSimpleArray()['foo']);
        $this->assertClientReports([], $client);
        $this->assertSame([[
            'level' => 'warning',
            'message' => 'The "before_send_span" callback must return a StreamedSpan instance; spans cannot be dropped here. Use "ignore_spans" instead. Keeping the original span.',
            'context' => [],
        ]], StubLogger::$logs);
    }

    public static function invalidBeforeSendSpanReturnDataProvider(): iterable
    {
        yield 'null' => [null];
        yield 'string' => ['invalid'];
        yield 'no-op span' => [new NoOpStreamedSpan()];
    }

    public function testBeforeSendSpanExceptionKeepsOriginalSpanAndLogsError(): void
    {
        $client = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'logger' => StubLogger::getInstance(),
            'send_client_reports' => true,
            'before_send_span' => static function (StreamedSpan $span): StreamedSpan {
                $span->setName('mutated-before-throw')->setAttribute('foo', 'mutated');

                throw new \RuntimeException('boom');
            },
        ]), StubTransport::getInstance());

        $span = new StreamedSpan('GET /users', TraceId::generate(), ['foo' => 'bar']);
        $span->end();

        $this->aggregator->add($span, $client);

        $this->assertCount(1, StubTransport::$events);
        $sentSpan = StubTransport::$events[0]->getStreamedSpans()[0];
        $this->assertSame('GET /users', $sentSpan->getName());
        $this->assertSame('bar', $sentSpan->getAttributes()->toSimpleArray()['foo']);
        $this->assertClientReports([], $client);
        $this->assertSame([[
            'level' => 'error',
            'message' => 'The "before_send_span" callback failed with exception: "boom".',
            'context' => [],
        ]], StubLogger::$logs);
    }

    public function testBeforeSendSpanRethrowsCancellation(): void
    {
        $cancellation = new \RuntimeException('Request canceled');
        SentrySdk::setCancellationDetector(static function (\Throwable $exception) use ($cancellation): bool {
            return $exception === $cancellation;
        });

        $client = new Client(new Options([
            'before_send_span' => static function () use ($cancellation): StreamedSpan {
                throw $cancellation;
            },
        ]), StubTransport::getInstance());

        $span = new StreamedSpan('GET /users', TraceId::generate());
        $span->end();

        try {
            $this->aggregator->add($span, $client);
            $this->fail('Expected the cancellation exception to propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame([], StubTransport::$events);
    }

    public function testFlushInTheBeforeSendSpanCallbackSendsEverySpanOnce(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'before_send_span' => static function (StreamedSpan $span): StreamedSpan {
                SentrySdk::flush();

                return $span;
            },
        ]), StubTransport::getInstance()));

        $segment = SpanSampler::startSpan('segment');
        SpanSampler::startSpan('first child')->end();
        SpanSampler::startSpan('second child')->end();
        $segment->end();
        SentrySdk::flush();

        $names = [];
        foreach (StubTransport::$events as $event) {
            foreach ($event->getStreamedSpans() as $span) {
                $names[] = $span->getName();
            }
        }

        $this->assertSame(['first child', 'second child', 'segment'], $names);
    }

    public function testBeforeSendSpanDoesNotRunForUnsampledOrIgnoredSpans(): void
    {
        $calledFor = [];
        $client = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'ignore_spans' => ['GET /health'],
            'before_send_span' => static function (StreamedSpan $span) use (&$calledFor): StreamedSpan {
                $calledFor[] = $span->getName();

                return $span->setName('scrubbed:' . $span->getName());
            },
        ]), StubTransport::getInstance());

        SentrySdk::init($client);

        $ignored = SpanSampler::startSpan('GET /health');
        $ignored->end();

        $sampled = SpanSampler::startSpan('GET /users');
        $sampled->end();

        $this->assertSame(['GET /users'], $calledFor);
        $this->assertCount(1, StubTransport::$events);
        $this->assertSame('scrubbed:GET /users', StubTransport::$events[0]->getStreamedSpans()[0]->getName());
    }

    public function testSpansStartedInTheBeforeSendSpanCallbackAreNotRecorded(): void
    {
        $innerSpans = [];

        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'before_send_span' => static function (StreamedSpan $span) use (&$innerSpans): StreamedSpan {
                $innerSpans[] = startSpan('inner');

                return $span;
            },
        ]), StubTransport::getInstance()));

        startSpan('first')->end();
        startSpan('second')->end();

        $this->assertCount(2, $innerSpans);
        $this->assertContainsOnlyInstancesOf(NoOpStreamedSpan::class, $innerSpans);
        $this->assertNull(getCurrentSpan());
        $this->assertCount(2, StubTransport::$events);
    }

    public function testOpenSpansThatEndInTheBeforeSendSpanCallbackAreSent(): void
    {
        $openSpan = null;
        $innerSpans = [];

        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'before_send_span' => static function (StreamedSpan $span) use (&$openSpan, &$innerSpans): StreamedSpan {
                if ($span->getName() === 'child') {
                    $openSpan->end();
                    $innerSpans[] = startSpan('inner');
                }

                return $span->setAttribute('scrubbed', true);
            },
        ]), StubTransport::getInstance()));

        $segment = startSpan('segment');
        $openSpan = startSpan('open', [], false, false);
        startSpan('child')->end();
        $segment->end();

        $this->assertContainsOnlyInstancesOf(NoOpStreamedSpan::class, $innerSpans);
        $this->assertCount(1, StubTransport::$events);

        $names = [];
        foreach (StubTransport::$events[0]->getStreamedSpans() as $span) {
            $names[] = $span->getName();
            $this->assertTrue($span->getAttributes()->toSimpleArray()['scrubbed']);
        }

        $this->assertSame(['open', 'child', 'segment'], $names);
    }

    public function testSpansAreRecordedAfterTheBeforeSendSpanCallbackThrows(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'before_send_span' => static function (): StreamedSpan {
                throw new \RuntimeException('failed');
            },
        ]), StubTransport::getInstance()));

        startSpan('first')->end();
        startSpan('second')->end();

        $this->assertCount(2, StubTransport::$events);
    }

    public function testEstimateSpanSizeTracksAllAttributeTypesAndApproximatesWireSize(): void
    {
        $span = new StreamedSpan('GET /items', TraceId::generate(), [
            'str' => str_repeat('a', 10000),
            'bool' => true,
            'int' => 123456,
            'float' => 12.345,
            'strings' => ['alpha', 'beta', str_repeat('b', 1000)],
            'bools' => [true, false],
            'numbers' => [1, 2.5, 3],
            'empty' => [],
            'null' => null,
        ]);
        $span->setAttribute('404', true);
        $span->end();

        $estimatedSize = SpanBuffer::estimateSpanSize($span);
        $serialized = explode("\n", SpansItem::toEnvelopeItem(Event::createSpans()->setStreamedSpans([$span])))[1];
        $actualSize = \strlen($serialized);

        $this->assertGreaterThan(11000, $estimatedSize);
        $this->assertEqualsWithDelta($actualSize, $estimatedSize, $actualSize * 0.05);
    }

    public function testBufferDrainResetsEstimatedSize(): void
    {
        $segment = $this->createSegment();
        $buffer = new SpanBuffer($this->client, $segment);

        $this->assertSame(0, $buffer->getEstimatedSize());

        $child = new StreamedSpan('SELECT', $segment->getTraceId(), ['payload' => str_repeat('x', 2000)], $segment->getSpanId(), $segment);
        $child->end();

        $buffer->add($child);

        $this->assertGreaterThan(2000, $buffer->getEstimatedSize());

        $drained = $buffer->drain();

        $this->assertCount(1, $drained);
        $this->assertSame(0, $buffer->getEstimatedSize());
    }

    public function testBufferFlushesEarlyAtDefaultFiveMegabyteLimit(): void
    {
        $segment = $this->createSegment();
        $twoMegabytes = str_repeat('a', 2 * 1024 * 1024);

        $child1 = new StreamedSpan('chunk-1', $segment->getTraceId(), ['data' => $twoMegabytes], $segment->getSpanId(), $segment);
        $child1->end();
        $child2 = new StreamedSpan('chunk-2', $segment->getTraceId(), ['data' => $twoMegabytes], $segment->getSpanId(), $segment);
        $child2->end();
        $child3 = new StreamedSpan('chunk-3', $segment->getTraceId(), ['data' => $twoMegabytes], $segment->getSpanId(), $segment);
        $child3->end();

        $this->aggregator->add($child1, $this->client);
        $this->assertSame([], $this->getSentSpanIds());

        $this->aggregator->add($child2, $this->client);
        $this->assertSame([], $this->getSentSpanIds());

        $this->aggregator->add($child3, $this->client);
        $this->assertSame([[$child1->getSpanId(), $child2->getSpanId(), $child3->getSpanId()]], $this->getSentSpanIds());

        $this->aggregator->add($segment, $this->client);
        $this->assertSame([
            [$child1->getSpanId(), $child2->getSpanId(), $child3->getSpanId()],
            [$segment->getSpanId()],
        ], $this->getSentSpanIds());
    }

    public function testBeforeSendSpanChangesAreReflectedInSizeLimit(): void
    {
        $segment = $this->createSegment();

        $shrinkingClient = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'before_send_span' => static function (StreamedSpan $span): StreamedSpan {
                return $span->removeAttribute('large');
            },
        ]), StubTransport::getInstance());

        $scrubbedChild = new StreamedSpan('scrubbed', $segment->getTraceId(), ['large' => str_repeat('x', 6 * 1024 * 1024)], $segment->getSpanId(), $segment);
        $scrubbedChild->end();

        $this->aggregator->add($scrubbedChild, $shrinkingClient);
        $this->assertSame([], $this->getSentSpanIds());

        $growingClient = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'before_send_span' => static function (StreamedSpan $span): StreamedSpan {
                return $span->setAttribute('added', str_repeat('y', 6 * 1024 * 1024));
            },
        ]), StubTransport::getInstance());

        $grownChild = $this->createChild($segment);

        $this->aggregator->add($grownChild, $growingClient);
        $this->assertSame([[$grownChild->getSpanId()]], $this->getSentSpanIds());
    }

    private function createSegment(): StreamedSpan
    {
        $segment = new StreamedSpan('job', TraceId::generate());
        $segment->end();

        return $segment;
    }

    private function createChild(StreamedSpan $segment): StreamedSpan
    {
        $child = new StreamedSpan('SELECT', $segment->getTraceId(), [], $segment->getSpanId(), $segment);
        $child->end();

        return $child;
    }

    /**
     * @return SpanId[][]
     */
    private function getSentSpanIds(): array
    {
        return array_map([self::class, 'getSpanIds'], StubTransport::$events);
    }

    /**
     * @return SpanId[]
     */
    private static function getSpanIds(Event $event): array
    {
        return array_map(static function (StreamedSpan $span): SpanId {
            return $span->getSpanId();
        }, $event->getStreamedSpans());
    }
}
