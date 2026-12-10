<?php

declare(strict_types=1);

namespace Sentry\Tests\State;

use PHPUnit\Framework\TestCase;
use Sentry\CheckInStatus;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\EventId;
use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;
use Sentry\NoOpClient;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\State\EventRecorder;
use Sentry\State\IsolationScope;
use Sentry\Util\SentryUid;

final class EventRecorderTest extends TestCase
{
    public function testCaptureMessagePassesIsolationScopeAndStoresLastEventId(): void
    {
        $eventId = EventId::generate();
        $hint = new EventHint();
        $client = $this->createMock(ClientInterface::class);
        $isolationScope = $this->setClientAndIsolationScope($client);

        $client->expects($this->once())
            ->method('captureMessage')
            ->with('foo', Severity::debug(), $this->callback(function (IsolationScope $scope) use ($isolationScope): bool {
                return $this->isCaptureScope($scope, $isolationScope);
            }), $hint)
            ->willReturn($eventId);

        $this->assertSame($eventId, EventRecorder::captureMessage('foo', Severity::debug(), $hint, $isolationScope));
        $this->assertSame($eventId, SentrySdk::getLastEventId());
    }

    public function testCaptureExceptionPassesIsolationScopeAndStoresLastEventId(): void
    {
        $eventId = EventId::generate();
        $exception = new \RuntimeException('foo');
        $hint = new EventHint();
        $client = $this->createMock(ClientInterface::class);
        $isolationScope = $this->setClientAndIsolationScope($client);

        $client->expects($this->once())
            ->method('captureException')
            ->with($exception, $this->callback(function (IsolationScope $scope) use ($isolationScope): bool {
                return $this->isCaptureScope($scope, $isolationScope);
            }), $hint)
            ->willReturn($eventId);

        $this->assertSame($eventId, EventRecorder::captureException($exception, $hint, $isolationScope));
        $this->assertSame($eventId, SentrySdk::getLastEventId());
    }

    public function testCaptureEventPassesIsolationScopeAndStoresLastEventId(): void
    {
        $event = Event::createEvent();
        $hint = new EventHint();
        $client = $this->createMock(ClientInterface::class);
        $isolationScope = $this->setClientAndIsolationScope($client);

        $client->expects($this->once())
            ->method('captureEvent')
            ->with($event, $hint, $this->callback(function (IsolationScope $scope) use ($isolationScope): bool {
                return $this->isCaptureScope($scope, $isolationScope);
            }))
            ->willReturn($event->getId());

        $this->assertSame($event->getId(), EventRecorder::captureEvent($event, $hint, $isolationScope));
        $this->assertSame($event->getId(), SentrySdk::getLastEventId());
    }

    public function testCaptureLastErrorPassesIsolationScopeAndStoresLastEventId(): void
    {
        $eventId = EventId::generate();
        $hint = new EventHint();
        $client = $this->createMock(ClientInterface::class);
        $isolationScope = $this->setClientAndIsolationScope($client);

        $client->expects($this->once())
            ->method('captureLastError')
            ->with($this->callback(function (IsolationScope $scope) use ($isolationScope): bool {
                return $this->isCaptureScope($scope, $isolationScope);
            }), $hint)
            ->willReturn($eventId);

        $this->assertSame($eventId, EventRecorder::captureLastError($hint, $isolationScope));
        $this->assertSame($eventId, SentrySdk::getLastEventId());
    }

    public function testCaptureEventDoesNotClearLastEventIdWhenClientReturnsNull(): void
    {
        $event = Event::createEvent();
        $previousEventId = EventId::generate();
        $client = $this->createMock(ClientInterface::class);
        $isolationScope = $this->setClientAndIsolationScope($client);
        SentrySdk::getCurrentRuntimeContext()->setLastEventId($previousEventId);

        $client->expects($this->once())
            ->method('captureEvent')
            ->with($event, null, $this->callback(function (IsolationScope $scope) use ($isolationScope): bool {
                return $this->isCaptureScope($scope, $isolationScope);
            }))
            ->willReturn(null);

        $this->assertNull(EventRecorder::captureEvent($event));
        $this->assertSame($previousEventId, SentrySdk::getLastEventId());
    }

    public function testCaptureCheckInCreatesEventAndDoesNotOverwriteLastEventId(): void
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
        $isolationScope = $this->setClientAndIsolationScope($client);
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
            }), null, $this->callback(function (IsolationScope $scope) use ($isolationScope): bool {
                return $this->isCaptureScope($scope, $isolationScope);
            }))
            ->willReturn($eventId);

        $this->assertSame($checkInId, EventRecorder::captureCheckIn(
            'test-crontab',
            CheckInStatus::ok(),
            10,
            $monitorConfig,
            $checkInId,
            $isolationScope
        ));
        $this->assertSame($previousEventId, SentrySdk::getLastEventId());
    }

    /**
     * @dataProvider nonErrorEventDataProvider
     */
    public function testCaptureNonErrorEventDoesNotOverwriteLastEventId(Event $event): void
    {
        $previousEventId = EventId::generate();
        $client = $this->createMock(ClientInterface::class);
        $isolationScope = $this->setClientAndIsolationScope($client);
        SentrySdk::getCurrentRuntimeContext()->setLastEventId($previousEventId);

        $client->expects($this->once())
            ->method('captureEvent')
            ->with($event, null, $this->callback(function (IsolationScope $scope) use ($isolationScope): bool {
                return $this->isCaptureScope($scope, $isolationScope);
            }))
            ->willReturn($event->getId());

        $this->assertSame($event->getId(), EventRecorder::captureEvent($event, null, $isolationScope));
        $this->assertSame($previousEventId, SentrySdk::getLastEventId());
    }

    public static function nonErrorEventDataProvider(): \Generator
    {
        yield 'transaction' => [Event::createTransaction()];
        yield 'check_in' => [Event::createCheckIn()];
        yield 'logs' => [Event::createLogs()];
        yield 'metrics' => [Event::createMetrics()];
        yield 'profile_chunk' => [Event::createProfileChunk()];
        yield 'client_report' => [Event::createClientReport()];
    }

    public function testCaptureCheckInReturnsNullForNoOpClient(): void
    {
        SentrySdk::init(new NoOpClient());
        $eventId = EventId::generate();
        SentrySdk::getCurrentRuntimeContext()->setLastEventId($eventId);

        $this->assertNull(EventRecorder::captureCheckIn('test-crontab', CheckInStatus::ok()));
        $this->assertSame($eventId, SentrySdk::getLastEventId());
    }

    public function testCaptureDoesNotClearLastEventIdForNoOpClient(): void
    {
        SentrySdk::init(new NoOpClient());
        $eventId = EventId::generate();
        SentrySdk::getCurrentRuntimeContext()->setLastEventId($eventId);

        $this->assertNull(EventRecorder::captureMessage('foo'));
        $this->assertNull(EventRecorder::captureException(new \RuntimeException('foo')));
        $this->assertNull(EventRecorder::captureEvent(Event::createEvent()));
        $this->assertNull(EventRecorder::captureLastError());
        $this->assertSame($eventId, SentrySdk::getLastEventId());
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

    private function isCaptureScope(IsolationScope $captureScope, IsolationScope $isolationScope): bool
    {
        $this->assertSame($isolationScope, $captureScope);

        $event = SentrySdk::getGlobalScope()->merge($captureScope)->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame([
            'scope' => 'isolation',
            'global' => 'yes',
            'isolation' => 'yes',
        ], $event->getTags());

        return true;
    }
}
