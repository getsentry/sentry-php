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
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\Tests\ClientReport\ClientReportAssertions;
use Sentry\Tests\StubLogger;
use Sentry\Tests\StubTransport;
use Sentry\Tests\TestUtil\ClockMock;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;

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

        $hub = $this->createMock(HubInterface::class);
        $hub->expects($this->once())
            ->method('getClient')
            ->willReturn($client);

        $transaction = new Transaction($transactionContext, $hub);
        $transaction->setTags(['404' => 'missing']);
        $transaction->initSpanRecorder();

        $span1 = $transaction->startChild(new SpanContext());
        $span2 = $transaction->startChild(new SpanContext());
        $span3 = $transaction->startChild(new SpanContext()); // This span isn't finished, so it should not be included in the event

        $hub->expects($this->once())
            ->method('captureEvent')
            ->with($this->callback(function (Event $eventArg) use ($transactionContext, $span1, $span2): bool {
                $this->assertSame(EventType::transaction(), $eventArg->getType());
                $this->assertSame($transactionContext->getName(), $eventArg->getTransaction());
                $this->assertSame($transactionContext->getStartTimestamp(), $eventArg->getStartTimestamp());
                $this->assertSame(ClockMock::microtime(true), $eventArg->getTimestamp());
                $this->assertSame(['ios_version' => '4.0', '404' => 'missing'], $eventArg->getTags());
                $this->assertSame([$span1, $span2], $eventArg->getSpans());

                return true;
            }))
            ->willReturnCallback(static function (Event $eventArg) use (&$expectedEventId): EventId {
                $expectedEventId = $eventArg->getId();

                return $expectedEventId;
            });

        $span1->finish();
        $span2->finish();

        $eventId = $transaction->finish();

        $this->assertSame($expectedEventId, $eventId);
    }

    /**
     * @requires extension excimer
     */
    public function testSpansCreatedWhileProfilingAreLinkedToTheProfile(): void
    {
        StubTransport::$events = [];

        $hub = SentrySdk::init();
        $hub->bindClient(new Client(new Options([
            'profile_session_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $profiler = Profiles::getInstance()->continuousProfiler();
        $profiler->start();

        $profilerId = $profiler->getProfilerId();

        $transaction = new Transaction(TransactionContext::make()->setSampled(true), $hub);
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
        $hub = $this->createMock(HubInterface::class);
        $hub->expects($this->never())
            ->method('captureEvent');

        $transaction = new Transaction(new TransactionContext(), $hub);
        $transaction->finish();
    }

    public function testFinishRecordsClientReportIfNotSampled(): void
    {
        $hub = SentrySdk::init();
        $hub->bindClient(new Client(new Options([
            'traces_sample_rate' => 0,
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        $hub->startTransaction(new TransactionContext())->finish();

        $this->assertClientReports([
            'transaction' => ['sample_rate' => 1],
            'span' => ['sample_rate' => 1],
        ]);
    }

    public function testFinishDoesNotRecordClientReportIfTracingIsDisabled(): void
    {
        $hub = SentrySdk::init();
        $hub->bindClient(new Client(new Options([
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        $hub->startTransaction(new TransactionContext())->finish();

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
        $hub = $this->createMock(HubInterface::class);
        $hub->method('getClient')->willReturn($client);
        $hub->expects($this->once())
            ->method('captureEvent')
            ->with($this->callback(static function (Event $event) use ($profile): bool {
                return $event->getSdkMetadata('profile') === $profile;
            }));

        $transaction = new Transaction(TransactionContext::make()->setSampled(true), $hub);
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
        $hub = $this->createMock(HubInterface::class);
        $hub->method('getClient')->willReturn($client);
        $hub->expects($this->once())
            ->method('captureEvent')
            ->with($this->callback(static function (Event $event): bool {
                return $event->getSdkMetadata('profile') === null;
            }));

        $transaction = new Transaction(TransactionContext::make()->setSampled(true), $hub);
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
        $hub = $this->createMock(HubInterface::class);
        $hub->method('getClient')->willReturn($client);
        $hub->expects($this->never())->method('captureEvent');
        $transaction = new Transaction(TransactionContext::make()->setSampled(true), $hub);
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

        $transaction = (new Hub($client))->startTransaction($context);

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

        $transaction = (new Hub($client))->startTransaction($context);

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
