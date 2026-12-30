<?php

declare(strict_types=1);

namespace Sentry\Tests;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sentry\Attachment\Attachment;
use Sentry\Breadcrumb;
use Sentry\CheckInStatus;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\EventId;
use Sentry\EventType;
use Sentry\Integration\OTLPIntegration;
use Sentry\Logs\Logs;
use Sentry\Metrics\Metrics;
use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;
use Sentry\NoOpClient;
use Sentry\Options;
use Sentry\Profiling\Profiles;
use Sentry\SentrySdk;
use Sentry\Serializer\PayloadSerializer;
use Sentry\Severity;
use Sentry\State\GlobalScope;
use Sentry\State\IsolationScope;
use Sentry\State\Scope;
use Sentry\Tests\TestUtil\ClockMock;
use Sentry\Tracing\DynamicSamplingContext;
use Sentry\Tracing\NoOpStreamedSpan;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\StreamedSpanStatus;
use Sentry\Tracing\TraceId;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Util\SentryUid;

use function Sentry\addAttachment;
use function Sentry\addBreadcrumb;
use function Sentry\addFeatureFlag;
use function Sentry\captureCheckIn;
use function Sentry\captureEvent;
use function Sentry\captureException;
use function Sentry\captureLastError;
use function Sentry\captureMessage;
use function Sentry\configureIsolationScope;
use function Sentry\continueTrace;
use function Sentry\endContext;
use function Sentry\flush;
use function Sentry\getBaggage;
use function Sentry\getClient;
use function Sentry\getCurrentSpan;
use function Sentry\getGlobalScope;
use function Sentry\getIsolationScope;
use function Sentry\getLastEventId;
use function Sentry\getOtlpTracesEndpointUrl;
use function Sentry\getTraceparent;
use function Sentry\init;
use function Sentry\logger;
use function Sentry\metrics;
use function Sentry\popIsolationScope;
use function Sentry\profiler;
use function Sentry\pushIsolationScope;
use function Sentry\startContext;
use function Sentry\startNewTrace;
use function Sentry\startSpan;
use function Sentry\startTransaction;
use function Sentry\trace;
use function Sentry\withContext;
use function Sentry\withIsolationScope;
use function Sentry\withMonitor;
use function Sentry\withSpan;

final class FunctionsTest extends TestCase
{
    public function testInit(): void
    {
        init(['default_integrations' => false]);

        $client = SentrySdk::getClient();

        $this->assertNotInstanceOf(NoOpClient::class, $client);
        $this->assertSame($client, SentrySdk::getGlobalScope()->getClient());
    }

