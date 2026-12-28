<?php

declare(strict_types=1);

namespace Sentry\Tests\Tracing;

use PHPUnit\Framework\TestCase;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventId;
use Sentry\EventType;
use Sentry\Options;
use Sentry\Profiling\Profile;
use Sentry\Profiling\ProfilerInterface;
use Sentry\Profiling\Profiles;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\Tests\ClientReport\ClientReportAssertions;
use Sentry\Tests\StubLogger;
use Sentry\Tests\StubTransport;
use Sentry\Tests\TestUtil\ClockMock;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;

use function Sentry\startTransaction;

/**
 * @group time-sensitive
 */
final class TransactionTest extends TestCase
{
    use ClientReportAssertions;

    public function testFinish(): void
    {
        ClockMock::withClockMock(1600640877);

        $expectedEventId = null;
        $transactionContext = TransactionContext::make()
            ->setTags(['ios_version' => '4.0', '404' => 'initial'])
            ->setSampled(true)
            ->setStartTimestamp(1600640865);

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options());

        SentrySdk::init($client);

        $scope = SentrySdk::getIsolationScope();
        $transaction = new Transaction($transactionContext, $scope);
        $transaction->setTags(['404' => 'missing']);
        SentrySdk::getCurrentRuntimeContext()->setIsolationScope(new IsolationScope());
        $transaction->initSpanRecorder();

        $span1 = $transaction->startChild(new SpanContext());
        $span2 = $transaction->startChild(new SpanContext());
        $span3 = $transaction->startChild(new SpanContext()); // This span isn't finished, so it should not be included in the event

        $client->expects($this->once())
            ->method('captureEvent')
            ->with($this->callback(function (Event $eventArg) use ($transactionContext, $span1, $span2): bool {
                $this->assertSame(EventType::transaction(), $eventArg->getType());
                $this->assertSame($transactionContext->getName(), $eventArg->getTransaction());
                $this->assertSame($transactionContext->getStartTimestamp(), $eventArg->getStartTimestamp());
                $this->assertSame(ClockMock::microtime(true), $eventArg->getTimestamp());
                $this->assertSame(['ios_version' => '4.0', '404' => 'missing'], $eventArg->getTags());
                $this->assertSame([$span1, $span2], $eventArg->getSpans());

                return true;
            }), null, $scope)
            ->willReturnCallback(static function (Event $eventArg) use (&$expectedEventId): EventId {
                $expectedEventId = $eventArg->getId();

                return $expectedEventId;
            });

        $previousEventId = EventId::generate();
        SentrySdk::getCurrentRuntimeContext()->setLastEventId($previousEventId);

        $span1->finish();
        $span2->finish();

        $eventId = $transaction->finish();

