<?php

declare(strict_types=1);

namespace Sentry\Tests\Tracing;

use PHPUnit\Framework\TestCase;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Serializer\PayloadSerializer;
use Sentry\Tests\StubTransport;
use Sentry\Tracing\DynamicSamplingContext;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\SpansAggregator;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\TraceId;
use Sentry\UserDataBag;

final class SpansAggregatorTest extends TestCase
{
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
            'user.id' => '42',
            'user.email' => 'foo@example.com',
            'user.name' => 'foo',
            'user.ip_address' => '127.0.0.1',
        ];

        $this->assertCount(2, $spans);
        $this->assertSame('SELECT', $spans[0]->getName());
        $this->assertEquals($expectedAttributes, $spans[0]->getAttributes()->toSimpleArray());
        $this->assertSame('GET /users/{id}', $spans[1]->getName());
        $this->assertEquals($expectedAttributes + ['sentry.segment.name.source' => 'custom'], $spans[1]->getAttributes()->toSimpleArray());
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