    public function testInitPreservesGlobalScope(): void
    {
        $globalScope = SentrySdk::getGlobalScope();
        $globalScope->setTag('baseline', 'yes');

        init(['default_integrations' => false]);

        $this->assertSame($globalScope, SentrySdk::getGlobalScope());
        $this->assertSame(SentrySdk::getClient(), $globalScope->getClient());

        $event = $globalScope->merge(new IsolationScope())->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['baseline' => 'yes'], $event->getTags());
    }

    public function testInitUsesRuntimeContextStorage(): void
    {
        $storage = new StubRuntimeContextStorage();

        SentrySdk::setRuntimeContextStorage($storage);
        init(['default_integrations' => false]);

        $storage->switchTo('request');
        startContext();

        $this->assertNotNull($storage->get());

        endContext();

        $this->assertNull($storage->get());
    }

    /**
     * @dataProvider captureMessageDataProvider
     */
    public function testCaptureMessage(array $functionCallArgs, array $expectedFunctionCallArgs): void
    {
        $eventId = EventId::generate();
        $message = $expectedFunctionCallArgs[0];
        $level = $expectedFunctionCallArgs[1];
        $hint = $expectedFunctionCallArgs[2];

        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);

        $client->expects($this->once())
            ->method('captureMessage')
            ->with($message, $level, $this->captureScopeConstraint($scope), $hint)
            ->willReturn($eventId);

        $this->assertSame($eventId, captureMessage(...$functionCallArgs));
        $this->assertSame($eventId, SentrySdk::getLastEventId());
    }

    public static function captureMessageDataProvider(): \Generator
    {
        yield [
            [
                'foo',
                Severity::debug(),
            ],
            [
                'foo',
                Severity::debug(),
                null,
            ],
        ];

        yield [
            [
                'foo',
                Severity::debug(),
                new EventHint(),
            ],
            [
                'foo',
                Severity::debug(),
                new EventHint(),
            ],
        ];
    }

    /**
     * @dataProvider captureExceptionDataProvider
     */
    public function testCaptureException(array $functionCallArgs, array $expectedFunctionCallArgs): void
    {
        $eventId = EventId::generate();

        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);

        $client->expects($this->once())
            ->method('captureException')
            ->with($expectedFunctionCallArgs[0], $this->captureScopeConstraint($scope), $expectedFunctionCallArgs[1])
            ->willReturn($eventId);

        $this->assertSame($eventId, captureException(...$functionCallArgs));
        $this->assertSame($eventId, SentrySdk::getLastEventId());
    }

    public static function captureExceptionDataProvider(): \Generator
    {
        yield [
            [
                new \Exception('foo'),
            ],
            [
                new \Exception('foo'),
                null,
            ],
        ];

        yield [
            [
                new \Exception('foo'),
                new EventHint(),
            ],
            [
                new \Exception('foo'),
                new EventHint(),
            ],
        ];
    }

    public function testCaptureEvent(): void
    {
        $event = Event::createEvent();
        $hint = new EventHint();

        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);

        $client->expects($this->once())
            ->method('captureEvent')
            ->with($event, $hint, $this->captureScopeConstraint($scope))
            ->willReturn($event->getId());

        $this->assertSame($event->getId(), captureEvent($event, $hint));
        $this->assertSame($event->getId(), SentrySdk::getLastEventId());
    }

    /**
     * @dataProvider captureLastErrorDataProvider
     */
    public function testCaptureLastError(array $functionCallArgs, array $expectedFunctionCallArgs): void
    {
        $eventId = EventId::generate();

        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);

        $client->expects($this->once())
            ->method('captureLastError')
            ->with($this->captureScopeConstraint($scope), $expectedFunctionCallArgs[0])
            ->willReturn($eventId);

        @trigger_error('foo', \E_USER_NOTICE);

        $this->assertSame($eventId, captureLastError(...$functionCallArgs));
        $this->assertSame($eventId, SentrySdk::getLastEventId());
    }

    public static function captureLastErrorDataProvider(): \Generator
    {
        yield [
            [],
            [null],
        ];

        yield [
            [new EventHint()],
            [new EventHint()],
        ];
    }

    public function testCaptureMessageDoesNotClearLastEventIdWhenClientReturnsNull(): void
    {
        $previousEventId = EventId::generate();
        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);
        SentrySdk::getCurrentRuntimeContext()->setLastEventId($previousEventId);

        $client->expects($this->once())
            ->method('captureMessage')
            ->with('foo', null, $this->captureScopeConstraint($scope), null)
            ->willReturn(null);

        $this->assertNull(captureMessage('foo'));
        $this->assertSame($previousEventId, SentrySdk::getLastEventId());
    }

    public function testCaptureExceptionDoesNotClearLastEventIdWhenClientReturnsNull(): void
    {
        $previousEventId = EventId::generate();
        $exception = new \RuntimeException('foo');
        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);
        SentrySdk::getCurrentRuntimeContext()->setLastEventId($previousEventId);

        $client->expects($this->once())
            ->method('captureException')
            ->with($exception, $this->captureScopeConstraint($scope), null)
            ->willReturn(null);

        $this->assertNull(captureException($exception));
        $this->assertSame($previousEventId, SentrySdk::getLastEventId());
    }

    public function testCaptureEventDoesNotClearLastEventIdWhenClientReturnsNull(): void
    {
        $previousEventId = EventId::generate();
        $event = Event::createEvent();
        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);
        SentrySdk::getCurrentRuntimeContext()->setLastEventId($previousEventId);

        $client->expects($this->once())
            ->method('captureEvent')
            ->with($event, null, $this->captureScopeConstraint($scope))
            ->willReturn(null);

        $this->assertNull(captureEvent($event));
        $this->assertSame($previousEventId, SentrySdk::getLastEventId());
    }

    public function testCaptureLastErrorDoesNotClearLastEventIdWhenClientReturnsNull(): void
    {
        $previousEventId = EventId::generate();
        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);
        SentrySdk::getCurrentRuntimeContext()->setLastEventId($previousEventId);

        $client->expects($this->once())
            ->method('captureLastError')
            ->with($this->captureScopeConstraint($scope), null)
            ->willReturn(null);

        $this->assertNull(captureLastError());
        $this->assertSame($previousEventId, SentrySdk::getLastEventId());
    }

    public function testCaptureExceptionInsideWithIsolationScopeUpdatesLastEventId(): void
    {
        $eventId = EventId::generate();
        $exception = new \RuntimeException('foo');
        $client = $this->createMock(ClientInterface::class);
        $this->setClientAndIsolationScope($client);

        $client->expects($this->once())
            ->method('captureException')
            ->willReturn($eventId);

        withIsolationScope(static function () use ($exception): void {
            captureException($exception);
        });

        // The forked isolation scope is discarded after the callback, but the
        // captured event ID must remain readable from the runtime context.
        $this->assertSame($eventId, SentrySdk::getLastEventId());
    }

    public function testCaptureCheckIn(): void
    {
        $checkInId = SentryUid::generate();
        $previousEventId = EventId::generate();
        $eventId = EventId::generate();
        $monitorConfig = new MonitorConfig(
            MonitorSchedule::crontab('*/5 * * * *'),
            5,
            30,
            'UTC'
        );

        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);
        SentrySdk::getCurrentRuntimeContext()->setLastEventId($previousEventId);

        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options([
                'environment' => Event::DEFAULT_ENVIRONMENT,
                'release' => '1.0.0',
            ]));
        $client->expects($this->once())
            ->method('captureEvent')
            ->with($this->callback(static function (Event $event) use ($checkInId, $monitorConfig): bool {
                $checkIn = $event->getCheckIn();

                return $checkIn !== null
                    && $checkIn->getId() === $checkInId
                    && $checkIn->getMonitorSlug() === 'test-crontab'
                    && $checkIn->getStatus() == CheckInStatus::ok()
                    && $checkIn->getRelease() === '1.0.0'
                    && $checkIn->getEnvironment() === Event::DEFAULT_ENVIRONMENT
                    && $checkIn->getDuration() === 10
                    && $checkIn->getMonitorConfig() === $monitorConfig;
            }), null, $this->captureScopeConstraint($scope))
            ->willReturn($eventId);

        $this->assertSame($checkInId, captureCheckIn(
            'test-crontab',
            CheckInStatus::ok(),
            10,
            $monitorConfig,
            $checkInId
        ));
        $this->assertSame($previousEventId, SentrySdk::getLastEventId());
    }

    public function testCaptureCheckInReturnsNullForNoOpClient(): void
    {
        SentrySdk::init(new NoOpClient());

        $this->assertNull(captureCheckIn('test-crontab', CheckInStatus::ok()));
    }

    public function testWithMonitor(): void
    {
        $events = [];
        $monitorConfig = new MonitorConfig(
            new MonitorSchedule(MonitorSchedule::TYPE_CRONTAB, '*/5 * * * *'),
            5,
            30,
            'UTC'
        );

        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);

        $client->expects($this->exactly(2))
            ->method('getOptions')
            ->willReturn(new Options());
        $client->expects($this->exactly(2))
            ->method('captureEvent')
            ->with($this->callback(static function (Event $event): bool {
                $checkIn = $event->getCheckIn();

                return $checkIn !== null
                    && $checkIn->getMonitorSlug() === 'test-crontab'
                    && $checkIn->getMonitorConfig() !== null
                    && $checkIn->getMonitorConfig()->getSchedule()->getValue() === '*/5 * * * *';
            }), null, $this->captureScopeConstraint($scope))
            ->willReturnCallback(static function (Event $event, ?EventHint $hint = null, ?IsolationScope $scope = null) use (&$events): EventId {
                $events[] = $event;

                return EventId::generate();
            });

        $result = withMonitor('test-crontab', static function (): string {
            // Do something...
            return 'done';
        }, $monitorConfig);

        $this->assertSame('done', $result);
        $this->assertCount(2, $events);
        $this->assertSame(CheckInStatus::inProgress(), $events[0]->getCheckIn()->getStatus());
        $this->assertSame(CheckInStatus::ok(), $events[1]->getCheckIn()->getStatus());
        $this->assertSame($events[0]->getCheckIn()->getId(), $events[1]->getCheckIn()->getId());
    }

    public function testWithMonitorCallableThrows(): void
    {
        $events = [];

        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);

        $client->expects($this->exactly(2))
            ->method('getOptions')
            ->willReturn(new Options());
        $client->expects($this->exactly(2))
            ->method('captureEvent')
            ->with($this->isInstanceOf(Event::class), null, $this->captureScopeConstraint($scope))
            ->willReturnCallback(static function (Event $event, ?EventHint $hint = null, ?IsolationScope $scope = null) use (&$events): EventId {
                $events[] = $event;

                return EventId::generate();
            });

        try {
            withMonitor('test-crontab', static function (): void {
                throw new \Exception('monitor failed');
            }, new MonitorConfig(
                new MonitorSchedule(MonitorSchedule::TYPE_CRONTAB, '*/5 * * * *'),
                5,
                30,
                'UTC'
            ));

            $this->fail('The callback exception should be rethrown.');
        } catch (\Exception $exception) {
            $this->assertSame('monitor failed', $exception->getMessage());
        }

        $this->assertCount(2, $events);
        $this->assertSame(CheckInStatus::inProgress(), $events[0]->getCheckIn()->getStatus());
        $this->assertSame(CheckInStatus::error(), $events[1]->getCheckIn()->getStatus());
        $this->assertSame($events[0]->getCheckIn()->getId(), $events[1]->getCheckIn()->getId());
    }

    public function testWithMonitorReportsTheDurationOfAFailedRun(): void
    {
        ClockMock::withClockMock(1600640877.0);

        $events = [];

        $client = $this->createMock(ClientInterface::class);
        $this->setClientAndIsolationScope($client);

        $client->expects($this->exactly(2))
            ->method('getOptions')
            ->willReturn(new Options());
        $client->expects($this->exactly(2))
            ->method('captureEvent')
            ->willReturnCallback(static function (Event $event) use (&$events): EventId {
                $events[] = $event;

                return EventId::generate();
            });

        try {
            withMonitor('test-crontab', static function (): void {
                ClockMock::usleep(250000);

                throw new \Exception('monitor failed');
            });

            $this->fail('The callback exception should be rethrown.');
        } catch (\Exception $exception) {
            $this->assertSame('monitor failed', $exception->getMessage());
        }

        $this->assertCount(2, $events);
        $this->assertSame(CheckInStatus::error(), $events[1]->getCheckIn()->getStatus());
        $this->assertEqualsWithDelta(0.25, $events[1]->getCheckIn()->getDuration(), 0.0001);
    }

    public function testAddBreadcrumb(): void
    {
        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting');
        $otherScope = new IsolationScope();

        /** @var ClientInterface&MockObject $client */
        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);

        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options(['default_integrations' => false]));

        addBreadcrumb($breadcrumb);

        $this->assertScopeBreadcrumbs($scope, [$breadcrumb]);
        $this->assertScopeBreadcrumbs($otherScope, []);
    }

    public function testAddBreadcrumbDoesNothingIfMaxBreadcrumbsLimitIsZero(): void
    {
        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting');

        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);

        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options(['max_breadcrumbs' => 0]));

        addBreadcrumb($breadcrumb);

        $this->assertScopeBreadcrumbs($scope, []);
    }

    public function testAddBreadcrumbDoesNothingForNoOpClient(): void
    {
        SentrySdk::init(new NoOpClient());
        $scope = SentrySdk::getIsolationScope();

        addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting'));

        $this->assertScopeBreadcrumbs($scope, []);
    }

    public function testAddBreadcrumbDoesNothingWhenBeforeBreadcrumbCallbackReturnsNull(): void
    {
        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting');

        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);

        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options([
                'before_breadcrumb' => static function () {
                    return null;
                },
            ]));

        addBreadcrumb($breadcrumb);

        $this->assertScopeBreadcrumbs($scope, []);
    }

    public function testAddBreadcrumbStoresBreadcrumbReturnedByBeforeBreadcrumbCallback(): void
    {
        $breadcrumb1 = new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting');
        $breadcrumb2 = new Breadcrumb(Breadcrumb::LEVEL_WARNING, Breadcrumb::TYPE_DEFAULT, 'custom');

        $client = $this->createMock(ClientInterface::class);
        $scope = $this->setClientAndIsolationScope($client);

        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options([
                'before_breadcrumb' => static function () use ($breadcrumb2): Breadcrumb {
                    return $breadcrumb2;
                },
            ]));

        addBreadcrumb($breadcrumb1);

        $this->assertScopeBreadcrumbs($scope, [$breadcrumb2]);
    }

    public function testAddAttachment(): void
    {
        $attachment = Attachment::fromBytes('test.txt', 'test');
        $globalScope = SentrySdk::getGlobalScope();
        $isolationScope = new IsolationScope();
        SentrySdk::getCurrentRuntimeContext()->setIsolationScope($isolationScope);

        addAttachment($attachment);

        $event = (new GlobalScope())->merge($isolationScope)->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame([$attachment], $event->getAttachments());
        $this->assertSame('void', (string) (new \ReflectionFunction('Sentry\addAttachment'))->getReturnType());

        $globalEvent = $globalScope->merge(new IsolationScope())->applyToEvent(Event::createEvent());

        $this->assertNotNull($globalEvent);
        $this->assertSame([], $globalEvent->getAttachments());
    }

    public function testWithIsolationScopeForksCurrentIsolationScope(): void
    {
        $previousScope = new IsolationScope();
        $previousScope->setTag('previous', 'yes');
        SentrySdk::getCurrentRuntimeContext()->setIsolationScope($previousScope);

        $callbackScope = withIsolationScope(static function (IsolationScope $scope): IsolationScope {
            $scope->setTag('callback', 'yes');

            return $scope;
        });

        $this->assertNotSame($previousScope, $callbackScope);
        $this->assertSame($previousScope, SentrySdk::getIsolationScope());

        $event = (new GlobalScope())->merge($callbackScope)->applyToEvent(Event::createEvent());
        $this->assertNotNull($event);
        $this->assertSame(['previous' => 'yes', 'callback' => 'yes'], $event->getTags());

        $event = (new GlobalScope())->merge($previousScope)->applyToEvent(Event::createEvent());
        $this->assertNotNull($event);
        $this->assertSame(['previous' => 'yes'], $event->getTags());
    }

    public function testWithIsolationScopeUsesGivenIsolationScope(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $previousScope = $this->setClientAndIsolationScope($client);

        $givenScope = new IsolationScope();
        $givenScope->setTag('scope', 'isolation');
        $givenScope->setTag('isolation', 'yes');

        $client->expects($this->once())
            ->method('captureMessage')
            ->with('foo', null, $this->captureScopeConstraint($givenScope), null)
            ->willReturn(null);

        $callbackScope = withIsolationScope(static function (IsolationScope $scope): IsolationScope {
            captureMessage('foo');

            return $scope;
        }, $givenScope);

        $this->assertSame($givenScope, $callbackScope);
        $this->assertSame($previousScope, SentrySdk::getIsolationScope());
    }

    public function testWithIsolationScopeRestoresPreviousScopeWhenCallbackThrows(): void
    {
        $previousScope = new IsolationScope();
        SentrySdk::getCurrentRuntimeContext()->setIsolationScope($previousScope);

        try {
            withIsolationScope(static function (): void {
                throw new \RuntimeException('foo');
            }, new IsolationScope());

            $this->fail('Expected the callback exception.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('foo', $exception->getMessage());
        }

        $this->assertSame($previousScope, SentrySdk::getIsolationScope());
    }

    public function testConfigureIsolationScopeMutatesCurrentIsolationScopeOnly(): void
    {
        $globalScope = SentrySdk::getGlobalScope();
        $globalScope->setTag('scope', 'global');

        $isolationScope = new IsolationScope();
        SentrySdk::getCurrentRuntimeContext()->setIsolationScope($isolationScope);

        $callbackScope = null;

        configureIsolationScope(static function (IsolationScope $scope) use (&$callbackScope): void {
            $callbackScope = $scope;
            $scope->setTag('scope', 'isolation');
        });

        $this->assertSame($isolationScope, $callbackScope);

        $isolationEvent = (new GlobalScope())->merge($isolationScope)->applyToEvent(Event::createEvent());
        $this->assertNotNull($isolationEvent);
        $this->assertSame(['scope' => 'isolation'], $isolationEvent->getTags());

        $globalEvent = $globalScope->merge(new IsolationScope())->applyToEvent(Event::createEvent());
        $this->assertNotNull($globalEvent);
        $this->assertSame(['scope' => 'global'], $globalEvent->getTags());
    }

    public function testGetGlobalScopeAndGetIsolationScope(): void
    {
        SentrySdk::init();

        $this->assertSame(SentrySdk::getGlobalScope(), getGlobalScope());
        $this->assertSame(SentrySdk::getIsolationScope(), getIsolationScope());
    }

    public function testGetClientReturnsCurrentAndGivenScopeClient(): void
    {
        $globalClient = $this->createMock(ClientInterface::class);
        $customClient = $this->createMock(ClientInterface::class);

        SentrySdk::init($globalClient);

        $customScope = new IsolationScope();
        $customScope->setClient($customClient);

        $this->assertSame($globalClient, getClient());
        $this->assertSame($customClient, getClient($customScope));
    }

    public function testGetLastEventId(): void
    {
        $eventId = EventId::generate();
        $client = $this->createMock(ClientInterface::class);
        $this->setClientAndIsolationScope($client);

        $this->assertNull(getLastEventId());

        $client->expects($this->once())
            ->method('captureMessage')
            ->willReturn($eventId);

        captureMessage('foo');

        $this->assertSame($eventId, getLastEventId());
    }

    public function testPushAndPopIsolationScope(): void
    {
        SentrySdk::init();

        $previousScope = getIsolationScope();
        $previousScope->setTag('baseline', 'yes');

        $pushedScope = pushIsolationScope();
        $pushedScope->setTag('pushed', 'yes');

        $this->assertNotSame($previousScope, $pushedScope);
        $this->assertSame($pushedScope, getIsolationScope());

        $this->assertTrue(popIsolationScope());
        $this->assertSame($previousScope, getIsolationScope());
        $this->assertFalse(popIsolationScope());
    }

    public function testLogsAndMetricsDoNothingForNoOpClient(): void
    {
        SentrySdk::init();

        $resolverCalls = 0;
        getIsolationScope()->setUserResolver(static function () use (&$resolverCalls) {
            ++$resolverCalls;

            return null;
        });

        logger()->warn('hello');
        metrics()->count('example', 1);

        $this->assertSame(0, $resolverCalls);
        $this->assertSame([], logger()->aggregator()->all());
    }

    public function testLoggerMetricsProfilerAndFlush(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('flush')
            ->with(null)
            ->willReturn(new Result(ResultStatus::success()));

        SentrySdk::init($client);

        $this->assertSame(Logs::getInstance(), logger());
        $this->assertSame(Metrics::getInstance(), metrics());
        $this->assertSame(Profiles::getInstance(), profiler());

        flush();
    }

    public function testAddFeatureFlagMutatesCurrentIsolationScopeOnly(): void
    {
        $globalScope = SentrySdk::getGlobalScope();

        $isolationScope = new IsolationScope();
        SentrySdk::getCurrentRuntimeContext()->setIsolationScope($isolationScope);

        addFeatureFlag('isolation-only', false);

        $isolationEvent = (new GlobalScope())->merge($isolationScope)->applyToEvent(Event::createEvent());
        $this->assertNotNull($isolationEvent);
        $this->assertSame([
            'values' => [
                [
                    'flag' => 'isolation-only',
                    'result' => false,
                ],
            ],
        ], $isolationEvent->getContexts()['flags']);

        $globalEvent = $globalScope->merge(new IsolationScope())->applyToEvent(Event::createEvent());
        $this->assertNotNull($globalEvent);
        $this->assertArrayNotHasKey('flags', $globalEvent->getContexts());
    }

    public function testStartAndEndContext(): void
    {
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();

        startContext();

        $requestScope = SentrySdk::getIsolationScope();

        $this->assertNotSame($globalScope, $requestScope);

        endContext();

        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
    }

    public function testStartContextForwardsProvidedIsolationScope(): void
    {
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();
        $isolationScope = new IsolationScope();

        startContext($isolationScope);

        $this->assertSame($isolationScope, SentrySdk::getIsolationScope());

        endContext();

        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
    }

    public function testWithContext(): void
    {
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();

        $result = withContext(function () use ($globalScope): string {
            $this->assertNotSame($globalScope, SentrySdk::getIsolationScope());

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
    }

    public function testNestedWithContextReusesOuterContext(): void
    {
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();
        $outerScope = null;
        $innerScope = null;

        withContext(function () use (&$outerScope, &$innerScope, $globalScope): void {
            $outerScope = SentrySdk::getIsolationScope();

            configureIsolationScope(static function (IsolationScope $scope): void {
                $scope->setTag('outer', 'yes');
            });

            withContext(static function () use (&$innerScope): void {
                $innerScope = SentrySdk::getIsolationScope();
            });

            $event = Event::createEvent();

            configureIsolationScope(static function (IsolationScope $scope) use (&$event): void {
                $event = SentrySdk::getGlobalScope()->merge($scope)->applyToEvent($event);
            });

            $this->assertNotSame($globalScope, SentrySdk::getIsolationScope());
            $this->assertSame('yes', $event->getTags()['outer'] ?? null);
        });

        $this->assertNotNull($outerScope);
        $this->assertNotNull($innerScope);
        $this->assertSame($outerScope, $innerScope);
        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
    }

    public function testWithContextAlwaysEndsContextWithOptionalTimeout(): void
    {
        /** @var ClientInterface&MockObject $client */
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->atLeastOnce())
            ->method('getOptions')
            ->willReturn(new Options());
        $client->expects($this->once())
            ->method('flush')
            ->with(13)
            ->willReturn(new Result(ResultStatus::success()));

        SentrySdk::init($client);

        try {
            withContext(static function (): void {
                throw new \RuntimeException('callback failed');
            }, 13);

            $this->fail('The callback exception should be rethrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('callback failed', $exception->getMessage());
        }
    }

    public function testFlushForwardsOptionalTimeout(): void
    {
        /** @var ClientInterface&MockObject $client */
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))
            ->method('flush')
            ->withConsecutive([null], [7])
            ->willReturn(new Result(ResultStatus::success()));

        SentrySdk::init($client);

        flush();
        flush(7);
    }

    public function testStartTransaction(): void
    {
        $transactionContext = new TransactionContext('foo');
        $transaction = new Transaction($transactionContext);
        $customSamplingContext = ['foo' => 'bar'];

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options());

        SentrySdk::getGlobalScope()->setClient($client);

        $transaction = startTransaction($transactionContext, $customSamplingContext);

        $this->assertSame('foo', $transaction->getName());
    }

    public function testStartSpanAndGetCurrentSpan(): void
    {
        StubTransport::$events = [];

        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $this->assertNull(getCurrentSpan());

        $segment = startSpan('GET /users', ['http.request.method' => 'GET'], false, true, 1598660000.5);

        $this->assertSame($segment, getCurrentSpan());
        $this->assertSame('GET /users', $segment->getName());
        $this->assertSame('GET', $segment->getAttributes()->toSimpleArray()['http.request.method']);
        $this->assertSame(1598660000.5, $segment->getStartTimestamp());

        $child = startSpan('SELECT');

        $this->assertSame($child, getCurrentSpan());
        $this->assertSame($segment->getSpanId(), $child->getParentSpanId());

        $child->end();
        $this->assertSame($segment, getCurrentSpan());

        $segment->end();
        $this->assertNull(getCurrentSpan());

        $this->assertCount(1, StubTransport::$events);
        $this->assertCount(2, StubTransport::$events[0]->getStreamedSpans());
    }

    public function testWithSpanRunsCallbackInActiveSpan(): void
    {
        $this->initStreamMode();
        $scope = SentrySdk::getIsolationScope();

        $result = withSpan('segment', function (StreamedSpan $segment) use ($scope): string {
            $this->assertSame($segment, getCurrentSpan());
            $this->assertSame($scope, SentrySdk::getIsolationScope());

            withSpan('child', function (StreamedSpan $child) use ($segment): void {
                $this->assertSame($segment->getSpanId(), $child->getParentSpanId());
            }, ['sentry.op' => 'db.query']);

            $this->assertSame($segment, getCurrentSpan());

            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertNull(getCurrentSpan());
        $this->assertCount(1, StubTransport::$events);

        [$child, $segment] = StubTransport::$events[0]->getStreamedSpans();

        $this->assertSame('child', $child->getName());
        $this->assertSame('db.query', $child->getAttributes()->toSimpleArray()['sentry.op']);
        $this->assertSame('segment', $segment->getName());
        $this->assertSame(StreamedSpanStatus::ok(), $segment->getStatus());
    }

    public function testWithSpanSetsErrorStatusAndRethrowsException(): void
    {
        $this->initStreamMode();
        $exception = new \RuntimeException('failed');

        try {
            withSpan('failing', static function () use ($exception): void {
                throw $exception;
            });
            $this->fail('Expected the exception to be rethrown.');
        } catch (\RuntimeException $caughtException) {
            $this->assertSame($exception, $caughtException);
        }

        $this->assertNull(getCurrentSpan());
        $this->assertCount(1, StubTransport::$events);
        $this->assertSame(StreamedSpanStatus::error(), StubTransport::$events[0]->getStreamedSpans()[0]->getStatus());
    }

    public function testWithSpanRestoresPreviousSpanWhenCallbackLeavesSpanOpen(): void
    {
        $this->initStreamMode();
        $previousSpan = startSpan('previous');

        withSpan('parent', static function (): void {
            startSpan('open');
        });

        $this->assertSame($previousSpan, getCurrentSpan());
    }

    public function testWithSpanDoesNotRestorePreviousSpanWhenCallbackStartsNewTrace(): void
    {
        $this->initStreamMode();
        startSpan('previous');

        withSpan('parent', static function (): void {
            startNewTrace();
        });

        $this->assertNull(getCurrentSpan());
    }

    public function testWithSpanRunsCallbackWhenSpanIsNotSampled(): void
    {
        $this->initStreamMode(0.0);

        $result = withSpan('unsampled', function (StreamedSpan $span): string {
            $this->assertInstanceOf(NoOpStreamedSpan::class, $span);

            return 'done';
        });

        $this->assertSame('done', $result);
    }

    public function testTraceReturnsClosureResult(): void
    {
        $returnValue = 'foo';

        $result = trace(static function () use ($returnValue): string {
            return $returnValue;
        }, new SpanContext());

        $this->assertSame($returnValue, $result);
    }

    public function testTraceCorrectlyReplacesAndRestoresCurrentSpan(): void
    {
        $transaction = new Transaction(TransactionContext::make());
        $transaction->setSampled(true);
        $outerScope = SentrySdk::getIsolationScope();
        $outerScope->setSpan($transaction);

        $this->assertSame($transaction, SentrySdk::getIsolationScope()->getSpan());

        $childSpan = null;

        trace(function (IsolationScope $scope) use ($outerScope, $transaction, &$childSpan): void {
            $childSpan = $scope->getSpan();

            $this->assertNotSame($outerScope, $scope);
            $this->assertNotSame($transaction, $childSpan);
            $this->assertSame($childSpan, SentrySdk::getIsolationScope()->getSpan());
            $this->assertNull($childSpan->getEndTimestamp());
        }, new SpanContext());

        $this->assertNotNull($childSpan);
        $this->assertNotNull($childSpan->getEndTimestamp());
        $this->assertSame($outerScope, SentrySdk::getIsolationScope());
        $this->assertSame($transaction, SentrySdk::getIsolationScope()->getSpan());

        try {
            trace(function (IsolationScope $scope) use ($transaction): void {
                $this->assertNotSame($transaction, $scope->getSpan());

                throw new \RuntimeException('Throwing should still restore the previous span');
            }, new SpanContext());
        } catch (\RuntimeException $e) {
            $this->assertSame($outerScope, SentrySdk::getIsolationScope());
            $this->assertSame($transaction, SentrySdk::getIsolationScope()->getSpan());
        }
    }

    public function testTraceDoesNotCreateSpanInStreamMode(): void
    {
        StubLogger::$logs = [];

        init([
            'traces_sample_rate' => 1.0,
            'trace_lifecycle' => 'stream',
            'default_integrations' => false,
            'logger' => StubLogger::getInstance(),
        ]);

        // Sampled on purpose, so that only the option can prevent the child span
        $transaction = new Transaction(TransactionContext::make());
        $transaction->setSampled(true);
        SentrySdk::getIsolationScope()->setSpan($transaction);

        $result = trace(function (IsolationScope $scope) use ($transaction): string {
            $this->assertSame($transaction, $scope->getSpan());

            return 'foo';
        }, new SpanContext());

        $this->assertSame('foo', $result);
        $this->assertContains([
            'level' => 'warning',
            'message' => 'trace() was called but the "trace_lifecycle" option is set to "stream", so no span is created. Use withSpan() or startSpan() instead.',
            'context' => [],
        ], StubLogger::$logs);
    }

    public function testTraceSetsAnErrorStatusWhenTheCallableThrows(): void
    {
        $transaction = new Transaction(TransactionContext::make());
        $transaction->setSampled(true);
        SentrySdk::getIsolationScope()->setSpan($transaction);

        $span = null;

        try {
            trace(static function (IsolationScope $scope) use (&$span): void {
                $span = $scope->getSpan();

                throw new \RuntimeException('failed');
            }, new SpanContext());

            $this->fail('The exception of the callable should be rethrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('failed', $exception->getMessage());
        }

        $this->assertNotNull($span);
        $this->assertSame(SpanStatus::internalError(), $span->getStatus());
    }

    public function testTraceKeepsTheStatusSetByTheCallableWhenItThrows(): void
    {
        $transaction = new Transaction(TransactionContext::make());
        $transaction->setSampled(true);
        SentrySdk::getIsolationScope()->setSpan($transaction);

        $span = null;

        try {
            trace(static function (IsolationScope $scope) use (&$span): void {
                $span = $scope->getSpan();
                $span->setStatus(SpanStatus::notFound());

                throw new \RuntimeException('failed');
            }, new SpanContext());
        } catch (\RuntimeException $exception) {
        }

        $this->assertNotNull($span);
        $this->assertSame(SpanStatus::notFound(), $span->getStatus());
    }

    public function testTraceLeavesTheStatusUnsetWhenTheCallableReturns(): void
    {
        $transaction = new Transaction(TransactionContext::make());
        $transaction->setSampled(true);
        SentrySdk::getIsolationScope()->setSpan($transaction);

        $span = trace(static function (IsolationScope $scope): ?Span {
            return $scope->getSpan();
        }, new SpanContext());

        $this->assertNotNull($span);
        $this->assertNull($span->getStatus());
    }

    public function testTraceDoesntCreateSpanIfTransactionIsNotSampled(): void
    {
        $transaction = new Transaction(TransactionContext::make());
        $transaction->setSampled(false);

        $outerScope = SentrySdk::getIsolationScope();
        $outerScope->setSpan($transaction);
        $callbackScope = null;

        trace(function (IsolationScope $scope) use ($transaction, &$callbackScope): void {
            $callbackScope = $scope;

            $this->assertSame($transaction, $scope->getSpan());
            $this->assertSame($transaction, SentrySdk::getIsolationScope()->getSpan());
        }, SpanContext::make());

        $this->assertNotSame($outerScope, $callbackScope);
        $this->assertSame($outerScope, SentrySdk::getIsolationScope());
        $this->assertSame($transaction, SentrySdk::getIsolationScope()->getSpan());
    }

    public function testTraceparentWithTracingDisabled(): void
    {
        $propagationContext = PropagationContext::fromDefaults();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('566e3688a61d4bc8'));

        SentrySdk::getCurrentRuntimeContext()->setIsolationScope(new IsolationScope($propagationContext));

        $traceParent = getTraceparent();

        $this->assertSame('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8', $traceParent);
    }

    public function testTraceparentWithTracingEnabled(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options([
                'traces_sample_rate' => 1.0,
            ]));

        SentrySdk::getGlobalScope()->setClient($client);

        $spanContext = (new SpanContext())
            ->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'))
            ->setSpanId(new SpanId('566e3688a61d4bc8'));

        $span = new Span($spanContext);

        SentrySdk::getIsolationScope()->setSpan($span);

        $traceParent = getTraceparent();

        $this->assertSame('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8', $traceParent);
    }

    public function testTraceHeadersAreEmptyWhenExternalPropagationContextIsActive(): void
    {
        $propagationContext = PropagationContext::fromDefaults();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('566e3688a61d4bc8'));

        Scope::registerExternalPropagationContext(static function (): array {
            return [
                'trace_id' => '771a43a4192642f0b136d5159a501700',
                'span_id' => '1234567890abcdef',
            ];
        });

        SentrySdk::getCurrentRuntimeContext()->setIsolationScope(new IsolationScope($propagationContext));

        $this->assertSame('', getTraceparent());
        $this->assertSame('', getBaggage());

        Scope::clearExternalPropagationContext();
    }

    public function testBaggageWithTracingDisabled(): void
    {
        $propagationContext = PropagationContext::fromDefaults();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSampleRand(0.25);

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->atLeastOnce())
            ->method('getOptions')
            ->willReturn(new Options([
                'release' => '1.0.0',
                'environment' => 'development',
            ]));

        SentrySdk::getGlobalScope()->setClient($client);
        SentrySdk::getCurrentRuntimeContext()->setIsolationScope(new IsolationScope($propagationContext));

        $baggage = getBaggage();

        $this->assertSame('sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-sample_rand=0.25,sentry-release=1.0.0,sentry-environment=development', $baggage);
        $this->assertNotNull($propagationContext->getDynamicSamplingContext());
    }

    public function testBaggageWithTracingEnabled(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->atLeastOnce())
            ->method('getOptions')
            ->willReturn(new Options([
                'traces_sample_rate' => 1.0,
                'release' => '1.0.0',
                'environment' => 'development',
            ]));

        SentrySdk::getGlobalScope()->setClient($client);

        $transactionContext = new TransactionContext();
        $transactionContext->setName('Test');
        $transactionContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $transactionContext->getMetadata()->setSampleRand(0.25);

        $transaction = startTransaction($transactionContext);

        $spanContext = new SpanContext();

        $span = $transaction->startChild($spanContext);

        SentrySdk::getIsolationScope()->setSpan($span);

        $baggage = getBaggage();

        $this->assertSame('sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-sample_rate=1,sentry-transaction=Test,sentry-release=1.0.0,sentry-environment=development,sentry-sampled=true,sentry-sample_rand=0.25', $baggage);
    }

    public function testTraceHeadersUseTheGivenScope(): void
    {
        $currentClient = $this->createMock(ClientInterface::class);
        $currentClient->method('getOptions')->willReturn(new Options(['traces_sample_rate' => 1.0]));

        SentrySdk::init($currentClient);
        SentrySdk::getIsolationScope()->setSpan(startTransaction(new TransactionContext()));

        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options(['traces_sample_rate' => 1.0]));

        $scope = new IsolationScope();
        $scope->setClient($client);
        $transaction = new Transaction(TransactionContext::make()->setSampled(true), $scope);
        $scope->setSpan($transaction);

        $this->assertSame($transaction->toTraceparent(), getTraceparent($scope));
        $this->assertSame($transaction->toBaggage(), getBaggage($scope));
    }

    public function testBaggageUsesTheGivenScopeWithoutASpan(): void
    {
        $currentClient = $this->createMock(ClientInterface::class);
        $currentClient->method('getOptions')->willReturn(new Options(['release' => 'current-scope-release']));

        SentrySdk::init($currentClient);

        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options(['release' => 'given-scope-release']));

        $scope = new IsolationScope();
        $scope->setClient($client);

        $baggage = getBaggage($scope);

        $this->assertStringContainsString('sentry-release=given-scope-release', $baggage);
        $this->assertStringNotContainsString('current-scope-release', $baggage);
    }

    public function testGetOtlpTracesEndpointUrlFallsBackToDsn(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getIntegration')
            ->with(OTLPIntegration::class)
            ->willReturn(null);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options([
                'dsn' => 'https://public@example.com/1',
            ]));

        SentrySdk::getGlobalScope()->setClient($client);

        $this->assertSame('https://example.com/api/1/integration/otlp/v1/traces/', getOtlpTracesEndpointUrl());
    }

    public function testGetOtlpTracesEndpointUrlPrefersCollectorUrl(): void
    {
        $integration = new OTLPIntegration(false, 'http://collector:4318/v1/traces');

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getIntegration')
            ->with(OTLPIntegration::class)
            ->willReturn($integration);
        $client->method('getOptions')
            ->willReturn(new Options([
                'dsn' => 'https://public@example.com/1',
            ]));

        SentrySdk::getGlobalScope()->setClient($client);

        $this->assertSame('http://collector:4318/v1/traces', getOtlpTracesEndpointUrl());
    }

    public function testContinueTrace(): void
    {
        SentrySdk::getGlobalScope()->setClient(new NoOpClient());

        $scope = new IsolationScope();
        SentrySdk::getCurrentRuntimeContext()->setIsolationScope($scope);

        $transactionContext = continueTrace(
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
            'sentry-trace_id=566e3688a61d4bc888951642d6f14a19'
        );

        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $transactionContext->getTraceId());
        $this->assertSame('566e3688a61d4bc8', (string) $transactionContext->getParentSpanId());
        $this->assertTrue($transactionContext->getParentSampled());

        $propagationContext = $scope->getPropagationContext();

        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $propagationContext->getTraceId());
        $this->assertSame('566e3688a61d4bc8', (string) $propagationContext->getParentSpanId());

        $dynamicSamplingContext = $propagationContext->getDynamicSamplingContext();

        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $dynamicSamplingContext->get('trace_id'));
        $this->assertTrue($dynamicSamplingContext->isFrozen());
    }

    public function testContinueTraceWhenOrgMismatch(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options([
                'strict_trace_continuation' => true,
                'org_id' => 1,
            ]));

        SentrySdk::getGlobalScope()->setClient($client);

        $scope = new IsolationScope();
        SentrySdk::getCurrentRuntimeContext()->setIsolationScope($scope);

        $transactionContext = continueTrace(
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
            'sentry-org_id=2'
        );

        $newTraceId = (string) $transactionContext->getTraceId();
        $newSampleRand = $transactionContext->getMetadata()->getSampleRand();

        $this->assertNotSame('566e3688a61d4bc888951642d6f14a19', $newTraceId);
        $this->assertNotEmpty($newTraceId);
        $this->assertNull($transactionContext->getParentSpanId());
        $this->assertNull($transactionContext->getParentSampled());
        $this->assertNull($transactionContext->getMetadata()->getDynamicSamplingContext());
        $this->assertNotNull($newSampleRand);

        $propagationContext = $scope->getPropagationContext();

        $this->assertSame($newTraceId, (string) $propagationContext->getTraceId());
        $this->assertNull($propagationContext->getParentSpanId());
        $this->assertNull($propagationContext->getDynamicSamplingContext());
        $this->assertSame($newSampleRand, $propagationContext->getSampleRand());
    }

    public function testContinueTraceWhenOrgMatch(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options([
                'strict_trace_continuation' => true,
                'org_id' => 1,
            ]));

        SentrySdk::getGlobalScope()->setClient($client);

        $scope = new IsolationScope();
        SentrySdk::getCurrentRuntimeContext()->setIsolationScope($scope);

        $transactionContext = continueTrace(
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
            'sentry-org_id=1'
        );

        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $transactionContext->getTraceId());
        $this->assertSame('566e3688a61d4bc8', (string) $transactionContext->getParentSpanId());
        $this->assertTrue($transactionContext->getParentSampled());

        $propagationContext = $scope->getPropagationContext();

        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $propagationContext->getTraceId());
        $this->assertSame('566e3688a61d4bc8', (string) $propagationContext->getParentSpanId());

        $dynamicSamplingContext = $propagationContext->getDynamicSamplingContext();

        $this->assertNotNull($dynamicSamplingContext);
        $this->assertSame('1', $dynamicSamplingContext->get('org_id'));
    }

    /**
     * @backupGlobals enabled
     */
    public function testStartTransactionInheritsStartupEnvironmentTrace(): void
    {
        $_SERVER['SENTRY_TRACE'] = '771a43a4192642f0b136d5159a501700-1234567890abcdef-1';
        $_SERVER['SENTRY_BAGGAGE'] = 'sentry-trace_id=771a43a4192642f0b136d5159a501700,sentry-sample_rate=0.5,sentry-sample_rand=0.25';

        init([
            'dsn' => 'https://public@example.invalid/1',
            'traces_sample_rate' => 0.0,
            'transport' => StubTransport::getInstance(),
        ]);

        $context = TransactionContext::make()->setName('console:job');
        $transaction = startTransaction($context);

        $this->assertSame('771a43a4192642f0b136d5159a501700', (string) $transaction->getTraceId());
        $this->assertSame('1234567890abcdef', (string) $transaction->getParentSpanId());
        $this->assertTrue($transaction->getSampled());
        $this->assertSame('771a43a4192642f0b136d5159a501700', $transaction->getDynamicSamplingContext()->get('trace_id'));

        // Caller's context object is not mutated in place
        $this->assertNull($context->getTraceId());

        // An explicit trace ID on TransactionContext is preserved
        $explicitTraceId = new TraceId('566e3688a61d4bc888951642d6f14a19');
        $explicitTransaction = startTransaction(TransactionContext::make()->setTraceId($explicitTraceId));

        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $explicitTransaction->getTraceId());
        $this->assertNull($explicitTransaction->getParentSpanId());
    }

    public function testStartTransactionInheritsIncomingTraceFromContinueTrace(): void
    {
        init([
            'dsn' => 'https://public@example.invalid/1',
            'traces_sample_rate' => 0.0,
            'transport' => StubTransport::getInstance(),
        ]);

        continueTrace(
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
            'sentry-trace_id=566e3688a61d4bc888951642d6f14a19'
        );

        $transaction = startTransaction(TransactionContext::make()->setName('child-command'));

        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $transaction->getTraceId());
        $this->assertSame('566e3688a61d4bc8', (string) $transaction->getParentSpanId());
        $this->assertTrue($transaction->getSampled());
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', $transaction->getDynamicSamplingContext()->get('trace_id'));
    }

    /**
     * @dataProvider continueTraceWithoutSentryBaggageDataProvider
     */
    public function testContinueTraceWithoutSentryBaggageCreatesDynamicSamplingContextFromTransaction(string $sentryTrace, string $baggage, array $options, bool $expectedSampled, string $expectedSampleRate): void
    {
        StubTransport::$events = [];

        init($options + [
            'dsn' => 'https://public@example.invalid/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'default_integrations' => false,
            'transport' => StubTransport::getInstance(),
        ]);

        $context = continueTrace($sentryTrace, $baggage);
        $context->getMetadata()->setSampleRand(0.1);

        $transaction = startTransaction($context);
        $transaction->setName('GET /named-after-start');

        $expectedEntries = [
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'sample_rate' => $expectedSampleRate,
            'transaction' => 'GET /named-after-start',
            'public_key' => 'public',
            'release' => '1.0.0',
            'environment' => 'test',
            'sampled' => $expectedSampled ? 'true' : 'false',
            'sample_rand' => '0.1',
        ];

        $this->assertSame($expectedSampled, $transaction->getSampled());
        $this->assertSame($expectedEntries, DynamicSamplingContext::fromHeader($transaction->toBaggage())->getEntries());

        // The first outgoing baggage froze the DSC
        $transaction->setName('GET /named-after-baggage');
        $transaction->finish();

        if ($expectedSampled) {
            $this->assertCount(1, StubTransport::$events);
            $this->assertSame($expectedEntries, $this->getEnvelopeTraceHeader(StubTransport::$events[0]));
        } else {
            $this->assertCount(0, StubTransport::$events);
        }
    }

    public static function continueTraceWithoutSentryBaggageDataProvider(): iterable
    {
        yield 'inherited positive decision' => [
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
            '',
            ['traces_sample_rate' => 0.25],
            true,
            '1',
        ];

        yield 'inherited negative decision' => [
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-0',
            '',
            ['traces_sample_rate' => 0.25],
            false,
            '0',
        ];

        yield 'deferred decision' => [
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8',
            '',
            ['traces_sample_rate' => 0.25],
            true,
            '0.25',
        ];

        yield 'traces_sampler overrides the inherited decision' => [
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-0',
            '',
            ['traces_sampler' => static function (): float {
                return 0.75;
            }],
            true,
            '0.75',
        ];

        yield 'third-party baggage' => [
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
            'foo=bar,bar=baz',
            ['traces_sample_rate' => 0.25],
            true,
            '1',
        ];
    }

    public function testContinueTraceKeepsUpstreamDynamicSamplingContext(): void
    {
        StubTransport::$events = [];

        init([
            'dsn' => 'https://public@example.invalid/1',
            'release' => '1.0.0',
            'traces_sample_rate' => 1.0,
            'default_integrations' => false,
            'transport' => StubTransport::getInstance(),
        ]);

        $baggage = 'sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-public_key=upstream,sentry-sample_rate=0.5,sentry-sample_rand=0.1';

        $transaction = startTransaction(continueTrace('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', 'foo=bar,' . $baggage));

        $this->assertSame($baggage, $transaction->toBaggage());

        $transaction->finish();

        $this->assertCount(1, StubTransport::$events);
        $this->assertSame([
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'public_key' => 'upstream',
            'sample_rate' => '0.5',
            'sample_rand' => '0.1',
        ], $this->getEnvelopeTraceHeader(StubTransport::$events[0]));
    }

    /**
     * @dataProvider continueTraceWithoutSentryBaggageAndSpanDataProvider
     */
    public function testContinueTraceWithoutSentryBaggageCreatesDynamicSamplingContextForErrorsWithoutSpan(array $options, array $expectedSampleRate): void
    {
        StubTransport::$events = [];

        init($options + [
            'dsn' => 'https://public@example.invalid/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'default_integrations' => false,
            'transport' => StubTransport::getInstance(),
        ]);

        continueTrace('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', 'foo=bar');
        captureMessage('foo');

        $expectedEntries = [
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'sample_rand' => (string) SentrySdk::getIsolationScope()->getPropagationContext()->getSampleRand(),
        ] + $expectedSampleRate + [
            'public_key' => 'public',
            'release' => '1.0.0',
            'environment' => 'test',
        ];

        $this->assertCount(1, StubTransport::$events);
        $this->assertSame($expectedEntries, $this->getEnvelopeTraceHeader(StubTransport::$events[0]));
        $this->assertSame($expectedEntries, DynamicSamplingContext::fromHeader(getBaggage())->getEntries());
    }

    public static function continueTraceWithoutSentryBaggageAndSpanDataProvider(): iterable
    {
        yield 'tracing enabled' => [['traces_sample_rate' => 0.25], ['sample_rate' => '0.25']];
        yield 'tracing disabled' => [[], []];
    }

    public function testStartNewTraceDetachesTheActiveSpan(): void
    {
        StubTransport::$events = [];

        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $firstJob = startSpan('first job');

        startNewTrace();

        $this->assertNull(getCurrentSpan());

        $secondJob = startSpan('second job');

        $this->assertTrue($secondJob->isSegment());
        $this->assertNotEquals($firstJob->getTraceId(), $secondJob->getTraceId());

        // Ending the first span late must not affect the new trace
        $firstJob->end();

        $this->assertSame($secondJob, getCurrentSpan());
        $this->assertSame($secondJob->toTraceparent(), getTraceparent());

        $secondJob->end();

        $this->assertNull(getCurrentSpan());
        $this->assertCount(2, StubTransport::$events);
    }

    public function testContinueTraceDetachesTheActiveSpan(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $firstJob = startSpan('first job');

        continueTrace('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', '');

        $this->assertNull(getCurrentSpan());

        $secondJob = startSpan('second job');

        $this->assertTrue($secondJob->isSegment());
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $secondJob->getTraceId());
        $this->assertSame('566e3688a61d4bc8', (string) $secondJob->getParentSpanId());

        // Ending the first span late must not affect the continued trace
        $firstJob->end();

        $this->assertSame($secondJob, getCurrentSpan());
    }

    public function testStartNewTraceResetsPropagationContext(): void
    {
        StubTransport::$events = [];

        init([
            'dsn' => 'https://public@example.invalid/1',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'default_integrations' => false,
            'transport' => StubTransport::getInstance(),
        ]);

        continueTrace(
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
            'sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-public_key=upstream,sentry-sample_rate=0.5,sentry-sample_rand=0.25'
        );

        $before = SentrySdk::getIsolationScope()->getPropagationContext();
        $first = startSpan('first');
        $first->end();

        startNewTrace();

        $after = SentrySdk::getIsolationScope()->getPropagationContext();

        $this->assertNotSame($before, $after);
        $this->assertNotSame((string) $before->getTraceId(), (string) $after->getTraceId());
        $this->assertFalse($before->getSpanId()->isEqualTo($after->getSpanId()));
        $this->assertNull($after->getParentSpanId());
        $this->assertNull($after->getParentSampled());
        $this->assertNull($after->getParentSamplingRate());
        $this->assertNull($after->getDynamicSamplingContext());
        $this->assertFalse($after->hasIncomingTrace());

        $second = startSpan('second');
        $second->end();

        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $first->getTraceId());
        $this->assertSame((string) $after->getTraceId(), (string) $second->getTraceId());
        $this->assertNull($second->getParentSpanId());
    }

    /**
     * @backupGlobals enabled
     */
    public function testStartSpanInheritsStartupEnvironmentTrace(): void
    {
        StubTransport::$events = [];

        $_SERVER['SENTRY_TRACE'] = '771a43a4192642f0b136d5159a501700-1234567890abcdef-1';
        $_SERVER['SENTRY_BAGGAGE'] = 'sentry-trace_id=771a43a4192642f0b136d5159a501700,sentry-sample_rate=0.5,sentry-sample_rand=0.25';

        init([
            'dsn' => 'https://public@example.invalid/1',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 0.0,
            'default_integrations' => false,
            'transport' => StubTransport::getInstance(),
        ]);

        $span = startSpan('console:job');

        $this->assertNotInstanceOf(NoOpStreamedSpan::class, $span);
        $this->assertSame('771a43a4192642f0b136d5159a501700', (string) $span->getTraceId());
        $this->assertSame('1234567890abcdef', (string) $span->getParentSpanId());
        $this->assertSame(\sprintf('771a43a4192642f0b136d5159a501700-%s-1', (string) $span->getSpanId()), getTraceparent());
        $this->assertSame('sentry-trace_id=771a43a4192642f0b136d5159a501700,sentry-sample_rate=0.5,sentry-sample_rand=0.25', getBaggage());

        $span->end();

        $this->assertCount(1, StubTransport::$events);
        $this->assertSame([
            'trace_id' => '771a43a4192642f0b136d5159a501700',
            'sample_rate' => '0.5',
            'sample_rand' => '0.25',
        ], $this->getEnvelopeTraceHeader(StubTransport::$events[0]));
    }

    public function testStreamModeTraceHeadersForSampledSpanAndChild(): void
    {
        StubTransport::$events = [];

        init([
            'dsn' => 'https://public@o1.example.invalid/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 0.5,
            'default_integrations' => false,
            'transport' => StubTransport::getInstance(),
        ]);

        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('1111111111111111'));
        $propagationContext->setSampleRand(0.25);

        $segment = startSpan('GET /users');

        $expectedBaggage = 'sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-sample_rate=0.5,sentry-transaction=GET%20%2Fusers,sentry-public_key=public,sentry-org_id=1,sentry-release=1.0.0,sentry-environment=test,sentry-sampled=true,sentry-sample_rand=0.25';

        $this->assertSame(\sprintf('566e3688a61d4bc888951642d6f14a19-%s-1', (string) $segment->getSpanId()), getTraceparent());
        $this->assertSame($expectedBaggage, getBaggage());

        $child = startSpan('SELECT 1');

        $this->assertSame(\sprintf('566e3688a61d4bc888951642d6f14a19-%s-1', (string) $child->getSpanId()), getTraceparent());
        $this->assertSame($expectedBaggage, getBaggage());

        $child->end();
        $this->assertSame(\sprintf('566e3688a61d4bc888951642d6f14a19-%s-1', (string) $segment->getSpanId()), getTraceparent());

        $segment->end();
        $this->assertSame('566e3688a61d4bc888951642d6f14a19-1111111111111111', getTraceparent());
    }

    public function testStreamModeFreezesDynamicSamplingContextOnFirstBaggageOrFlush(): void
    {
        StubTransport::$events = [];

        init([
            'dsn' => 'https://public@example.invalid/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'default_integrations' => false,
            'transport' => StubTransport::getInstance(),
        ]);

        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSampleRand(0.1);

        $segment = startSpan('/users/42', ['sentry.segment.name.source' => 'url']);

        // Updating name and source before first getBaggage() or flush is included
        $segment->setName('GET /users/{id}')->setAttribute('sentry.segment.name.source', 'route');

        $expectedEntries = [
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'sample_rate' => '1',
            'transaction' => 'GET /users/{id}',
            'public_key' => 'public',
            'release' => '1.0.0',
            'environment' => 'test',
            'sampled' => 'true',
            'sample_rand' => '0.1',
        ];

        $this->assertSame($expectedEntries, DynamicSamplingContext::fromHeader(getBaggage())->getEntries());

        // Subsequent renames do not alter the already-frozen DSC in headers or envelopes
        $segment->setName('GET /changed-after-freeze');
        $this->assertSame($expectedEntries, DynamicSamplingContext::fromHeader(getBaggage())->getEntries());

        $segment->end();

        $this->assertCount(1, StubTransport::$events);
        $this->assertSame($expectedEntries, $this->getEnvelopeTraceHeader(StubTransport::$events[0]));
    }

    /**
     * @dataProvider streamModeContinueTraceWithUpstreamDscDataProvider
     *
     * @param array<string, mixed>  $options
     * @param array<string, string> $expectedDscEntries
     */
    public function testStreamModeContinueTraceWithUpstreamDynamicSamplingContext(
        string $sentryTrace,
        string $baggage,
        array $options,
        bool $expectedSampled,
        array $expectedDscEntries
    ): void {
        StubTransport::$events = [];

        init($options + [
            'dsn' => 'https://public@example.invalid/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'trace_lifecycle' => 'stream',
            'default_integrations' => false,
            'transport' => StubTransport::getInstance(),
        ]);

        continueTrace($sentryTrace, $baggage);

        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();
        $upstreamDscSnapshot = $propagationContext->getDynamicSamplingContext()->getEntries();

        $span = startSpan('GET /downstream');

        if ($expectedSampled) {
            $this->assertNotInstanceOf(NoOpStreamedSpan::class, $span);
            $this->assertSame(\sprintf('566e3688a61d4bc888951642d6f14a19-%s-1', (string) $span->getSpanId()), getTraceparent());
        } else {
            $this->assertInstanceOf(NoOpStreamedSpan::class, $span);
            $this->assertSame(
                \sprintf('566e3688a61d4bc888951642d6f14a19-%s-0', (string) $propagationContext->getSpanId()),
                getTraceparent()
            );
        }

        $this->assertSame($expectedDscEntries, DynamicSamplingContext::fromHeader(getBaggage())->getEntries());
        // Updating sample_rate for the span must not mutate the propagation context's upstream DSC
        $this->assertSame($upstreamDscSnapshot, $propagationContext->getDynamicSamplingContext()->getEntries());

        $span->end();

        if ($expectedSampled) {
            $this->assertCount(1, StubTransport::$events);
            $this->assertSame($expectedDscEntries, $this->getEnvelopeTraceHeader(StubTransport::$events[0]));
        } else {
            $this->assertCount(0, StubTransport::$events);
        }
    }

    public static function streamModeContinueTraceWithUpstreamDscDataProvider(): iterable
    {
        $upstreamBaggage = 'foo=bar,sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-public_key=upstream,sentry-sample_rate=0.5,sentry-sample_rand=0.1';

        yield 'inherited positive decision keeps upstream sample_rate' => [
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
            $upstreamBaggage,
            ['traces_sample_rate' => 0.2],
            true,
            [
                'trace_id' => '566e3688a61d4bc888951642d6f14a19',
                'public_key' => 'upstream',
                'sample_rate' => '0.5',
                'sample_rand' => '0.1',
            ],
        ];

        yield 'inherited negative decision keeps upstream sample_rate' => [
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-0',
            $upstreamBaggage,
            ['traces_sample_rate' => 1.0],
            false,
            [
                'trace_id' => '566e3688a61d4bc888951642d6f14a19',
                'public_key' => 'upstream',
                'sample_rate' => '0.5',
                'sample_rand' => '0.1',
            ],
        ];

        yield 'traces_sampler updates sample_rate when sampled' => [
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-0',
            $upstreamBaggage,
            ['traces_sampler' => static function (): float {
                return 0.75;
            }],
            true,
            [
                'trace_id' => '566e3688a61d4bc888951642d6f14a19',
                'public_key' => 'upstream',
                'sample_rate' => '0.75',
                'sample_rand' => '0.1',
            ],
        ];

        yield 'traces_sampler updates sample_rate when unsampled' => [
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
            $upstreamBaggage,
            ['traces_sampler' => static function (): float {
                return 0.0;
            }],
            false,
            [
                'trace_id' => '566e3688a61d4bc888951642d6f14a19',
                'public_key' => 'upstream',
                'sample_rate' => '0',
                'sample_rand' => '0.1',
            ],
        ];

        yield 'deferred decision updates sample_rate to traces_sample_rate' => [
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8',
            $upstreamBaggage,
            ['traces_sample_rate' => 0.25],
            true,
            [
                'trace_id' => '566e3688a61d4bc888951642d6f14a19',
                'public_key' => 'upstream',
                'sample_rate' => '0.25',
                'sample_rand' => '0.1',
            ],
        ];
    }

    /**
     * @dataProvider continueTraceWithoutSentryBaggageDataProvider
     *
     * @param array<string, mixed> $options
     */
    public function testStreamModeContinueTraceWithoutSentryBaggageCreatesLocalDynamicSamplingContext(
        string $sentryTrace,
        string $baggage,
        array $options,
        bool $expectedSampled,
        string $expectedSampleRate
    ): void {
        StubTransport::$events = [];

        init($options + [
            'dsn' => 'https://public@example.invalid/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'trace_lifecycle' => 'stream',
            'default_integrations' => false,
            'transport' => StubTransport::getInstance(),
        ]);

        continueTrace($sentryTrace, $baggage);

        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();
        $propagationContext->setSampleRand(0.1);

        $span = startSpan('GET /initial');
        $span->setName('GET /named-after-start');

        $expectedEntries = [
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'sample_rate' => $expectedSampleRate,
        ] + ($expectedSampled ? ['transaction' => 'GET /named-after-start'] : []) + [
            'public_key' => 'public',
            'release' => '1.0.0',
            'environment' => 'test',
            'sampled' => $expectedSampled ? 'true' : 'false',
            'sample_rand' => '0.1',
        ];

        if ($expectedSampled) {
            $this->assertNotInstanceOf(NoOpStreamedSpan::class, $span);
            $this->assertSame(\sprintf('566e3688a61d4bc888951642d6f14a19-%s-1', (string) $span->getSpanId()), getTraceparent());
        } else {
            $this->assertInstanceOf(NoOpStreamedSpan::class, $span);
            $this->assertSame(
                \sprintf('566e3688a61d4bc888951642d6f14a19-%s-0', (string) $propagationContext->getSpanId()),
                getTraceparent()
            );
        }

        $this->assertSame($expectedEntries, DynamicSamplingContext::fromHeader(getBaggage())->getEntries());

        // The first outgoing baggage froze the DSC
        $span->setName('GET /named-after-baggage');
        $span->end();

        if ($expectedSampled) {
            $this->assertCount(1, StubTransport::$events);
            $this->assertSame($expectedEntries, $this->getEnvelopeTraceHeader(StubTransport::$events[0]));
        } else {
            $this->assertCount(0, StubTransport::$events);
        }
    }

    public function testStreamModeTraceHeadersForUnsampledNoOpSpanAndChild(): void
    {
        init([
            'dsn' => 'https://public@example.invalid/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 0.25,
            'default_integrations' => false,
            'transport' => StubTransport::getInstance(),
        ]);

        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('1111111111111111'));
        $propagationContext->setSampleRand(0.8);

        $segment = startSpan('GET /health');
        $child = startSpan('SELECT 1');

        $this->assertInstanceOf(NoOpStreamedSpan::class, $segment);
        $this->assertInstanceOf(NoOpStreamedSpan::class, $child);

        $expectedTraceparent = '566e3688a61d4bc888951642d6f14a19-1111111111111111-0';
        $expectedEntries = [
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'sample_rate' => '0.25',
            'public_key' => 'public',
            'release' => '1.0.0',
            'environment' => 'test',
            'sampled' => 'false',
            'sample_rand' => '0.8',
        ];

        $this->assertSame($expectedTraceparent, getTraceparent());
        $this->assertSame($expectedEntries, DynamicSamplingContext::fromHeader(getBaggage())->getEntries());

        $child->end();
        $this->assertSame($expectedTraceparent, getTraceparent());
        $this->assertSame($expectedEntries, DynamicSamplingContext::fromHeader(getBaggage())->getEntries());

        $segment->end();
        $this->assertSame('566e3688a61d4bc888951642d6f14a19-1111111111111111', getTraceparent());
    }

    public function testStreamModeTraceHeadersIgnoreLegacySpanAndRespectExternalPropagationContext(): void
    {
        init([
            'dsn' => 'https://public@example.invalid/1',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'default_integrations' => false,
            'transport' => StubTransport::getInstance(),
        ]);

        $scope = SentrySdk::getIsolationScope();
        $propagationContext = $scope->getPropagationContext();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('1111111111111111'));
        $propagationContext->setSampleRand(0.25);

        $legacyTransaction = new Transaction(
            TransactionContext::make()
                ->setName('legacy')
                ->setTraceId(new TraceId('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'))
                ->setSampled(false),
            $scope
        );
        $scope->setSpan($legacyTransaction);

        // Without an active streamed span, legacy span is ignored in favor of PropagationContext
        $this->assertSame('566e3688a61d4bc888951642d6f14a19-1111111111111111', getTraceparent());
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', DynamicSamplingContext::fromHeader(getBaggage())->get('trace_id'));

        // External propagation context still suppresses headers even when a legacy span is on the scope
        Scope::registerExternalPropagationContext(static function (): array {
            return [
                'trace_id' => '771a43a4192642f0b136d5159a501700',
                'span_id' => '1234567890abcdef',
            ];
        });

        try {
            $this->assertSame('', getTraceparent());
            $this->assertSame('', getBaggage());

            // An active streamed span takes precedence over the legacy span
            $span = startSpan('GET /streamed');
            $this->assertSame(\sprintf('566e3688a61d4bc888951642d6f14a19-%s-1', (string) $span->getSpanId()), getTraceparent());
            $this->assertSame('566e3688a61d4bc888951642d6f14a19', DynamicSamplingContext::fromHeader(getBaggage())->get('trace_id'));
            $span->end();
        } finally {
            Scope::clearExternalPropagationContext();
        }
    }

    public function testStreamModeTraceHeadersUseTheGivenScope(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'release' => 'current-release',
        ]), StubTransport::getInstance()));

        $currentSpan = startSpan('current');

        $otherScope = new IsolationScope();
        $otherScope->setClient(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'release' => 'other-release',
        ]), StubTransport::getInstance()));

        $otherSpan = withIsolationScope(static function () {
            return startSpan('other');
        }, $otherScope);

        $this->assertSame($otherSpan->toTraceparent(), getTraceparent($otherScope));
        $this->assertStringContainsString('sentry-release=other-release', getBaggage($otherScope));
        $this->assertStringContainsString('sentry-transaction=other', getBaggage($otherScope));

        $otherSpan->end();
        $currentSpan->end();
    }

    public function testStreamModeLinksErrorsCheckInsLogsMetricsAndFlagsToActiveSpan(): void
    {
        StubTransport::$events = [];

        init([
            'dsn' => 'https://public@example.invalid/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 0.5,
            'default_integrations' => true,
            'transport' => StubTransport::getInstance(),
        ]);

        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSampleRand(0.25);

        $segment = startSpan('GET /users/{id}', [
            'sentry.op' => 'http.server',
            'sentry.segment.name.source' => 'route',
        ]);
        $child = startSpan('SELECT 1', [
            'sentry.op' => 'db.sql.query',
            'sentry.origin' => 'auto.db',
        ]);

        addFeatureFlag('new-query', true);
        captureMessage('Query failed');
        captureCheckIn('nightly-sync', CheckInStatus::ok());
        logger()->error('Query error');
        metrics()->count('db.errors', 1);

        $child->end();
        $segment->end();
        flush();

        $eventsByType = [];
        foreach (StubTransport::$events as $event) {
            $eventsByType[(string) $event->getType()] = $event;
        }

        $this->assertArrayHasKey('event', $eventsByType);
        $this->assertArrayHasKey('check_in', $eventsByType);
        $this->assertArrayHasKey('log', $eventsByType);
        $this->assertArrayHasKey('trace_metric', $eventsByType);
        $this->assertArrayHasKey('span', $eventsByType);

        $expectedTraceContext = [
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'span_id' => (string) $child->getSpanId(),
            'parent_span_id' => (string) $segment->getSpanId(),
            'op' => 'db.sql.query',
            'origin' => 'auto.db',
        ];
        $expectedDsc = [
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'sample_rate' => '0.5',
            'transaction' => 'GET /users/{id}',
            'public_key' => 'public',
            'release' => '1.0.0',
            'environment' => 'test',
            'sampled' => 'true',
            'sample_rand' => '0.25',
        ];

        $errorEvent = $eventsByType['event'];
        $this->assertSame('GET /users/{id}', $errorEvent->getTransaction());
        $this->assertSame($expectedTraceContext, $errorEvent->getContexts()['trace']);
        $this->assertSame($expectedDsc, $this->getEnvelopeTraceHeader($errorEvent));
        $this->assertSame([['flag' => 'new-query', 'result' => true]], $errorEvent->getContexts()['flags']['values']);

        $checkInEvent = $eventsByType['check_in'];
        $this->assertSame($expectedTraceContext, $checkInEvent->getContexts()['trace']);

        $log = $eventsByType['log']->getLogs()[0];
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', $log->getTraceId());
        $this->assertSame((string) $child->getSpanId(), $log->getSpanId());

        $metric = $eventsByType['trace_metric']->getMetrics()[0];
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $metric->getTraceId());
        $this->assertSame((string) $child->getSpanId(), (string) $metric->getSpanId());

        $spansEvent = $eventsByType['span'];
        $this->assertSame($expectedDsc, $this->getEnvelopeTraceHeader($spansEvent));
        $this->assertTrue($spansEvent->getStreamedSpans()[0]->getAttributes()->toSimpleArray()['flag.evaluation.new-query']);
    }

    public function testStreamModeUnsampledSpanLinksErrorLogAndMetricWithoutPlaceholderIds(): void
    {
        StubTransport::$events = [];

        init([
            'dsn' => 'https://public@example.invalid/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 0.25,
            'default_integrations' => false,
            'transport' => StubTransport::getInstance(),
        ]);

        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('1111111111111111'));
        $propagationContext->setSampleRand(0.8);

        $segment = startSpan('GET /health');
        $child = startSpan('SELECT 1');

        $this->assertSame('GET /health', $segment->getName());

        addFeatureFlag('health-check', true);
        captureMessage('Health check failed');
        logger()->error('Health log');
        metrics()->count('health.errors', 1);

        $child->end();
        $segment->end();
        flush();

        $eventsByType = [];
        foreach (StubTransport::$events as $event) {
            $eventsByType[(string) $event->getType()] = $event;
        }

        $this->assertArrayHasKey('event', $eventsByType);
        $this->assertArrayHasKey('log', $eventsByType);
        $this->assertArrayHasKey('trace_metric', $eventsByType);
        $this->assertArrayNotHasKey('span', $eventsByType);

        $errorEvent = $eventsByType['event'];
        $this->assertSame([
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'span_id' => '1111111111111111',
        ], $errorEvent->getContexts()['trace']);
        $this->assertSame([
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'sample_rate' => '0.25',
            'public_key' => 'public',
            'release' => '1.0.0',
            'environment' => 'test',
            'sampled' => 'false',
            'sample_rand' => '0.8',
        ], $this->getEnvelopeTraceHeader($errorEvent));
        $this->assertSame([['flag' => 'health-check', 'result' => true]], $errorEvent->getContexts()['flags']['values']);

        $log = $eventsByType['log']->getLogs()[0];
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', $log->getTraceId());
        $this->assertNull($log->getSpanId());

        $metric = $eventsByType['trace_metric']->getMetrics()[0];
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $metric->getTraceId());
        $this->assertNull($metric->getSpanId());
    }

    /**
     * @return array<string, string>
     */
    private function getEnvelopeTraceHeader(Event $event): array
    {
        $envelope = (new PayloadSerializer(SentrySdk::getClient()->getOptions()))->serialize($event);

        return json_decode(explode("\n", $envelope, 2)[0], true)['trace'];
    }

    private function setClientAndIsolationScope(ClientInterface $client): IsolationScope
    {
        SentrySdk::init();

        SentrySdk::getGlobalScope()->clear();
        SentrySdk::getGlobalScope()->setTag('scope', 'global');
        SentrySdk::getGlobalScope()->setTag('global', 'yes');
        SentrySdk::getGlobalScope()->setClient($client);

        $scope = new IsolationScope();
        $scope->setTag('scope', 'isolation');
        $scope->setTag('isolation', 'yes');
        SentrySdk::getCurrentRuntimeContext()->setIsolationScope($scope);

        return $scope;
    }

    private function captureScopeConstraint(IsolationScope $isolationScope)
    {
        return $this->callback(function (IsolationScope $captureScope) use ($isolationScope): bool {
            $this->assertSame($isolationScope, $captureScope);

            $event = SentrySdk::getGlobalScope()->merge($captureScope)->applyToEvent(Event::createEvent());

            $this->assertNotNull($event);
            $this->assertSame([
                'scope' => 'isolation',
                'global' => 'yes',
                'isolation' => 'yes',
            ], $event->getTags());

            return true;
        });
    }

    /**
     * @requires extension excimer
     */
    public function testProfilerStartAndStopCaptureProfileChunk(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn(new Options([
                'profile_lifecycle' => 'manual',
                'profile_session_sample_rate' => 1.0,
            ]));

        $client->expects($this->once())
            ->method('captureEvent')
            ->with($this->callback(static function (Event $event): bool {
                return $event->getType() === EventType::profileChunk() && $event->getProfileChunk() !== null;
            }));

        SentrySdk::init($client);

        profiler()->start();

        $this->assertTrue(Profiles::getInstance()->continuousProfiler()->isRunning());

        self::busyWait(0.05);

        profiler()->stop();

        $this->assertFalse(Profiles::getInstance()->continuousProfiler()->isRunning());
    }

    /**
     * @requires extension excimer
     */
    public function testProfilerStopDoesNotStopTraceLifecycleProfiler(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn(new Options([
                'profile_lifecycle' => 'trace',
                'profile_session_sample_rate' => 1.0,
            ]));

        $client->expects($this->once())
            ->method('captureEvent')
            ->with($this->callback(static function (Event $event): bool {
                return $event->getType() === EventType::profileChunk() && $event->getProfileChunk() !== null;
            }));

        SentrySdk::init($client);

        $profiler = Profiles::getInstance()->continuousProfiler();
        $profiler->start();

        self::busyWait(0.05);

        profiler()->stop();

        $this->assertTrue($profiler->isRunning());

        $profiler->stop();
    }

    /**
     * @requires extension excimer
     */
    public function testProfilerPauseAndResumePauseAndResumeManualLifecycleProfiler(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn(new Options([
                'profile_lifecycle' => 'manual',
                'profile_session_sample_rate' => 1.0,
            ]));

        SentrySdk::init($client);

        $profiler = Profiles::getInstance()->continuousProfiler();

        profiler()->start();
        profiler()->pause();

        $this->assertTrue($profiler->isPaused());

        profiler()->resume();

        $this->assertFalse($profiler->isPaused());

        profiler()->stop();
    }

    /**
     * @requires extension excimer
     */
    public function testProfilerPauseDoesNotPauseTraceLifecycleProfiler(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn(new Options([
                'profile_lifecycle' => 'trace',
                'profile_session_sample_rate' => 1.0,
            ]));

        SentrySdk::init($client);

        $profiler = Profiles::getInstance()->continuousProfiler();
        $profiler->start();

        profiler()->pause();

        $this->assertFalse($profiler->isPaused());

        $profiler->stop();
    }

    /**
     * @requires extension excimer
     */
    public function testStartTransactionProfilesSampledTransactionsInTraceLifecycle(): void
    {
        StubTransport::$events = [];

        self::initWithProfileLifecycleTrace();

        $profiler = Profiles::getInstance()->continuousProfiler();

        $transaction = startTransaction(TransactionContext::make());

        $this->assertTrue($profiler->isRunning());

        $profilerId = $profiler->getProfilerId();

        $this->assertSame($profilerId, $transaction->getData('profiler_id'));

        self::busyWait(0.05);

        $transaction->finish();

        $this->assertFalse($profiler->isRunning());
        $this->assertCount(2, StubTransport::$events);

        [$chunkEvent, $transactionEvent] = StubTransport::$events;

        $this->assertNotNull($chunkEvent->getProfileChunk());
        $this->assertSame($profilerId, $chunkEvent->getProfileChunk()->getProfilerId());
        $this->assertSame(['profiler_id' => $profilerId], $transactionEvent->getContexts()['profile']);
    }

    /**
     * @requires extension excimer
     */
    public function testContinuousProfilerRunsUntilTheLastSampledTransactionIsFinished(): void
    {
        StubTransport::$events = [];

        self::initWithProfileLifecycleTrace();

        $profiler = Profiles::getInstance()->continuousProfiler();

        $firstTransaction = startTransaction(TransactionContext::make());
        $secondTransaction = startTransaction(TransactionContext::make());

        $profilerId = $profiler->getProfilerId();

        self::busyWait(0.05);
        $firstFinishTimestamp = microtime(true);

        $firstTransaction->finish();

        $this->assertTrue($profiler->isRunning());
        $this->assertSame($profilerId, $profiler->getProfilerId());

        self::busyWait(0.05);

        $secondTransaction->finish();

        $this->assertFalse($profiler->isRunning());

        $chunkEvents = array_values(array_filter(StubTransport::$events, static function (Event $event): bool {
            return $event->getProfileChunk() !== null;
        }));

        $this->assertCount(1, $chunkEvents);

        $payload = $chunkEvents[0]->getProfileChunk()->getFormattedData($chunkEvents[0]);

        $this->assertNotNull($payload);
        $this->assertLessThan($firstFinishTimestamp, $payload['profile']['samples'][0]['timestamp']);
    }

    /**
     * @dataProvider profileStartupCallbackProvider
     *
     * @requires extension excimer
     */
    public function testCanceledTransactionStartupReleasesItsContinuousProfilingRoot(string $callbackOption): void
    {
        self::initWithProfileLifecycleTrace();

        $profiler = Profiles::getInstance()->continuousProfiler();
        $firstTransaction = startTransaction(TransactionContext::make());

        $cancellation = new \RuntimeException('Request canceled');
        SentrySdk::setCancellationDetector(static function (\Throwable $exception) use ($cancellation): bool {
            return $exception === $cancellation;
        });

        withIsolationScope(function (IsolationScope $scope) use ($callbackOption, $cancellation): void {
            $scope->setClient(new Client(new Options([
                'traces_sample_rate' => 1.0,
                'profile_lifecycle' => 'trace',
                'profiles_sample_rate' => 1.0,
                $callbackOption => static function () use ($cancellation): void {
                    throw $cancellation;
                },
            ]), StubTransport::getInstance()));

            try {
                startTransaction(TransactionContext::make());
                $this->fail('Expected the cancellation to propagate.');
            } catch (\RuntimeException $exception) {
                $this->assertSame($cancellation, $exception);
            }
        });

        $this->assertTrue($profiler->isRunning());
        $firstTransaction->finish();
        $this->assertFalse($profiler->isRunning());
    }

    public static function profileStartupCallbackProvider(): \Generator
    {
        yield 'sampler' => ['profiles_sampler'];
        yield 'factory' => ['profiler_factory'];
    }

    /**
     * @requires extension excimer
     */
    public function testStartSpanProfilesSampledTracesInTraceLifecycle(): void
    {
        StubTransport::$events = [];

        $seenProfilerIds = [];
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'profile_session_sample_rate' => 1.0,
            'before_send_span' => static function (StreamedSpan $span) use (&$seenProfilerIds): StreamedSpan {
                $profilerId = $span->getAttributes()->get('sentry.profiler_id');
                $seenProfilerIds[$span->getName()] = $profilerId !== null ? $profilerId->getValue() : null;

                return $span;
            },
        ]), StubTransport::getInstance()));

        $profiler = Profiles::getInstance()->continuousProfiler();

        $serviceSpan = startSpan('GET /users');

        $this->assertTrue($profiler->isRunning());

        $profilerId = $profiler->getProfilerId();
        $this->assertNotNull($profilerId);

        $childSpan = startSpan('SELECT 1');

        self::busyWait(0.05);

        $childSpan->end();

        $this->assertTrue($profiler->isRunning());

        $serviceSpan->end();

        $this->assertFalse($profiler->isRunning());
        $this->assertCount(2, StubTransport::$events);

        [$chunkEvent, $spansEvent] = StubTransport::$events;

        $this->assertSame(EventType::profileChunk(), $chunkEvent->getType());
        $this->assertNotNull($chunkEvent->getProfileChunk());
        $this->assertSame($profilerId, $chunkEvent->getProfileChunk()->getProfilerId());

        $this->assertSame(EventType::spans(), $spansEvent->getType());
        $spans = $spansEvent->getStreamedSpans();
        $this->assertCount(2, $spans);

        foreach ($spans as $span) {
            $attributes = $span->getAttributes()->toSimpleArray();
            $this->assertSame($profilerId, $attributes['sentry.profiler_id']);
            $this->assertSame('0', $attributes['thread.id']);
            $this->assertSame('main', $attributes['thread.name']);
        }

        $this->assertSame([
            'SELECT 1' => $profilerId,
            'GET /users' => $profilerId,
        ], $seenProfilerIds);
    }

    /**
     * @requires extension excimer
     */
    public function testContinuousProfilerRunsUntilTheLastSampledServiceSpanIsEnded(): void
    {
        StubTransport::$events = [];

        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'profile_session_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $profiler = Profiles::getInstance()->continuousProfiler();

        $firstServiceSpan = startSpan('first');
        $secondServiceSpan = startSpan('second', [], null);

        $profilerId = $profiler->getProfilerId();
        $this->assertNotNull($profilerId);

        self::busyWait(0.05);
        $firstEndTimestamp = microtime(true);

        $firstServiceSpan->end();
        // Ending a service span again must not release another active root span
        $firstServiceSpan->end();

        $this->assertTrue($profiler->isRunning());
        $this->assertSame($profilerId, $profiler->getProfilerId());

        $childSpan = startSpan('second.child');
        $childSpan->end();

        self::busyWait(0.05);

        $secondServiceSpan->end();

        $this->assertFalse($profiler->isRunning());

        $chunkEvents = array_values(array_filter(StubTransport::$events, static function (Event $event): bool {
            return $event->getProfileChunk() !== null;
        }));

        $this->assertCount(1, $chunkEvents);
        $this->assertSame($profilerId, $chunkEvents[0]->getProfileChunk()->getProfilerId());

        $payload = $chunkEvents[0]->getProfileChunk()->getFormattedData($chunkEvents[0]);
        $this->assertNotNull($payload);
        $this->assertLessThan($firstEndTimestamp, $payload['profile']['samples'][0]['timestamp']);

        $spansByName = [];
        foreach (StubTransport::$events as $event) {
            if ($event->getType() === EventType::spans()) {
                foreach ($event->getStreamedSpans() as $span) {
                    $spansByName[$span->getName()] = $span;
                }
            }
        }

        $this->assertSame(['first', 'second.child', 'second'], array_keys($spansByName));
        foreach ($spansByName as $span) {
            $attributes = $span->getAttributes()->toSimpleArray();
            $this->assertSame($profilerId, $attributes['sentry.profiler_id']);
            $this->assertSame('0', $attributes['thread.id']);
            $this->assertSame('main', $attributes['thread.name']);
        }
    }

    /**
     * @requires extension excimer
     */
    public function testStartSpanLinksManualContinuousProfilerWithoutStoppingIt(): void
    {
        StubTransport::$events = [];

        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'profile_lifecycle' => 'manual',
            'profile_session_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $profiler = Profiles::getInstance()->continuousProfiler();

        profiler()->start();
        $profilerId = $profiler->getProfilerId();
        $this->assertNotNull($profilerId);

        $serviceSpan = startSpan('GET /users');
        $childSpan = startSpan('SELECT 1');

        self::busyWait(0.05);

        $childSpan->end();
        $serviceSpan->end();

        $this->assertTrue($profiler->isRunning());
        $this->assertSame($profilerId, $profiler->getProfilerId());

        profiler()->stop();

        $this->assertFalse($profiler->isRunning());

        $afterStopSpan = startSpan('after-stop');
        $afterStopSpan->end();

        $this->assertFalse($profiler->isRunning());

        $spansEvents = array_values(array_filter(StubTransport::$events, static function (Event $event): bool {
            return $event->getType() === EventType::spans();
        }));
        $chunkEvents = array_values(array_filter(StubTransport::$events, static function (Event $event): bool {
            return $event->getProfileChunk() !== null;
        }));

        $this->assertCount(1, $chunkEvents);
        $this->assertSame($profilerId, $chunkEvents[0]->getProfileChunk()->getProfilerId());
        $this->assertCount(2, $spansEvents);

        foreach ($spansEvents[0]->getStreamedSpans() as $span) {
            $attributes = $span->getAttributes()->toSimpleArray();
            $this->assertSame($profilerId, $attributes['sentry.profiler_id']);
            $this->assertSame('0', $attributes['thread.id']);
            $this->assertSame('main', $attributes['thread.name']);
        }

        $afterStopAttributes = $spansEvents[1]->getStreamedSpans()[0]->getAttributes()->toSimpleArray();
        $this->assertArrayNotHasKey('sentry.profiler_id', $afterStopAttributes);
        $this->assertArrayNotHasKey('thread.id', $afterStopAttributes);
        $this->assertArrayNotHasKey('thread.name', $afterStopAttributes);
    }

    private static function initWithProfileLifecycleTrace(): void
    {
        SentrySdk::init(new Client(new Options([
            'traces_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'profile_session_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));
    }

    private static function busyWait(float $seconds): void
    {
        $end = microtime(true) + $seconds;

        while (microtime(true) < $end) {
            // Burn CPU so that Excimer collects samples
        }
    }

    /**
     * @param Breadcrumb[] $expectedBreadcrumbs
     */
    private function assertScopeBreadcrumbs(IsolationScope $scope, array $expectedBreadcrumbs): void
    {
        $event = (new GlobalScope())->merge($scope)->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame($expectedBreadcrumbs, $event->getBreadcrumbs());
    }

    private function initStreamMode(float $tracesSampleRate = 1.0): void
    {
        StubTransport::$events = [];

        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => $tracesSampleRate,
        ]), StubTransport::getInstance()));
    }
}
