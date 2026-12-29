<?php

declare(strict_types=1);

namespace Sentry\Tests\Tracing;

use PHPUnit\Framework\TestCase;
use Sentry\Attributes\Attribute;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\EventType;
use Sentry\Options;
use Sentry\Profiling\Profiles;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\Tests\ClientReport\ClientReportAssertions;
use Sentry\Tests\StubLogger;
use Sentry\Tests\StubTransport;
use Sentry\Tracing\DynamicSamplingContext;
use Sentry\Tracing\NoOpStreamedSpan;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\SamplingContext;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\SpanSampler;
use Sentry\Tracing\StreamedSpanStatus;
use Sentry\Tracing\TraceId;
use Sentry\Tracing\TransactionSource;
use Sentry\UserDataBag;

use function Sentry\continueTrace;
use function Sentry\getBaggage;
use function Sentry\getCurrentSpan;
use function Sentry\getTraceparent;
use function Sentry\withIsolationScope;

final class SpanSamplerTest extends TestCase
{
    use ClientReportAssertions;

    protected function setUp(): void
    {
        StubLogger::$logs = [];
        StubTransport::$events = [];
    }

    public function testReturnsNoOpSpanWithoutClient(): void
    {
        $span = SpanSampler::startSpan('job');
        $span->end();

        $this->assertInstanceOf(NoOpStreamedSpan::class, $span);
        $this->assertSame([], StubLogger::$logs);
        $this->assertSame([], StubTransport::$events);
    }

    public function testReturnsNoOpSpanAndLogsWarningInStaticMode(): void
    {
        $samplerInvoked = false;
        $client = new Client(new Options([
            'default_integrations' => false,
            'logger' => StubLogger::getInstance(),
            'send_client_reports' => true,
            'trace_lifecycle' => 'static',
            'traces_sampler' => static function () use (&$samplerInvoked): float {
                $samplerInvoked = true;

                return 1.0;
            },
        ]), StubTransport::getInstance());

        SentrySdk::init($client);
        StubLogger::$logs = [];

        $span = SpanSampler::startSpan('job');
        $span->end();

        $this->assertInstanceOf(NoOpStreamedSpan::class, $span);
        $this->assertFalse($samplerInvoked);
        $this->assertSame([], StubTransport::$events);
        $this->assertClientReports([], $client);
        $this->assertSame([[
            'level' => 'warning',
            'message' => 'startSpan() or withSpan() was called but the "trace_lifecycle" option is set to "static", so no span is created. Use startTransaction() or trace() instead.',
            'context' => [],
        ]], StubLogger::$logs);
    }

    public function testReturnsNoOpSpanWhenTracingIsDisabledInStreamMode(): void
    {
        $client = new Client(new Options([
            'default_integrations' => false,
            'logger' => StubLogger::getInstance(),
            'send_client_reports' => true,
            'trace_lifecycle' => 'stream',
        ]), StubTransport::getInstance());

        SentrySdk::init($client);
        StubLogger::$logs = [];

        $span = SpanSampler::startSpan('job');
        $span->end();

        $this->assertInstanceOf(NoOpStreamedSpan::class, $span);
        $this->assertSame([], StubTransport::$events);
        $this->assertClientReports([], $client);
        $this->assertSame([[
            'level' => 'warning',
            'message' => 'Span "job" was started but tracing is not enabled.',
            'context' => [],
        ]], StubLogger::$logs);
    }

    /**
     * @dataProvider sampleSpanDataProvider
     *
     * @param array<string, mixed> $options
     */
    public function testSampleSpan(array $options, ?PropagationContext $propagationContext, bool $expectedSampled): void
    {
        $client = new Client(new Options(array_merge([
            'trace_lifecycle' => 'stream',
            'send_client_reports' => true,
        ], $options)), StubTransport::getInstance());

        SentrySdk::init($client);

        if ($propagationContext !== null) {
            SentrySdk::getIsolationScope()->setPropagationContext($propagationContext);
        }

        $span = SpanSampler::startSpan('job');

        if ($expectedSampled) {
            $this->assertNotInstanceOf(NoOpStreamedSpan::class, $span);
            $this->assertTrue($span->isSegment());
            $this->assertClientReports([], $client);
        } else {
            $this->assertInstanceOf(NoOpStreamedSpan::class, $span);
            $this->assertClientReports(['span' => ['sample_rate' => 1]], $client);
        }
    }

