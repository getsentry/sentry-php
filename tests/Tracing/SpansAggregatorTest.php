<?php

declare(strict_types=1);

namespace Sentry\Tests\Tracing;

use PHPUnit\Framework\TestCase;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\Options;
use Sentry\Tests\StubTransport;
use Sentry\Tracing\SpansAggregator;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\TraceId;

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
        $this->assertSame([], $this->getSentSpans());

        $this->aggregator->add($segment, $this->client);
        $this->assertSame([[$child, $segment]], $this->getSentSpans());

        // A child can end after its segment
        $lateChild = $this->createChild($segment);
        $this->aggregator->add($lateChild, $this->client);
        $this->aggregator->flush();

        $this->assertSame([[$child, $segment], [$lateChild]], $this->getSentSpans());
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
        $children = [];

        for ($i = 0; $i < 2500; ++$i) {
            $children[] = $this->createChild($segment);
            $this->aggregator->add($children[$i], $client);
        }

        $this->assertSame($expectedBeforeSegment, array_map('count', $this->getSentSpans()));

        $this->aggregator->add($segment, $client);

        $this->assertSame($expectedAfterSegment, array_map('count', $this->getSentSpans()));
        $this->assertSame(array_merge($children, [$segment]), array_merge(...$this->getSentSpans()));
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

        $this->assertSame([[$childA, $segmentA]], $this->getSentSpans());

        $this->aggregator->flush();

        $this->assertSame([[$childA, $segmentA], [$childB]], $this->getSentSpans());
    }

    public function testSpansAreSentByTheClientTheyWereAddedFor(): void
    {
        $segment = $this->createSegment();
        $spans = [];
        $sentSpans = [];

        foreach (['a', 'b'] as $name) {
            $client = $this->createMock(ClientInterface::class);
            $client->method('getOptions')
                ->willReturn(new Options());
            $client->expects($this->once())
                ->method('captureEvent')
                ->willReturnCallback(static function (Event $event) use (&$sentSpans, $name) {
                    $sentSpans[$name] = $event->getStreamedSpans();

                    return null;
                });

            $spans[$name] = [$this->createChild($segment)];
            $this->aggregator->add($spans[$name][0], $client);
        }

        $this->aggregator->flush();

        $this->assertSame($spans, $sentSpans);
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
     * @return StreamedSpan[][]
     */
    private function getSentSpans(): array
    {
        return array_map(static function (Event $event): array {
            return $event->getStreamedSpans();
        }, StubTransport::$events);
    }
}