        $this->assertSame($expectedEventId, $eventId);
        $this->assertSame($previousEventId, SentrySdk::getLastEventId());
    }

    /**
     * @requires extension excimer
     */
    public function testSpansCreatedWhileProfilingAreLinkedToTheProfile(): void
    {
        StubTransport::$events = [];

        SentrySdk::init(new Client(new Options([
            'profile_session_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $profiler = Profiles::getInstance()->continuousProfiler();
        $profiler->start();

        $profilerId = $profiler->getProfilerId();

        $transaction = new Transaction(TransactionContext::make()->setSampled(true));
        $transaction->initSpanRecorder();

        $profiledSpan = $transaction->startChild(new SpanContext());
        $profiledSpan->finish();

        $profiler->stop();

        $unprofiledSpan = $transaction->startChild(new SpanContext());
        $unprofiledSpan->finish();

        $transaction->finish();

        $transactionEvents = array_values(array_filter(StubTransport::$events, static function (Event $event): bool {
            return $event->getType() === EventType::transaction();
        }));

        $this->assertCount(1, $transactionEvents);

        $event = $transactionEvents[0];
        $profileData = [
            'thread.id' => '0',
            'thread.name' => 'main',
            'profiler_id' => $profilerId,
        ];

        $this->assertSame(['profiler_id' => $profilerId], $event->getContexts()['profile']);
        $this->assertSame($profileData, $event->getContexts()['trace']['data']);
        $this->assertSame($profileData, $profiledSpan->getData());
        $this->assertSame([], $unprofiledSpan->getData());
    }

    public function testFinishDoesNothingIfSampledFlagIsNotTrue(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn(new Options());
        $client->expects($this->never())
            ->method('captureEvent');

        SentrySdk::init($client);

        $transaction = new Transaction(new TransactionContext());
        $transaction->finish();
    }

    public function testFinishRecordsClientReportIfNotSampled(): void
    {
        SentrySdk::init(new Client(new Options([
            'traces_sample_rate' => 0,
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        startTransaction(new TransactionContext())->finish();

        $this->assertClientReports([
            'transaction' => ['sample_rate' => 1],
            'span' => ['sample_rate' => 1],
        ]);
    }

    public function testFinishDoesNotRecordClientReportInStreamMode(): void
    {
        SentrySdk::init(new Client(new Options([
            'traces_sample_rate' => 1,
            'trace_lifecycle' => 'stream',
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        startTransaction(new TransactionContext())->finish();

        $this->assertClientReports([]);
    }

    public function testFinishDoesNotRecordClientReportIfTracingIsDisabled(): void
    {
        SentrySdk::init(new Client(new Options([
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        startTransaction(new TransactionContext())->finish();

        $this->assertClientReports([]);
    }

    public function testFinishIncludesTheCustomProfile(): void
    {
        $profile = new Profile();
        $profiler = $this->createMock(ProfilerInterface::class);
        $profiler->expects($this->once())->method('stop');
        $profiler->expects($this->once())->method('getProfile')->willReturn($profile);
        $options = new Options([
            'profiler_factory' => static function () use ($profiler): ProfilerInterface {
                return $profiler;
            },
        ]);
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn($options);
        $client->expects($this->once())
            ->method('captureEvent')
            ->with($this->callback(static function (Event $event) use ($profile): bool {
                return $event->getSdkMetadata('profile') === $profile;
            }));

        SentrySdk::init($client);

        $transaction = new Transaction(TransactionContext::make()->setSampled(true));
        $transaction->initProfiler();
        $transaction->finish();
        $transaction->finish();
    }

    public function testProfilerExceptionDoesNotPreventFinishingTheTransaction(): void
    {
        StubLogger::$logs = [];
        $exception = new \RuntimeException('test');
        $profiler = $this->createMock(ProfilerInterface::class);
        $profiler->expects($this->once())->method('stop')->willThrowException($exception);
        $profiler->expects($this->never())->method('getProfile');
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options([
            'logger' => StubLogger::getInstance(),
            'profiler_factory' => static function () use ($profiler): ProfilerInterface {
                return $profiler;
            },
        ]));
        $client->expects($this->once())
            ->method('captureEvent')
            ->with($this->callback(static function (Event $event): bool {
                return $event->getSdkMetadata('profile') === null;
            }));

        SentrySdk::init($client);

        $transaction = new Transaction(TransactionContext::make()->setSampled(true));
        $transaction->initProfiler();
        $transaction->finish();

        $this->assertContains([
            'level' => 'error',
            'message' => 'Failed to stop the profiler. Reason: "test".',
            'context' => ['exception' => $exception],
        ], StubLogger::$logs);
    }

    public function testCancellationWhileStoppingTheProfilerEndsTheTransaction(): void
    {
        $cancellation = new \RuntimeException('Request canceled');
        SentrySdk::setCancellationDetector(static function (\Throwable $exception) use ($cancellation): bool {
            return $exception === $cancellation;
        });
        $profiler = $this->createMock(ProfilerInterface::class);
        $profiler->expects($this->once())->method('stop')->willThrowException($cancellation);
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options([
            'profiler_factory' => static function () use ($profiler): ProfilerInterface {
                return $profiler;
            },
        ]));
        $client->expects($this->never())->method('captureEvent');
        SentrySdk::init($client);
        $transaction = new Transaction(TransactionContext::make()->setSampled(true));
        $transaction->initProfiler();

        try {
            $transaction->finish(100.0);
            $this->fail('Expected the cancellation to propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(100.0, $transaction->getEndTimestamp());
        $this->assertNull($transaction->finish());
    }

    public function testFluentApi(): void
    {
        $transaction = new Transaction(TransactionContext::make());
        $tags = ['foo' => 'bar'];
        $name = 'baz';
        $transaction->setTags($tags)
          ->setName($name)
          ->finish();
        $this->assertSame($tags, $transaction->getTags());
        $this->assertSame($name, $transaction->getName());
    }

    /**
     * @dataProvider parentTransactionContextDataProvider
     */
    public function testTransactionIsSampledCorrectlyWhenTracingIsSetToZeroInOptions(TransactionContext $context, bool $expectedSampled): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(
                new Options([
                    'traces_sampler' => null,
                    'traces_sample_rate' => 0,
                ])
            );

        SentrySdk::init($client);

        $transaction = startTransaction($context);

        $this->assertSame($expectedSampled, $transaction->getSampled());
    }

    public static function parentTransactionContextDataProvider(): \Generator
    {
        yield [
            new TransactionContext(TransactionContext::DEFAULT_NAME, true),
            true,
        ];

        yield [
            new TransactionContext(TransactionContext::DEFAULT_NAME, false),
            false,
        ];

        yield [
            TransactionContext::fromHeaders('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', ''),
            true,
        ];

        yield [
            TransactionContext::fromHeaders('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-0', ''),
            false,
        ];
    }

    /**
     * @dataProvider parentTransactionContextDataProviderDisabled
     */
    public function testTransactionIsNotSampledWhenTracingIsDisabledInOptions(TransactionContext $context, bool $expectedSampled): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(
                new Options([
                    'traces_sampler' => null,
                    'traces_sample_rate' => null,
                ])
            );

        SentrySdk::init($client);

        $transaction = startTransaction($context);

        $this->assertSame($expectedSampled, $transaction->getSampled());
    }

    public function parentTransactionContextDataProviderDisabled(): \Generator
    {
        yield [
            new TransactionContext(TransactionContext::DEFAULT_NAME, true),
            false,
        ];

        yield [
            new TransactionContext(TransactionContext::DEFAULT_NAME, false),
            false,
        ];

        yield [
            TransactionContext::fromHeaders('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', ''),
            false,
        ];

        yield [
            TransactionContext::fromHeaders('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-0', ''),
            false,
        ];
    }
}