    public static function sampleSpanDataProvider(): iterable
    {
        yield 'traces_sampler returns float 1.0' => [
            ['traces_sampler' => static function (): float {
                return 1.0;
            }],
            null,
            true,
        ];

        yield 'traces_sampler returns float 0.0' => [
            ['traces_sampler' => static function (): float {
                return 0.0;
            }],
            null,
            false,
        ];

        yield 'traces_sampler returns int 1' => [
            ['traces_sampler' => static function (): int {
                return 1;
            }],
            null,
            true,
        ];

        yield 'traces_sample_rate is float 1.0' => [
            ['traces_sample_rate' => 1.0],
            null,
            true,
        ];

        yield 'traces_sample_rate is float 0.0' => [
            ['traces_sample_rate' => 0.0],
            null,
            false,
        ];

        yield 'sample_rand below traces_sample_rate is sampled' => [
            ['traces_sample_rate' => 0.5],
            PropagationContext::fromDefaults()->setSampleRand(0.49),
            true,
        ];

        yield 'sample_rand equal to traces_sample_rate is not sampled' => [
            ['traces_sample_rate' => 0.5],
            PropagationContext::fromDefaults()->setSampleRand(0.5),
            false,
        ];

        yield 'sample_rand above traces_sample_rate is not sampled' => [
            ['traces_sample_rate' => 0.5],
            PropagationContext::fromDefaults()->setSampleRand(0.51),
            false,
        ];

        yield 'traces_sample_rate 1.0 still samples if sample_rand rounded to 1.0' => [
            ['traces_sample_rate' => 1.0],
            PropagationContext::fromDefaults()->setSampleRand(1.0),
            true,
        ];

        yield 'inherited positive parent decision takes precedence over traces_sample_rate and parent sample_rate' => [
            ['traces_sample_rate' => 0.0],
            PropagationContext::fromDefaults()->setParentSampled(true)->setParentSamplingRate(0.0)->setSampleRand(0.9),
            true,
        ];

        yield 'inherited negative parent decision takes precedence over traces_sample_rate and parent sample_rate' => [
            ['traces_sample_rate' => 1.0],
            PropagationContext::fromDefaults()->setParentSampled(false)->setParentSamplingRate(1.0)->setSampleRand(0.1),
            false,
        ];

        yield 'deferred parent decision uses traces_sample_rate instead of parent sample_rate' => [
            ['traces_sample_rate' => 1.0],
            PropagationContext::fromDefaults()->setParentSampled(null)->setParentSamplingRate(0.0)->setSampleRand(0.5),
            true,
        ];

        yield 'traces_sampler overrides positive parent decision' => [
            ['traces_sampler' => static function (): float {
                return 0.0;
            }],
            PropagationContext::fromDefaults()->setParentSampled(true),
            false,
        ];

        yield 'traces_sampler overrides negative parent decision' => [
            ['traces_sampler' => static function (): float {
                return 1.0;
            }],
            PropagationContext::fromDefaults()->setParentSampled(false),
            true,
        ];

        yield 'traces_sampler returning below zero is invalid' => [
            ['traces_sampler' => static function (): float {
                return -0.1;
            }],
            null,
            false,
        ];

        yield 'traces_sampler returning above one is invalid' => [
            ['traces_sampler' => static function (): float {
                return 1.1;
            }],
            null,
            false,
        ];

        yield 'traces_sampler returning NaN is invalid' => [
            ['traces_sampler' => static function (): float {
                return \NAN;
            }],
            null,
            false,
        ];

        yield 'traces_sampler returning non-numeric value is invalid' => [
            ['traces_sampler' => static function (): string {
                return 'foo';
            }],
            null,
            false,
        ];

        yield 'traces_sampler returning boolean is invalid' => [
            ['traces_sampler' => static function (): bool {
                return true;
            }],
            null,
            false,
        ];

        yield 'traces_sample_rate out of range is invalid' => [
            ['traces_sample_rate' => 1.5],
            null,
            false,
        ];
    }

