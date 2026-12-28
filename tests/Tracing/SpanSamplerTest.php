<?php

declare(strict_types=1);

namespace Sentry\Tests\Tracing;

use PHPUnit\Framework\TestCase;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\EventType;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\Tests\ClientReport\ClientReportAssertions;
use Sentry\Tests\StubLogger;
use Sentry\Tests\StubTransport;
use Sentry\Tracing\DynamicSamplingContext;
use Sentry\Tracing\NoOpStreamedSpan;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\SamplingContext;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\SpanSampler;
use Sentry\Tracing\StreamedSpanStatus;
use Sentry\Tracing\TraceId;
use Sentry\Tracing\TransactionSource;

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
            'message' => 'startSpan() was called but the "trace_lifecycle" option is set to "static", so no span is created. Use startTransaction() or trace() instead.',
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

        $span = SpanSampler::startSpan('GET /users', ['http.request.method' => 'GET'], 1598660001.5);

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
        $secondSpan = SpanSampler::startSpan('second');

        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $firstSpan);
        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $secondSpan);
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
}