    public function testTracesSamplerReceivesSamplingContextWithSpanDetails(): void
    {
        $traceId = TraceId::generate();
        $parentSpanId = SpanId::generate();
        $dsc = DynamicSamplingContext::fromHeader('sentry-trace_id=' . (string) $traceId . ',sentry-public_key=public');

        $propagationContext = PropagationContext::fromDefaults();
        $propagationContext->setTraceId($traceId);
        $propagationContext->setParentSpanId($parentSpanId);
        $propagationContext->setParentSampled(true);
        $propagationContext->setParentSamplingRate(0.25);
        $propagationContext->setSampleRand(0.42);
        $propagationContext->setDynamicSamplingContext($dsc);

        $attributes = [
            'sentry.op' => 'http.server',
            'sentry.segment.name.source' => 'route',
            'http.request.method' => 'GET',
        ];
        $capturedContext = null;

        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sampler' => static function (SamplingContext $context) use (&$capturedContext): float {
                $capturedContext = $context;
                $transactionContext = $context->getTransactionContext();
                if ($transactionContext !== null && $transactionContext->getMetadata()->getDynamicSamplingContext() !== null) {
                    $transactionContext->getMetadata()->getDynamicSamplingContext()->set('sample_rate', '0.5', true);
                }

                return 1.0;
            },
        ]), StubTransport::getInstance()));

        SentrySdk::getIsolationScope()->setPropagationContext($propagationContext);

        $span = SpanSampler::startSpan('GET /users', $attributes);

        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $span);
        $this->assertInstanceOf(SamplingContext::class, $capturedContext);
        $this->assertTrue($capturedContext->getParentSampled());
        $this->assertSame(0.42, $capturedContext->getSampleRand());

        $transactionContext = $capturedContext->getTransactionContext();
        $this->assertNotNull($transactionContext);
        $this->assertSame('GET /users', $transactionContext->getName());
        $this->assertSame('http.server', $transactionContext->getOp());
        $this->assertSame(TransactionSource::route(), $transactionContext->getMetadata()->getSource());
        $this->assertSame($attributes, $transactionContext->getData());
        $this->assertSame($traceId, $transactionContext->getTraceId());
        $this->assertSame($parentSpanId, $transactionContext->getParentSpanId());
        $this->assertTrue($transactionContext->getParentSampled());
        $this->assertSame(0.25, $transactionContext->getMetadata()->getParentSamplingRate());
        $this->assertSame(0.42, $transactionContext->getMetadata()->getSampleRand());
        // Mutating the sampling context's DSC must not mutate the scope's propagation context
        $this->assertNull($dsc->get('sample_rate'));
    }

    public function testTracesSamplerUsesFallbackSampleRandAndDefaultSourceForInvalidValues(): void
    {
        $capturedContext = null;

        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sampler' => static function (SamplingContext $context) use (&$capturedContext): float {
                $capturedContext = $context;

                return 0.5;
            },
        ]), StubTransport::getInstance()));

        SentrySdk::getIsolationScope()->getPropagationContext()->setSampleRand(null);

        $span = SpanSampler::startSpan('job', ['sentry.segment.name.source' => 'invalid']);

        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $span);
        $this->assertInstanceOf(SamplingContext::class, $capturedContext);
        $this->assertSame(0.0, $capturedContext->getSampleRand());
        $this->assertNotNull($capturedContext->getTransactionContext());
        $this->assertSame(TransactionSource::custom(), $capturedContext->getTransactionContext()->getMetadata()->getSource());
    }

    public function testTracesSamplerExceptionDropsSpanAndIsLogged(): void
    {
        $client = new Client(new Options([
            'logger' => StubLogger::getInstance(),
            'send_client_reports' => true,
            'trace_lifecycle' => 'stream',
            'traces_sampler' => static function (): float {
                throw new \RuntimeException('sampler failed');
            },
        ]), StubTransport::getInstance());

        SentrySdk::init($client);

        $span = SpanSampler::startSpan('job');

        $this->assertInstanceOf(NoOpStreamedSpan::class, $span);
        $this->assertClientReports(['span' => ['sample_rate' => 1]], $client);
        $this->assertContains([
            'level' => 'error',
            'message' => 'The "traces_sampler" callback failed with exception: "sampler failed".',
            'context' => [],
        ], StubLogger::$logs);
    }

    public function testTracesSamplerExceptionFallsBackToTracesSampleRate(): void
    {
        $client = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'traces_sampler' => static function (): float {
                throw new \RuntimeException('sampler failed');
            },
        ]), StubTransport::getInstance());

        SentrySdk::init($client);

        $span = SpanSampler::startSpan('job');

        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $span);
    }

    public function testTracesSamplerRethrowsCancellationWithoutClientReport(): void
    {
        $cancellation = new \RuntimeException('Request canceled');
        SentrySdk::setCancellationDetector(static function (\Throwable $exception) use ($cancellation): bool {
            return $exception === $cancellation;
        });

        $client = new Client(new Options([
            'send_client_reports' => true,
            'trace_lifecycle' => 'stream',
            'traces_sampler' => static function () use ($cancellation): float {
                throw $cancellation;
            },
        ]), StubTransport::getInstance());

        SentrySdk::init($client);

        try {
            SpanSampler::startSpan('job');
            $this->fail('Expected the cancellation exception to propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertClientReports([], $client);
    }

    public function testInvalidSampleRateLogsWarning(): void
    {
        $client = new Client(new Options([
            'default_integrations' => false,
            'logger' => StubLogger::getInstance(),
            'trace_lifecycle' => 'stream',
            'traces_sampler' => static function (): float {
                return 2.0;
            },
        ]), StubTransport::getInstance());

        SentrySdk::init($client);
        StubLogger::$logs = [];

        $traceId = (string) SentrySdk::getIsolationScope()->getPropagationContext()->getTraceId();
        $span = SpanSampler::startSpan('job');

        $this->assertInstanceOf(NoOpStreamedSpan::class, $span);
        $this->assertSame([[
            'level' => 'warning',
            'message' => \sprintf('Span [%s] was started but not sampled because sample rate (decided by config:traces_sampler) is invalid.', $traceId),
            'context' => [],
        ]], StubLogger::$logs);
    }

    public function testSampledServiceSpanUsesPropagationContextAndSendsOnceOnEnd(): void
    {
        $traceId = TraceId::generate();
        $remoteParentSpanId = SpanId::generate();

        $propagationContext = PropagationContext::fromDefaults();
        $propagationContext->setTraceId($traceId);
        $propagationContext->setParentSpanId($remoteParentSpanId);

        $client = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
        ]), StubTransport::getInstance());

        SentrySdk::init($client);
        SentrySdk::getIsolationScope()->setPropagationContext($propagationContext);

        $span = SpanSampler::startSpan('GET /users', ['http.request.method' => 'GET'], false, true, 1598660001.5);

        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $span);
        $this->assertTrue($span->isSegment());
        $this->assertSame($traceId, $span->getTraceId());
        $this->assertSame($remoteParentSpanId, $span->getParentSpanId());
        $this->assertSame([], StubTransport::$events);

        $span->setStatus(StreamedSpanStatus::error());
        $span->end(1598660002.5);
        // Ending again or mutating afterwards must have no effect
        $span->setName('changed')->setAttribute('http.request.method', 'POST');
        $span->end(1598660009.5);

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];
        $this->assertSame(EventType::spans(), $event->getType());

        $sentSpans = $event->getStreamedSpans();
        $this->assertCount(1, $sentSpans);

        $sentSpan = $sentSpans[0];
        $this->assertSame('GET /users', $sentSpan->getName());
        $this->assertSame($traceId, $sentSpan->getTraceId());
        $this->assertSame($span->getSpanId(), $sentSpan->getSpanId());
        $this->assertSame($remoteParentSpanId, $sentSpan->getParentSpanId());
        $this->assertTrue($sentSpan->isSegment());
        $this->assertSame(StreamedSpanStatus::error(), $sentSpan->getStatus());
        $this->assertSame(1598660001.5, $sentSpan->getStartTimestamp());
        $this->assertSame(1598660002.5, $sentSpan->getEndTimestamp());

        $this->assertSame('GET', $sentSpan->getAttributes()->toSimpleArray()['http.request.method']);
    }

    public function testServiceSpansOnSameScopeSharePropagationContextTraceIdAndSampleRand(): void
    {
        $client = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 0.5,
        ]), StubTransport::getInstance());

        SentrySdk::init($client);
        SentrySdk::getIsolationScope()->getPropagationContext()->setSampleRand(0.25);

        $firstSpan = SpanSampler::startSpan('first');
        $firstSpan->end();
        $secondSpan = SpanSampler::startSpan('second');

        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $firstSpan);
        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $secondSpan);
        $this->assertTrue($secondSpan->isSegment());
        $this->assertSame($firstSpan->getTraceId(), $secondSpan->getTraceId());
        $this->assertFalse($firstSpan->getSpanId()->isEqualTo($secondSpan->getSpanId()));
    }

    public function testSpanUsesItsOwningScopeAndClientWhenEndedElsewhere(): void
    {
        $outerClient = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'release' => 'outer-release',
        ]), StubTransport::getInstance());

        SentrySdk::init($outerClient);
        SentrySdk::getIsolationScope()->setUser(['id' => 'outer-user']);

        $span = SpanSampler::startSpan('outer-job');

        $innerClient = $this->createMock(ClientInterface::class);
        $innerClient->expects($this->never())->method('captureEvent');

        withIsolationScope(static function (IsolationScope $innerScope) use ($span, $innerClient): void {
            $innerScope->setClient($innerClient);
            $innerScope->setUser(['id' => 'inner-user']);

            $span->end();
        });

        $this->assertCount(1, StubTransport::$events);
        $attributes = StubTransport::$events[0]->getStreamedSpans()[0]->getAttributes()->toSimpleArray();
        $this->assertSame('outer-user', $attributes['user.id']);
        $this->assertSame('outer-release', $attributes['sentry.release']);
        $this->assertNotNull(StubTransport::$events[0]->getUser());
        $this->assertSame('outer-user', StubTransport::$events[0]->getUser()->getId());
    }

    public function testChildrenNestAutomaticallyAndFlushWithSegment(): void
    {
        $samplerCalls = 0;
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sampler' => static function () use (&$samplerCalls): float {
                ++$samplerCalls;

                return 1.0;
            },
        ]), StubTransport::getInstance()));

        $scope = SentrySdk::getIsolationScope();
        $this->assertNull($scope->getStreamedSpan());

        $segment = SpanSampler::startSpan('GET /users/1');
        $this->assertSame($segment, $scope->getStreamedSpan());
        $this->assertTrue($segment->isSegment());

        $child = SpanSampler::startSpan('handle', ['sentry.op' => 'function']);
        $this->assertSame($child, $scope->getStreamedSpan());
        $this->assertFalse($child->isSegment());
        $this->assertSame($segment->getTraceId(), $child->getTraceId());
        $this->assertSame($segment->getSpanId(), $child->getParentSpanId());
        $this->assertSame($segment, $child->getSegment());

        $grandchild = SpanSampler::startSpan('SELECT', ['sentry.op' => 'db']);
        $this->assertSame($grandchild, $scope->getStreamedSpan());
        $this->assertFalse($grandchild->isSegment());
        $this->assertSame($segment->getTraceId(), $grandchild->getTraceId());
        $this->assertSame($child->getSpanId(), $grandchild->getParentSpanId());
        $this->assertSame($segment, $grandchild->getSegment());

        // Sampling runs only at the service span boundary
        $this->assertSame(1, $samplerCalls);

        $segment->setName('GET /users/{id}');
        $grandchild->end();
        $this->assertSame($child, $scope->getStreamedSpan());
        $this->assertSame([], StubTransport::$events);

        $child->end();
        $this->assertSame($segment, $scope->getStreamedSpan());
        $this->assertSame([], StubTransport::$events);

        $segment->end();
        $this->assertNull($scope->getStreamedSpan());

        $this->assertCount(1, StubTransport::$events);
        $sentSpans = StubTransport::$events[0]->getStreamedSpans();
        $this->assertCount(3, $sentSpans);
        $this->assertSame([$grandchild->getSpanId(), $child->getSpanId(), $segment->getSpanId()], [
            $sentSpans[0]->getSpanId(),
            $sentSpans[1]->getSpanId(),
            $sentSpans[2]->getSpanId(),
        ]);

        foreach ($sentSpans as $sentSpan) {
            $attributes = $sentSpan->getAttributes()->toSimpleArray();
            $this->assertSame((string) $segment->getSpanId(), $attributes['sentry.segment.id']);
            $this->assertSame('GET /users/{id}', $attributes['sentry.segment.name']);
        }
    }

    public function testInactiveSpansDoNotReplaceActiveSpan(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $scope = SentrySdk::getIsolationScope();
        $segment = SpanSampler::startSpan('GET /users');

        $query = SpanSampler::startSpan('SELECT 1', [], false, false, 1598660001.5);
        $this->assertSame($segment, $scope->getStreamedSpan());
        $this->assertSame($segment->getSpanId(), $query->getParentSpanId());
        $this->assertSame($segment, $query->getSegment());
        $this->assertSame(1598660001.5, $query->getStartTimestamp());

        $query->end(1598660002.0);
        $this->assertSame($segment, $scope->getStreamedSpan());

        $background = SpanSampler::startSpan('background', [], null, false);
        $this->assertSame($segment, $scope->getStreamedSpan());
        $this->assertTrue($background->isSegment());

        $background->end();
        $this->assertSame($segment, $scope->getStreamedSpan());
        $this->assertCount(1, StubTransport::$events);
        // Both segments share the scope's trace ID, so ending background flushes the buffered query along with it
        $this->assertSame([$query->getSpanId(), $background->getSpanId()], [
            StubTransport::$events[0]->getStreamedSpans()[0]->getSpanId(),
            StubTransport::$events[0]->getStreamedSpans()[1]->getSpanId(),
        ]);

        $segment->end();
        $this->assertNull($scope->getStreamedSpan());
        $this->assertCount(2, StubTransport::$events);
        $this->assertSame([$segment->getSpanId()], [
            StubTransport::$events[1]->getStreamedSpans()[0]->getSpanId(),
        ]);
    }

    public function testExplicitNullParentStartsNewServiceSpanAndRestoresPrevious(): void
    {
        $samplerCalls = 0;
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sampler' => static function () use (&$samplerCalls): float {
                ++$samplerCalls;

                return 1.0;
            },
        ]), StubTransport::getInstance()));

        $scope = SentrySdk::getIsolationScope();
        $first = SpanSampler::startSpan('first');
        $second = SpanSampler::startSpan('second', [], null);

        $this->assertSame(2, $samplerCalls);
        $this->assertTrue($second->isSegment());
        $this->assertNull($second->getParentSpanId());
        $this->assertSame($second, $scope->getStreamedSpan());

        $second->end();
        $this->assertSame($first, $scope->getStreamedSpan());
        $this->assertCount(1, StubTransport::$events);
        $this->assertSame($second->getSpanId(), StubTransport::$events[0]->getStreamedSpans()[0]->getSpanId());

        $first->end();
        $this->assertNull($scope->getStreamedSpan());
        $this->assertCount(2, StubTransport::$events);
    }

    public function testExplicitParentRestoresReplacedActiveSpan(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $scope = SentrySdk::getIsolationScope();
        $segment = SpanSampler::startSpan('segment');
        $childA = SpanSampler::startSpan('child-a');
        $childB = SpanSampler::startSpan('child-b', [], $segment, true);

        $this->assertSame($segment->getSpanId(), $childB->getParentSpanId());
        $this->assertSame($segment, $childB->getSegment());
        $this->assertSame($childB, $scope->getStreamedSpan());

        // Ending childB must restore childA (the span it replaced), not segment (its parent)
        $childB->end();
        $this->assertSame($childA, $scope->getStreamedSpan());

        $childA->end();
        $this->assertSame($segment, $scope->getStreamedSpan());

        $segment->end();
        $this->assertNull($scope->getStreamedSpan());
    }

    /**
     * @dataProvider invalidParentSpanDataProvider
     *
     * @param mixed $parentSpan
     */
    public function testInvalidParentSpanThrowsTypeError($parentSpan): void
    {
        $this->expectException(\TypeError::class);

        // @phpstan-ignore-next-line
        SpanSampler::startSpan('job', [], $parentSpan);
    }

    public static function invalidParentSpanDataProvider(): iterable
    {
        yield 'true' => [true];
        yield 'string' => ['invalid'];
        yield 'int' => [123];
        yield 'legacy Span' => [new Span()];
    }

    public function testUnsampledActiveSpanMakesChildrenNoOpAndRestoresScope(): void
    {
        $sampledNames = [];
        $client = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'send_client_reports' => true,
            'traces_sampler' => static function (SamplingContext $context) use (&$sampledNames): float {
                $name = $context->getTransactionContext() !== null ? $context->getTransactionContext()->getName() : '';
                $sampledNames[] = $name;

                return $name === 'GET /health' ? 0.0 : 1.0;
            },
        ]), StubTransport::getInstance());

        SentrySdk::init($client);
        $scope = SentrySdk::getIsolationScope();

        $segment = SpanSampler::startSpan('GET /health');
        $this->assertInstanceOf(NoOpStreamedSpan::class, $segment);
        $this->assertSame($segment, $scope->getStreamedSpan());

        $child = SpanSampler::startSpan('SELECT 1');
        $this->assertInstanceOf(NoOpStreamedSpan::class, $child);
        $this->assertSame($child, $scope->getStreamedSpan());
        $this->assertSame(['GET /health'], $sampledNames);
        $this->assertClientReports(['span' => ['sample_rate' => 2]], $client);

        $child->end();
        $this->assertSame($segment, $scope->getStreamedSpan());

        $segment->end();
        $this->assertNull($scope->getStreamedSpan());

        // Once the unsampled segment ends, a new service span runs sampling again
        $next = SpanSampler::startSpan('GET /users');
        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $next);
        $this->assertSame($next, $scope->getStreamedSpan());
        $this->assertSame(['GET /health', 'GET /users'], $sampledNames);
        $next->end();
    }

    public function testExplicitNoOpParentReturnsNoOpSpanAndRestoresPrevious(): void
    {
        $client = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'send_client_reports' => true,
            'traces_sampler' => static function (SamplingContext $context): float {
                $name = $context->getTransactionContext() !== null ? $context->getTransactionContext()->getName() : '';

                return $name === 'unsampled' ? 0.0 : 1.0;
            },
        ]), StubTransport::getInstance());

        SentrySdk::init($client);
        $scope = SentrySdk::getIsolationScope();

        $active = SpanSampler::startSpan('active');
        $unsampled = SpanSampler::startSpan('unsampled', [], null, false);
        $this->assertInstanceOf(NoOpStreamedSpan::class, $unsampled);
        $this->assertSame($active, $scope->getStreamedSpan());

        $child = SpanSampler::startSpan('child', [], $unsampled, true);
        $this->assertInstanceOf(NoOpStreamedSpan::class, $child);
        $this->assertSame($child, $scope->getStreamedSpan());
        $this->assertClientReports(['span' => ['sample_rate' => 2]], $client);

        $child->end();
        $this->assertSame($active, $scope->getStreamedSpan());

        $active->end();
        $this->assertNull($scope->getStreamedSpan());
    }

    public function testOutOfOrderCompletionNeverOverwritesNewerSpanOrRestoresEndedSpan(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sampler' => static function (SamplingContext $context): float {
                $name = $context->getTransactionContext() !== null ? $context->getTransactionContext()->getName() : '';

                return $name === 'unsampled' ? 0.0 : 1.0;
            },
        ]), StubTransport::getInstance()));

        $scope = SentrySdk::getIsolationScope();

        // Case 1: parent ends before child
        $parent = SpanSampler::startSpan('parent');
        $child = SpanSampler::startSpan('child');
        $parent->end();
        $this->assertSame($child, $scope->getStreamedSpan());

        $child->end();
        $this->assertNull($scope->getStreamedSpan());

        // Case 2: middle span ends before innermost span
        $outer = SpanSampler::startSpan('outer');
        $middle = SpanSampler::startSpan('middle');
        $inner = SpanSampler::startSpan('inner');
        $middle->end();
        $this->assertSame($inner, $scope->getStreamedSpan());

        $inner->end();
        $this->assertSame($outer, $scope->getStreamedSpan());

        $outer->end();
        $this->assertNull($scope->getStreamedSpan());

        // Case 3: unsampled active NoOpStreamedSpan ends before its child
        $sampled = SpanSampler::startSpan('sampled');
        $unsampled = SpanSampler::startSpan('unsampled', [], null);
        $unsampledChild = SpanSampler::startSpan('unsampled-child');
        $unsampled->end();
        $this->assertSame($unsampledChild, $scope->getStreamedSpan());

        $unsampledChild->end();
        $this->assertSame($sampled, $scope->getStreamedSpan());

        $sampled->end();
        $this->assertNull($scope->getStreamedSpan());
    }

    public function testNestedScopesIsolateActiveStreamedSpan(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $outerScope = SentrySdk::getIsolationScope();
        $outerSpan = SpanSampler::startSpan('outer');
        $innerSpan = null;

        withIsolationScope(function (IsolationScope $innerScope) use ($outerScope, $outerSpan, &$innerSpan): void {
            $this->assertSame($outerSpan, $innerScope->getStreamedSpan());

            $innerSpan = SpanSampler::startSpan('inner');
            $this->assertSame($innerSpan, $innerScope->getStreamedSpan());
            $this->assertSame($outerSpan, $outerScope->getStreamedSpan());
            $this->assertSame($outerSpan->getSpanId(), $innerSpan->getParentSpanId());
            $this->assertSame($outerSpan, $innerSpan->getSegment());
        });

        // Leaving the forked scope without ending innerSpan leaves outerScope intact
        $this->assertSame($outerSpan, $outerScope->getStreamedSpan());
        $this->assertNotNull($innerSpan);
        $innerSpan->end();
        $this->assertSame($outerSpan, $outerScope->getStreamedSpan());

        // Ending outerSpan inside a nested scope restores outerScope without affecting the inner scope
        withIsolationScope(function (IsolationScope $innerScope) use ($outerScope, $outerSpan): void {
            $outerSpan->end();
            $this->assertNull($outerScope->getStreamedSpan());
            $this->assertSame($outerSpan, $innerScope->getStreamedSpan());
        });

        $this->assertNull($outerScope->getStreamedSpan());
    }

    public function testPreviousSpanIsRestoredBeforeUserResolverRunsDuringEnd(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $scope = SentrySdk::getIsolationScope();
        $segment = SpanSampler::startSpan('segment');
        $child = SpanSampler::startSpan('child');
        $activeDuringResolver = null;

        $scope->setUserResolver(static function () use ($scope, &$activeDuringResolver): UserDataBag {
            $activeDuringResolver = $scope->getStreamedSpan();

            return new UserDataBag('42');
        });

        $child->end();
        $this->assertSame($segment, $activeDuringResolver);
        $this->assertSame($segment, $scope->getStreamedSpan());

        $segment->end();
        $this->assertNull($scope->getStreamedSpan());
    }

    public function testEndedActiveTraceDoesNotCreateReferenceCycle(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sampler' => static function (SamplingContext $context): float {
                $name = $context->getTransactionContext() !== null ? $context->getTransactionContext()->getName() : '';

                return $name === 'unsampled' ? 0.0 : 1.0;
            },
        ]), StubTransport::getInstance()));

        gc_collect_cycles();

        $segment = SpanSampler::startSpan('segment');
        $child = SpanSampler::startSpan('child');
        $child->end();
        $segment->end();

        $unsampled = SpanSampler::startSpan('unsampled');
        $unsampledChild = SpanSampler::startSpan('unsampled-child');
        $unsampledChild->toTraceparent();
        $unsampledChild->getDynamicSamplingContext(SentrySdk::getClient()->getOptions());
        $unsampledChild->end();
        $unsampled->end();

        unset($child, $segment, $unsampledChild, $unsampled);
        StubTransport::$events = [];

        $this->assertSame(0, gc_collect_cycles());
    }

    public function testInvalidTracesSamplerProducesUnsampledDynamicSamplingContextWithoutSampleRate(): void
    {
        $options = new Options([
            'dsn' => 'http://public@example.com/1',
            'trace_lifecycle' => 'stream',
            'traces_sampler' => static function (): float {
                return 2.0;
            },
        ]);
        SentrySdk::init(new Client($options, StubTransport::getInstance()));

        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('566e3688a61d4bc8'));
        $propagationContext->setSampleRand(0.5);

        $span = SpanSampler::startSpan('job');
        $this->assertInstanceOf(NoOpStreamedSpan::class, $span);
        $this->assertSame('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-0', $span->toTraceparent());

        $dsc = $span->getDynamicSamplingContext($options);
        $this->assertNotNull($dsc);
        $this->assertSame([
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'public_key' => 'public',
            'sampled' => 'false',
            'sample_rand' => '0.5',
        ], $dsc->getEntries());
        $span->end();
    }

    /**
     * @dataProvider ignoreSpansMatchingRulesDataProvider
     *
     * @param array<string|array{name?: string, attributes?: array<string, mixed>}> $ignoreSpans
     * @param array<string, mixed>                                                  $attributes
     */
    public function testIgnoreSpansMatchingRules(
        array $ignoreSpans,
        string $name,
        array $attributes,
        bool $expectedIgnored
    ): void {
        $client = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'ignore_spans' => $ignoreSpans,
            'send_client_reports' => true,
        ]), StubTransport::getInstance());

        SentrySdk::init($client);

        $span = SpanSampler::startSpan($name, $attributes);

        if ($expectedIgnored) {
            $this->assertInstanceOf(NoOpStreamedSpan::class, $span);
            $this->assertClientReports(['span' => ['ignored' => 1]], $client);
        } else {
            $this->assertNotInstanceOf(NoOpStreamedSpan::class, $span);
            $this->assertClientReports([], $client);
        }

        $span->end();
    }

    public static function ignoreSpansMatchingRulesDataProvider(): iterable
    {
        yield 'exact string match' => [
            ['GET /health'],
            'GET /health',
            [],
            true,
        ];

        yield 'exact string does not match substring' => [
            ['GET /health'],
            'GET /healthcheck',
            [],
            false,
        ];

        yield 'exact string is case sensitive' => [
            ['GET /health'],
            'get /health',
            [],
            false,
        ];

        yield 'regex matches name' => [
            ['/^GET \/api\/v\d+\/health$/'],
            'GET /api/v2/health',
            [],
            true,
        ];

        yield 'case insensitive regex matches name' => [
            ['/^get \/health$/i'],
            'GET /health',
            [],
            true,
        ];

        yield 'regex does not match name' => [
            ['/^POST \/health$/'],
            'GET /health',
            [],
            false,
        ];

        yield 'single slash is treated as exact string' => [
            ['/'],
            '/',
            [],
            true,
        ];

        yield 'array rule with name only' => [
            [['name' => '/^OPTIONS /']],
            'OPTIONS /users',
            [],
            true,
        ];

        yield 'array rule with exact string attribute' => [
            [['attributes' => ['sentry.op' => 'http.client']]],
            'GET https://example.com',
            ['sentry.op' => 'http.client'],
            true,
        ];

        yield 'array rule with regex string attribute' => [
            [['attributes' => ['db.system' => '/^(mysql|mariadb)$/']]],
            'SELECT 1',
            ['db.system' => 'mariadb'],
            true,
        ];

        yield 'array rule matches Attribute object value' => [
            [['attributes' => ['http.response.status_code' => 204]]],
            'GET /ping',
            ['http.response.status_code' => Attribute::fromValue(204)],
            true,
        ];

        yield 'array rule matches boolean and integer attributes strictly' => [
            [['attributes' => ['db.cached' => true, 'db.rows' => 0]]],
            'SELECT 1',
            ['db.cached' => true, 'db.rows' => 0],
            true,
        ];

        yield 'array rule does not match loosely typed boolean vs int' => [
            [['attributes' => ['db.cached' => true]]],
            'SELECT 1',
            ['db.cached' => 1],
            false,
        ];

        yield 'array rule string pattern does not match non-string attribute' => [
            [['attributes' => ['http.status_code' => '/^2\d\d$/']]],
            'GET /ping',
            ['http.status_code' => 200],
            false,
        ];

        yield 'array rule does not match default attributes that were not passed' => [
            [['attributes' => ['sentry.origin' => 'manual']]],
            'job',
            [],
            false,
        ];

        yield 'array rule requires all specified attributes to match' => [
            [['attributes' => ['sentry.op' => 'db', 'db.system' => 'redis']]],
            'GET key',
            ['sentry.op' => 'db', 'db.system' => 'mysql'],
            false,
        ];

        yield 'array rule fails when required attribute is missing' => [
            [['attributes' => ['db.system' => 'redis']]],
            'GET key',
            ['sentry.op' => 'db'],
            false,
        ];

        yield 'array rule with name and attributes requires both to match' => [
            [['name' => '/^SELECT /i', 'attributes' => ['db.system' => 'mysql']]],
            'SELECT 1',
            ['db.system' => 'mysql'],
            true,
        ];

        yield 'array rule with name and attributes does not match when only name matches' => [
            [['name' => '/^SELECT /i', 'attributes' => ['db.system' => 'mysql']]],
            'SELECT 1',
            ['db.system' => 'postgres'],
            false,
        ];

        yield 'array rule with name and attributes does not match when only attributes match' => [
            [['name' => '/^SELECT /i', 'attributes' => ['db.system' => 'mysql']]],
            'INSERT INTO users',
            ['db.system' => 'mysql'],
            false,
        ];

        yield 'multiple rules match when later rule matches' => [
            ['GET /metrics', ['attributes' => ['sentry.op' => 'healthcheck']]],
            'ping',
            ['sentry.op' => 'healthcheck'],
            true,
        ];
    }

    public function testInvalidIgnoreSpansRegexLogsWarningAndContinuesMatching(): void
    {
        $client = new Client(new Options([
            'default_integrations' => false,
            'logger' => StubLogger::getInstance(),
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'ignore_spans' => [
                '/[invalid/',
                ['attributes' => ['db.system' => '/[bad-attr/']],
                'GET /health',
            ],
        ]), StubTransport::getInstance());

        SentrySdk::init($client);
        StubLogger::$logs = [];

        $kept = SpanSampler::startSpan('GET /users', ['db.system' => 'mysql']);
        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $kept);
        $kept->end();

        $this->assertContains([
            'level' => 'warning',
            'message' => 'Invalid regex pattern in ignore_spans: "/[invalid/".',
            'context' => [],
        ], StubLogger::$logs);
        $this->assertContains([
            'level' => 'warning',
            'message' => 'Invalid regex pattern in ignore_spans: "/[bad-attr/".',
            'context' => [],
        ], StubLogger::$logs);

        $ignored = SpanSampler::startSpan('GET /health', ['db.system' => 'mysql']);
        $this->assertInstanceOf(NoOpStreamedSpan::class, $ignored);
        $ignored->end();
    }

    public function testIgnoredServiceSpanSuppressesDescendantsSkipsSamplerAndKeepsTraceHeadersValid(): void
    {
        $samplerCalls = 0;
        $client = new Client(new Options([
            'dsn' => 'http://public@example.com/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'trace_lifecycle' => 'stream',
            'send_client_reports' => true,
            'ignore_spans' => ['GET /health'],
            'traces_sampler' => static function () use (&$samplerCalls): float {
                ++$samplerCalls;

                return 1.0;
            },
        ]), StubTransport::getInstance());

        SentrySdk::init($client);

        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('1111111111111111'));
        $propagationContext->setSampleRand(0.25);

        $segment = SpanSampler::startSpan('GET /health');
        $this->assertInstanceOf(NoOpStreamedSpan::class, $segment);
        $this->assertSame($segment, getCurrentSpan());
        $this->assertSame('GET /health', $segment->getName());
        $this->assertSame(0, $samplerCalls);

        $child = SpanSampler::startSpan('SELECT 1');
        $this->assertInstanceOf(NoOpStreamedSpan::class, $child);
        $this->assertSame($child, getCurrentSpan());
        $this->assertSame(0, $samplerCalls);

        $explicitGrandchild = SpanSampler::startSpan('redis.get', [], $child, false);
        $this->assertInstanceOf(NoOpStreamedSpan::class, $explicitGrandchild);

        $this->assertSame('566e3688a61d4bc888951642d6f14a19-1111111111111111-0', getTraceparent());
        $this->assertSame([
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'public_key' => 'public',
            'release' => '1.0.0',
            'environment' => 'test',
            'sampled' => 'false',
            'sample_rand' => '0.25',
        ], DynamicSamplingContext::fromHeader(getBaggage())->getEntries());

        $explicitGrandchild->end();
        $child->end();
        $this->assertSame($segment, getCurrentSpan());

        $segment->end();
        $this->assertNull(getCurrentSpan());
        $this->assertSame([], StubTransport::$events);
        $this->assertClientReports(['span' => ['ignored' => 3]], $client);

        // Once the ignored service span ends, a subsequent non-ignored service span is sampled normally
        $next = SpanSampler::startSpan('GET /users');
        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $next);
        $this->assertSame(1, $samplerCalls);
        $next->end();
        $this->assertCount(1, StubTransport::$events);
    }

    public function testIgnoredServiceSpanPreservesUpstreamDynamicSamplingContext(): void
    {
        $client = new Client(new Options([
            'dsn' => 'http://public@example.com/1',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'ignore_spans' => ['GET /health'],
        ]), StubTransport::getInstance());

        SentrySdk::init($client);
        continueTrace(
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
            'sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-public_key=upstream,sentry-sample_rate=0.5,sentry-sample_rand=0.1'
        );

        $segment = SpanSampler::startSpan('GET /health');
        $this->assertInstanceOf(NoOpStreamedSpan::class, $segment);
        $this->assertSame([
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'public_key' => 'upstream',
            'sample_rate' => '0.5',
            'sample_rand' => '0.1',
        ], DynamicSamplingContext::fromHeader(getBaggage())->getEntries());
        $segment->end();
    }

    public function testIgnoredChildSpanReparentsImplicitAndExplicitDescendantsToNearestRecordedAncestor(): void
    {
        $client = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'send_client_reports' => true,
            'ignore_spans' => ['/^middleware/'],
        ]), StubTransport::getInstance());

        SentrySdk::init($client);

        $segment = SpanSampler::startSpan('GET /users');

        // Implicit nesting: ignored child must not replace active span or alter outgoing traceparent
        $ignoredImplicit = SpanSampler::startSpan('middleware.auth');
        $this->assertInstanceOf(NoOpStreamedSpan::class, $ignoredImplicit);
        $this->assertSame($segment, getCurrentSpan());
        $this->assertSame($segment->toTraceparent(), getTraceparent());

        $implicitGrandchild = SpanSampler::startSpan('SELECT 1');
        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $implicitGrandchild);
        $this->assertSame($segment->getSpanId(), $implicitGrandchild->getParentSpanId());
        $this->assertSame($segment, $implicitGrandchild->getSegment());
        $this->assertSame($implicitGrandchild, getCurrentSpan());

        // Ending the ignored child out of order must not disturb the active grandchild
        $ignoredImplicit->end();
        $this->assertSame($implicitGrandchild, getCurrentSpan());

        // Explicit nesting under a non-active recorded span through chained ignored spans
        $inactiveBranch = SpanSampler::startSpan('branch-b', [], $segment, false);
        $ignoredExplicit1 = SpanSampler::startSpan('middleware.one', [], $inactiveBranch);
        $ignoredExplicit2 = SpanSampler::startSpan('middleware.two', [], $ignoredExplicit1);
        $explicitLeaf = SpanSampler::startSpan('SELECT 2', [], $ignoredExplicit2, false);

        $this->assertInstanceOf(NoOpStreamedSpan::class, $ignoredExplicit1);
        $this->assertInstanceOf(NoOpStreamedSpan::class, $ignoredExplicit2);
        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $explicitLeaf);
        // Must attach to $inactiveBranch (nearest recorded ancestor), NOT $implicitGrandchild (active span)
        $this->assertSame($inactiveBranch->getSpanId(), $explicitLeaf->getParentSpanId());
        $this->assertSame($segment, $explicitLeaf->getSegment());
        $this->assertSame($implicitGrandchild, getCurrentSpan());

        $explicitLeaf->end();
        $ignoredExplicit2->end();
        $ignoredExplicit1->end();
        $inactiveBranch->end();
        $implicitGrandchild->end();
        $segment->end();

        $this->assertNull(getCurrentSpan());
        $this->assertClientReports(['span' => ['ignored' => 3]], $client);
        $this->assertCount(1, StubTransport::$events);

        $sentSpanIds = array_map(static function ($span): SpanId {
            return $span->getSpanId();
        }, StubTransport::$events[0]->getStreamedSpans());

        $this->assertSame([
            $explicitLeaf->getSpanId(),
            $inactiveBranch->getSpanId(),
            $implicitGrandchild->getSpanId(),
            $segment->getSpanId(),
        ], $sentSpanIds);
    }

    public function testChildOfUnsampledServiceSpanMatchingIgnoreSpansKeepsSampleRateReason(): void
    {
        $client = new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 0.0,
            'send_client_reports' => true,
            'ignore_spans' => ['middleware'],
        ]), StubTransport::getInstance());

        SentrySdk::init($client);

        $segment = SpanSampler::startSpan('GET /users');
        $child = SpanSampler::startSpan('middleware');

        $this->assertInstanceOf(NoOpStreamedSpan::class, $segment);
        $this->assertInstanceOf(NoOpStreamedSpan::class, $child);
        $this->assertClientReports(['span' => ['sample_rate' => 2]], $client);

        $child->end();
        $segment->end();
    }

    public function testIgnoredSpansDoNotCreateReferenceCycles(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'ignore_spans' => ['GET /health', 'middleware'],
        ]), StubTransport::getInstance()));

        gc_collect_cycles();

        $ignoredService = SpanSampler::startSpan('GET /health');
        $suppressedChild = SpanSampler::startSpan('SELECT 1');
        $suppressedChild->end();
        $ignoredService->end();

        $segment = SpanSampler::startSpan('GET /users');
        $ignoredChild = SpanSampler::startSpan('middleware');
        $grandchild = SpanSampler::startSpan('SELECT 2', [], $ignoredChild);
        $grandchild->end();
        $ignoredChild->end();
        $segment->end();

        unset($ignoredService, $suppressedChild, $segment, $ignoredChild, $grandchild);
        StubTransport::$events = [];

        $this->assertSame(0, gc_collect_cycles());
    }

    public function testStartSpanWarnsWhenProfileLifecycleIsTraceAndTracingIsDisabled(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'profile_lifecycle' => 'trace',
            'profile_session_sample_rate' => 1.0,
            'logger' => StubLogger::getInstance(),
        ]), StubTransport::getInstance()));
        StubLogger::$logs = [];

        $span = SpanSampler::startSpan('GET /users');

        $this->assertInstanceOf(NoOpStreamedSpan::class, $span);
        $this->assertFalse(Profiles::getInstance()->continuousProfiler()->isRunning());
        $this->assertSame([
            [
                'level' => 'warning',
                'message' => 'Span "GET /users" was started but tracing is not enabled.',
                'context' => [],
            ],
            [
                'level' => 'warning',
                'message' => 'The "profile_lifecycle" option is set to "trace" but tracing is not enabled, so no profiles will be collected.',
                'context' => [],
            ],
        ], StubLogger::$logs);
    }

    /**
     * @requires extension excimer
     */
    public function testStartSpanDoesNotStartContinuousProfilerWhenUnsampledOrIgnored(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 0.0,
            'profile_lifecycle' => 'trace',
            'profile_session_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $profiler = Profiles::getInstance()->continuousProfiler();

        $unsampled = SpanSampler::startSpan('GET /users');
        $this->assertInstanceOf(NoOpStreamedSpan::class, $unsampled);
        $this->assertFalse($profiler->isRunning());
        $unsampled->end();

        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'ignore_spans' => ['GET /health'],
            'profile_lifecycle' => 'trace',
            'profile_session_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $ignored = SpanSampler::startSpan('GET /health');
        $this->assertInstanceOf(NoOpStreamedSpan::class, $ignored);
        $this->assertFalse($profiler->isRunning());
        $ignored->end();
    }

    /**
     * @requires extension excimer
     */
    public function testStartSpanOmitsProfilingAttributesWhenProfileSessionIsNotSampled(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'profile_session_sample_rate' => 0.0,
        ]), StubTransport::getInstance()));

        $profiler = Profiles::getInstance()->continuousProfiler();

        $segment = SpanSampler::startSpan('GET /users');
        $child = SpanSampler::startSpan('SELECT 1');

        $this->assertFalse($profiler->isRunning());

        $child->end();
        $segment->end();

        $this->assertCount(1, StubTransport::$events);

        foreach (StubTransport::$events[0]->getStreamedSpans() as $span) {
            $attributes = $span->getAttributes()->toSimpleArray();
            $this->assertArrayNotHasKey('sentry.profiler_id', $attributes);
            $this->assertArrayNotHasKey('thread.id', $attributes);
            $this->assertArrayNotHasKey('thread.name', $attributes);
        }
    }
}
