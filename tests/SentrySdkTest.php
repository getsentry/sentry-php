<?php

declare(strict_types=1);

namespace Sentry\Tests;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sentry\Breadcrumb;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\ClientReport\ClientReportAggregator;
use Sentry\ClientReport\Reason;
use Sentry\Event;
use Sentry\Logs\Logs;
use Sentry\Metrics\Metrics;
use Sentry\NoOpClient;
use Sentry\Options;
use Sentry\Profiling\ContinuousProfiler;
use Sentry\Profiling\Profiles;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\TraceId;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\DataCategory;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;

use function Sentry\addBreadcrumb;
use function Sentry\captureEvent;
use function Sentry\startSpan;
use function Sentry\startTransaction;

final class SentrySdkTest extends TestCase
{
    public function testInitResetsRuntimeContext(): void
    {
        $previousScope = SentrySdk::getIsolationScope();
        $previousScope->setTag('runtime', 'old');

        SentrySdk::init();

        $currentScope = SentrySdk::getIsolationScope();

        $this->assertNotSame($previousScope, $currentScope);

        $event = SentrySdk::getGlobalScope()->merge($currentScope)->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame([], $event->getTags());
    }

    public function testGetGlobalScope(): void
    {
        $scope = SentrySdk::getGlobalScope();

        $this->assertSame($scope, SentrySdk::getGlobalScope());
    }

    public function testGetIsolationScope(): void
    {
        $scope = SentrySdk::getIsolationScope();

        $this->assertSame($scope, SentrySdk::getIsolationScope());
    }

    public function testGetClientReturnsCachedNoOpFallbackBeforeInit(): void
    {
        $client = SentrySdk::getClient();

        $this->assertInstanceOf(NoOpClient::class, $client);
        $this->assertSame($client, SentrySdk::getClient());
    }

    public function testGetClientReturnsGlobalScopeClient(): void
    {
        $client = $this->createMock(ClientInterface::class);

        SentrySdk::getGlobalScope()->setClient($client);

        $this->assertSame($client, SentrySdk::getClient());
    }

    public function testGetClientReturnsIsolationScopeClientBeforeGlobalScopeClient(): void
    {
        $globalClient = $this->createMock(ClientInterface::class);
        $isolationClient = $this->createMock(ClientInterface::class);

        SentrySdk::getGlobalScope()->setClient($globalClient);
        SentrySdk::getIsolationScope()->setClient($isolationClient);

        $this->assertSame($isolationClient, SentrySdk::getClient());
    }

    public function testSettingNullClientOnIsolationScopeFallsBackToGlobalScopeClient(): void
    {
        $globalClient = $this->createMock(ClientInterface::class);
        $isolationClient = $this->createMock(ClientInterface::class);

        SentrySdk::init($globalClient);
        SentrySdk::getIsolationScope()->setClient($isolationClient);

        $this->assertSame($isolationClient, SentrySdk::getClient());

        SentrySdk::getIsolationScope()->setClient(null);

        $this->assertInstanceOf(NoOpClient::class, SentrySdk::getIsolationScope()->getClient());
        $this->assertSame($globalClient, SentrySdk::getClient());
    }

    public function testStartContextUsesSeparateIsolationScope(): void
    {
        $globalIsolationScope = SentrySdk::getIsolationScope();

        SentrySdk::startContext();

        $contextIsolationScope = SentrySdk::getIsolationScope();

        $this->assertNotSame($globalIsolationScope, $contextIsolationScope);

        SentrySdk::endContext();

        $this->assertSame($globalIsolationScope, SentrySdk::getIsolationScope());
    }

    public function testInitWithClientSetsGlobalScopeClient(): void
    {
        $client = $this->createMock(ClientInterface::class);

        SentrySdk::init($client);

        $this->assertSame($client, SentrySdk::getClient());
    }

    public function testInitWithoutClientResetsGlobalScopeClientToNoOpClient(): void
    {
        $client = $this->createMock(ClientInterface::class);

        SentrySdk::init($client);

        $this->assertSame($client, SentrySdk::getClient());

        SentrySdk::init();

        $this->assertInstanceOf(NoOpClient::class, SentrySdk::getClient());
        $this->assertInstanceOf(NoOpClient::class, SentrySdk::getGlobalScope()->getClient());
    }

    public function testInitDoesNotResetGlobalScope(): void
    {
        $globalScope = SentrySdk::getGlobalScope();
        $globalScope->setTag('baseline', 'yes');

        SentrySdk::init();

        $this->assertSame($globalScope, SentrySdk::getGlobalScope());

        $event = $globalScope->merge(new IsolationScope())->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['baseline' => 'yes'], $event->getTags());
    }

    public function testInitKeepsGlobalScopeEventProcessors(): void
    {
        $processorCalled = false;

        SentrySdk::getGlobalScope()->addEventProcessor(static function (Event $event) use (&$processorCalled): Event {
            $processorCalled = true;

            return $event;
        });

        SentrySdk::init();

        $event = SentrySdk::getGlobalScope()->merge(new IsolationScope())->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertTrue($processorCalled);
    }

    public function testStartAndEndContextIsolateScopeData(): void
    {
        SentrySdk::init();

        SentrySdk::getIsolationScope()->setTag('baseline', 'yes');

        SentrySdk::startContext();

        SentrySdk::getIsolationScope()->setTag('request', 'yes');

        SentrySdk::endContext();

        $event = Event::createEvent();
        $event = SentrySdk::getGlobalScope()->merge(SentrySdk::getIsolationScope())->applyToEvent($event);

        $this->assertArrayHasKey('baseline', $event->getTags());
        $this->assertArrayNotHasKey('request', $event->getTags());
    }

    public function testStartContextDoesNotInheritBaselineSpan(): void
    {
        SentrySdk::init();

        $baselineSpan = new Span(new SpanContext());
        SentrySdk::getIsolationScope()->setSpan($baselineSpan);

        SentrySdk::startContext();

        $this->assertNull(SentrySdk::getIsolationScope()->getSpan());

        SentrySdk::endContext();

        $this->assertSame($baselineSpan, SentrySdk::getIsolationScope()->getSpan());
    }

    public function testPushIsolationScopeForksCurrentIsolationScope(): void
    {
        SentrySdk::init();

        $previousScope = SentrySdk::getIsolationScope();
        $previousScope->setTag('baseline', 'yes');

        $pushedScope = SentrySdk::pushIsolationScope();
        $pushedScope->setTag('job', 'yes');

        $this->assertNotSame($previousScope, $pushedScope);
        $this->assertSame($pushedScope, SentrySdk::getIsolationScope());

        $event = SentrySdk::getGlobalScope()->merge($pushedScope)->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['baseline' => 'yes', 'job' => 'yes'], $event->getTags());

        $this->assertTrue(SentrySdk::popIsolationScope());
        $this->assertSame($previousScope, SentrySdk::getIsolationScope());

        $event = SentrySdk::getGlobalScope()->merge(SentrySdk::getIsolationScope())->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['baseline' => 'yes'], $event->getTags());
    }

    public function testPopIsolationScopeRestoresParentSpan(): void
    {
        SentrySdk::init();

        $parentSpan = new Span(new SpanContext());
        SentrySdk::getIsolationScope()->setSpan($parentSpan);

        SentrySdk::pushIsolationScope()->setSpan(new Span(new SpanContext()));
        SentrySdk::popIsolationScope();

        $this->assertSame($parentSpan, SentrySdk::getIsolationScope()->getSpan());
    }

    public function testPopIsolationScopeRestoresScopesInReverseOrder(): void
    {
        SentrySdk::init();

        $previousScope = SentrySdk::getIsolationScope();

        $outerScope = SentrySdk::pushIsolationScope();
        $innerScope = SentrySdk::pushIsolationScope();

        $this->assertSame($innerScope, SentrySdk::getIsolationScope());
        $this->assertTrue(SentrySdk::popIsolationScope());
        $this->assertSame($outerScope, SentrySdk::getIsolationScope());
        $this->assertTrue(SentrySdk::popIsolationScope());
        $this->assertSame($previousScope, SentrySdk::getIsolationScope());
    }

    public function testPopIsolationScopeReturnsFalseWhenNothingWasPushed(): void
    {
        SentrySdk::init();

        $currentScope = SentrySdk::getIsolationScope();

        $this->assertFalse(SentrySdk::popIsolationScope());
        $this->assertSame($currentScope, SentrySdk::getIsolationScope());
    }

    public function testPushedIsolationScopesBelongToTheCurrentContext(): void
    {
        SentrySdk::init();

        $pushedScope = SentrySdk::pushIsolationScope();

        SentrySdk::startContext();

        $contextScope = SentrySdk::getIsolationScope();

        $this->assertFalse(SentrySdk::popIsolationScope());
        $this->assertSame($contextScope, SentrySdk::getIsolationScope());

        SentrySdk::endContext();

        $this->assertSame($pushedScope, SentrySdk::getIsolationScope());
        $this->assertTrue(SentrySdk::popIsolationScope());
    }

    public function testStartContextUsesProvidedIsolationScopeAsIs(): void
    {
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();
        $span = new Span(new SpanContext());
        $isolationScope = new IsolationScope();
        $isolationScope->setSpan($span);
        $traceparent = $isolationScope->getPropagationContext()->toTraceparent();

        SentrySdk::startContext($isolationScope);

        $this->assertSame($isolationScope, SentrySdk::getIsolationScope());
        $this->assertSame($span, SentrySdk::getIsolationScope()->getSpan());
        $this->assertSame($traceparent, $this->getCurrentScopeTraceparent());

        SentrySdk::endContext();

        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
    }

    public function testStartContextCreatesFreshPropagationContext(): void
    {
        SentrySdk::init();

        $globalTraceparent = $this->getCurrentScopeTraceparent();

        SentrySdk::startContext();
        $firstContextTraceparent = $this->getCurrentScopeTraceparent();
        SentrySdk::endContext();

        SentrySdk::startContext();
        $secondContextTraceparent = $this->getCurrentScopeTraceparent();
        SentrySdk::endContext();

        $this->assertNotSame($globalTraceparent, $firstContextTraceparent);
        $this->assertNotSame($firstContextTraceparent, $secondContextTraceparent);
    }

    public function testWithContextResetsSpanAndTransactionAcrossInvocations(): void
    {
        SentrySdk::init();

        SentrySdk::withContext(function (): void {
            $transaction = startTransaction(new TransactionContext('request-1'));
            SentrySdk::getIsolationScope()->setSpan($transaction);

            $this->assertSame($transaction, SentrySdk::getIsolationScope()->getSpan());
            $this->assertSame($transaction, SentrySdk::getIsolationScope()->getTransaction());
        });

        SentrySdk::withContext(function (): void {
            $this->assertNull(SentrySdk::getIsolationScope()->getSpan());
            $this->assertNull(SentrySdk::getIsolationScope()->getTransaction());
        });
    }

    public function testNestedStartContextIsNoOp(): void
    {
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();

        SentrySdk::startContext();
        $firstContextScope = SentrySdk::getIsolationScope();

        SentrySdk::startContext();
        $secondContextScope = SentrySdk::getIsolationScope();

        $this->assertNotSame($globalScope, $firstContextScope);
        $this->assertSame($firstContextScope, $secondContextScope);

        SentrySdk::endContext();
        $this->assertSame($globalScope, SentrySdk::getIsolationScope());

        SentrySdk::endContext();
        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
    }

    public function testNestedStartContextIgnoresProvidedIsolationScope(): void
    {
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();

        SentrySdk::startContext();
        $contextScope = SentrySdk::getIsolationScope();

        SentrySdk::startContext(new IsolationScope());

        $this->assertSame($contextScope, SentrySdk::getIsolationScope());

        SentrySdk::endContext();

        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
    }

    public function testRuntimeContextStorageIsolatesConcurrentExecutions(): void
    {
        $storage = new StubRuntimeContextStorage();
        SentrySdk::setRuntimeContextStorage($storage);
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();

        $storage->switchTo('first');

        $firstScope = new IsolationScope();
        SentrySdk::startContext($firstScope);

        $firstContext = SentrySdk::getCurrentRuntimeContext();
        $firstLogsAggregator = $firstContext->getLogsAggregator();
        $firstMetricsAggregator = $firstContext->getMetricsAggregator();

        $this->assertSame($firstScope, $firstContext->getIsolationScope());

        SentrySdk::getIsolationScope()->setTag('execution', 'first');

        $storage->switchTo('second');
        SentrySdk::startContext();

        $secondContext = SentrySdk::getCurrentRuntimeContext();
        $secondScope = $secondContext->getIsolationScope();

        SentrySdk::getIsolationScope()->setTag('execution', 'second');

        $this->assertNotSame($firstContext, $secondContext);
        $this->assertNotSame($firstScope, $secondScope);
        $this->assertNotSame($firstLogsAggregator, $secondContext->getLogsAggregator());
        $this->assertNotSame($firstMetricsAggregator, $secondContext->getMetricsAggregator());

        $storage->switchTo('first');

        $this->assertSame($firstContext, SentrySdk::getCurrentRuntimeContext());
        $this->assertSame('first', $this->getCurrentScopeTag('execution'));

        $storage->switchTo('second');

        $this->assertSame($secondContext, SentrySdk::getCurrentRuntimeContext());
        $this->assertSame('second', $this->getCurrentScopeTag('execution'));

        SentrySdk::endContext();

        $this->assertSame($globalScope, SentrySdk::getIsolationScope());

        $storage->switchTo('first');

        $this->assertSame($firstContext, SentrySdk::getCurrentRuntimeContext());

        SentrySdk::endContext();

        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
        $this->assertNull($this->getCurrentScopeTag('execution'));
    }

    public function testRuntimeContextStorageCanReleaseAbandonedExecutions(): void
    {
        $storage = new StubRuntimeContextStorage();
        SentrySdk::setRuntimeContextStorage($storage);
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();

        $storage->switchTo('abandoned');
        SentrySdk::startContext();

        $abandonedContext = SentrySdk::getCurrentRuntimeContext();

        $storage->release('abandoned');

        $this->assertNotSame($abandonedContext, SentrySdk::getCurrentRuntimeContext());
        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
    }

    public function testRepeatedEndContextWithRuntimeContextStorageIsNoOp(): void
    {
        /** @var ClientInterface&MockObject $client */
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options());
        $client->expects($this->once())
            ->method('flush')
            ->willReturn(new Result(ResultStatus::success()));

        $storage = new StubRuntimeContextStorage();
        SentrySdk::setRuntimeContextStorage($storage);
        SentrySdk::init($client);

        $globalScope = SentrySdk::getIsolationScope();

        $storage->switchTo('request');
        SentrySdk::startContext();
        SentrySdk::endContext();

        $this->assertNull($storage->get());

        SentrySdk::endContext();

        $this->assertNull($storage->get());
        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
    }

    public function testInitClearsContextStoredByPreviousManager(): void
    {
        /** @var ClientInterface&MockObject $firstClient */
        $firstClient = $this->createMock(ClientInterface::class);
        $firstClient->expects($this->never())
            ->method('flush');

        /** @var ClientInterface&MockObject $secondClient */
        $secondClient = $this->createMock(ClientInterface::class);
        $secondClient->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options());
        $secondClient->expects($this->once())
            ->method('flush')
            ->willReturn(new Result(ResultStatus::success()));

        $storage = new StubRuntimeContextStorage();
        SentrySdk::setRuntimeContextStorage($storage);
        SentrySdk::init($firstClient);

        $storage->switchTo('request');
        SentrySdk::startContext();
        $previousScope = SentrySdk::getIsolationScope();

        SentrySdk::init($secondClient);

        $this->assertNull($storage->get());
        $this->assertNotSame($previousScope, SentrySdk::getIsolationScope());

        SentrySdk::endContext();

        $this->assertNull($storage->get());

        SentrySdk::startContext();

        $this->assertNotNull($storage->get());
        $this->assertSame($secondClient, SentrySdk::getClient());

        SentrySdk::endContext();
    }

    public function testReplacingRuntimeContextStorageDiscardsContextFromPreviousStorage(): void
    {
        $firstStorage = new StubRuntimeContextStorage();
        $secondStorage = new StubRuntimeContextStorage();

        SentrySdk::setRuntimeContextStorage($firstStorage);
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();

        SentrySdk::startContext();

        $this->assertNotNull($firstStorage->get());

        SentrySdk::setRuntimeContextStorage($secondStorage);

        $this->assertNull($firstStorage->get());
        $this->assertSame($globalScope, SentrySdk::getIsolationScope());

        SentrySdk::startContext();

        $this->assertNull($firstStorage->get());
        $this->assertSame(SentrySdk::getCurrentRuntimeContext(), $secondStorage->get());

        SentrySdk::endContext();
    }

    public function testUnregisteringRuntimeContextStorageRestoresProcessLocalContext(): void
    {
        $storage = new StubRuntimeContextStorage();

        SentrySdk::setRuntimeContextStorage($storage);
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();

        SentrySdk::startContext();

        $this->assertNotNull($storage->get());

        SentrySdk::setRuntimeContextStorage(null);

        $this->assertNull($storage->get());
        $this->assertSame($globalScope, SentrySdk::getIsolationScope());

        SentrySdk::startContext();

        $this->assertNull($storage->get());
        $this->assertNotSame($globalScope, SentrySdk::getIsolationScope());

        SentrySdk::endContext();

        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
    }

    public function testSettingRuntimeContextStorageKeepsGlobalFallbackContext(): void
    {
        SentrySdk::init();

        $globalContext = SentrySdk::getCurrentRuntimeContext();
        SentrySdk::getIsolationScope()->setTag('baseline', 'yes');

        SentrySdk::setRuntimeContextStorage(new StubRuntimeContextStorage());

        $this->assertSame($globalContext, SentrySdk::getCurrentRuntimeContext());
        $this->assertSame('yes', $this->getCurrentScopeTag('baseline'));
    }

    public function testEndContextFlushesClientTransportWithOptionalTimeout(): void
    {
        /** @var ClientInterface&MockObject $client */
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->atLeastOnce())
            ->method('getOptions')
            ->willReturn(new Options());
        $client->expects($this->once())
            ->method('flush')
            ->with(12)
            ->willReturn(new Result(ResultStatus::success()));

        SentrySdk::init($client);

        SentrySdk::startContext();
        SentrySdk::endContext(12);
    }

    /**
     * @requires extension excimer
     */
    public function testInitStopsAProfilerStartedWithoutClientIfTheSessionIsNotSampled(): void
    {
        $profiler = Profiles::getInstance()->continuousProfiler();
        $profiler->start();

        $this->assertTrue($profiler->isRunning());

        SentrySdk::init(new Client(new Options(['profile_session_sample_rate' => 0.0]), StubTransport::getInstance()));

        $this->assertFalse($profiler->isRunning());
    }

    /**
     * @requires extension excimer
     */
    public function testFlushSendsCollectedProfileSamplesAndKeepsProfiling(): void
    {
        StubTransport::$events = [];

        SentrySdk::init(new Client(new Options(['profile_session_sample_rate' => 1.0]), StubTransport::getInstance()));

        $profiler = Profiles::getInstance()->continuousProfiler();
        $profiler->start();

        $profilerId = $profiler->getProfilerId();

        self::busyWait(0.05);

        SentrySdk::flush();

        $this->assertTrue($profiler->isRunning());
        $this->assertSame($profilerId, $profiler->getProfilerId());
        $this->assertCount(1, StubTransport::$events);

        $profileChunk = StubTransport::$events[0]->getProfileChunk();

        $this->assertNotNull($profileChunk);
        $this->assertSame($profilerId, $profileChunk->getProfilerId());

        self::busyWait(0.05);

        $profiler->stop();

        $this->assertCount(2, StubTransport::$events);
    }

    /**
     * @requires extension excimer
     */
    public function testEndContextStopsProfilerForUnfinishedRootSpans(): void
    {
        StubTransport::$events = [];

        self::initWithProfileLifecycleTrace();

        $profiler = Profiles::getInstance()->continuousProfiler();

        SentrySdk::startContext();
        startTransaction(TransactionContext::make());

        $this->assertTrue($profiler->isRunning());

        self::busyWait(0.05);

        SentrySdk::endContext();

        $this->assertFalse($profiler->isRunning());
        $this->assertCount(1, StubTransport::$events);
        $this->assertNotNull(StubTransport::$events[0]->getProfileChunk());
    }

    /**
     * @requires extension excimer
     */
    public function testInitStopsProfilerForUnfinishedRootSpansOfTheDiscardedContext(): void
    {
        self::initWithProfileLifecycleTrace();

        $profiler = Profiles::getInstance()->continuousProfiler();

        SentrySdk::startContext();
        startTransaction(TransactionContext::make());

        $this->assertTrue($profiler->isRunning());

        SentrySdk::init();

        $this->assertFalse($profiler->isRunning());
    }

    /**
     * @requires extension excimer
     */
    public function testEndContextKeepsProfilerRunningForRootSpansOfOtherContexts(): void
    {
        self::initWithProfileLifecycleTrace();

        $profiler = Profiles::getInstance()->continuousProfiler();
        $transaction = startTransaction(TransactionContext::make());

        SentrySdk::startContext();
        startTransaction(TransactionContext::make());
        SentrySdk::endContext();

        $this->assertTrue($profiler->isRunning());

        $transaction->finish();

        $this->assertFalse($profiler->isRunning());
    }

    /**
     * @requires extension excimer
     */
    public function testEndContextStopsProfilerForUnfinishedStreamedServiceSpans(): void
    {
        StubTransport::$events = [];

        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'profile_session_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $profiler = Profiles::getInstance()->continuousProfiler();

        SentrySdk::startContext();
        startSpan('GET /users');

        $this->assertTrue($profiler->isRunning());

        self::busyWait(0.05);

        SentrySdk::endContext();

        $this->assertFalse($profiler->isRunning());
        $this->assertCount(1, StubTransport::$events);
        $this->assertNotNull(StubTransport::$events[0]->getProfileChunk());
    }

    /**
     * @requires extension excimer
     */
    public function testEndContextKeepsProfilerRunningForStreamedServiceSpansOfOtherContexts(): void
    {
        SentrySdk::init(new Client(new Options([
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'profile_session_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));

        $profiler = Profiles::getInstance()->continuousProfiler();
        $outerSpan = startSpan('outer');

        SentrySdk::startContext();
        startSpan('inner');
        SentrySdk::endContext();

        $this->assertTrue($profiler->isRunning());

        $outerSpan->end();

        $this->assertFalse($profiler->isRunning());
    }

    /**
     * @requires extension excimer
     */
    public function testEndContextKeepsProfilerRunningWhileAnotherExecutionSharesTheContext(): void
    {
        $storage = new StubRuntimeContextStorage();
        SentrySdk::setRuntimeContextStorage($storage);

        self::initWithProfileLifecycleTrace();

        $profiler = Profiles::getInstance()->continuousProfiler();

        SentrySdk::startContext();
        startTransaction(TransactionContext::make());

        // A child coroutine of the request shares its context and ends first
        $storage->share('child');
        $storage->switchTo('child');

        SentrySdk::endContext();

        $this->assertTrue($profiler->isRunning());

        $storage->switchTo('default');

        SentrySdk::endContext();

        $this->assertFalse($profiler->isRunning());
    }

    /**
     * @requires extension excimer
     */
    public function testWithContextKeepsProfilerRunningWhileAnotherExecutionSharesTheContext(): void
    {
        $storage = new StubRuntimeContextStorage();
        SentrySdk::setRuntimeContextStorage($storage);

        self::initWithProfileLifecycleTrace();

        $profiler = Profiles::getInstance()->continuousProfiler();

        SentrySdk::withContext(static function () use ($storage): void {
            startTransaction(TransactionContext::make());

            // A detached child coroutine shares the context and outlives the callback
            $storage->share('child');
        });

        $this->assertTrue($profiler->isRunning());

        $storage->switchTo('child');

        SentrySdk::endContext();

        $this->assertFalse($profiler->isRunning());
    }

    /**
     * @requires extension excimer
     */
    public function testEndContextCapturesTheProfileChunksCompletedWhileSampling(): void
    {
        StubTransport::$events = [];

        SentrySdk::init(new Client(new Options(['profile_session_sample_rate' => 1.0]), StubTransport::getInstance()));

        $profiler = new ContinuousProfiler(5);
        $previousProfiler = self::replaceContinuousProfiler($profiler);

        try {
            $profiler->start();

            SentrySdk::startContext();

            self::busyWait(0.2);

            $this->assertSame([], StubTransport::$events);

            SentrySdk::endContext();

            $this->assertTrue($profiler->isRunning());
            $this->assertGreaterThanOrEqual(2, \count(StubTransport::$events));
        } finally {
            $profiler->stop();

            self::replaceContinuousProfiler($previousProfiler);
        }
    }

    public function testFlushFlushesClientTransport(): void
    {
        /** @var ClientInterface&MockObject $client */
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('flush')
            ->with(null)
            ->willReturn(new Result(ResultStatus::success()));

        SentrySdk::init($client);

        SentrySdk::flush();
    }

    public function testFlushForwardsTimeoutToClientTransport(): void
    {
        /** @var ClientInterface&MockObject $client */
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('flush')
            ->with(5)
            ->willReturn(new Result(ResultStatus::success()));

        SentrySdk::init($client);

        SentrySdk::flush(5);
    }

    public function testFlushFlushesResourcesIndependently(): void
    {
        StubLogger::$logs = [];

        /** @var ClientInterface&MockObject $client */
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->atLeastOnce())
            ->method('getOptions')
            ->willReturn(new Options([
                'logger' => StubLogger::getInstance(),
                'send_client_reports' => true,
            ]));
        $client->expects($this->exactly(4))
            ->method('captureEvent')
            ->willReturnCallback(static function (Event $event): void {
                throw new \RuntimeException('Failed capturing ' . (string) $event->getType());
            });
        $client->expects($this->once())
            ->method('flush')
            ->with(3)
            ->willThrowException(new \RuntimeException('Failed flushing transport'));

        SentrySdk::init($client);

        Logs::getInstance()->info('log');
        Metrics::getInstance()->count('metric', 1);
        SentrySdk::getCurrentRuntimeContext()->getSpansAggregator()->add(self::createChildSpan(), $client);
        ClientReportAggregator::getInstance()->add(DataCategory::error(), Reason::beforeSend(), 1);

        SentrySdk::flush(3);

        $errors = array_filter(StubLogger::$logs, static function (array $log): bool {
            return $log['level'] === 'error';
        });

        $this->assertSame([
            'Failed to flush logs.',
            'Failed to flush metrics.',
            'Failed to flush spans.',
            'Failed to flush client reports.',
            'Failed to flush the client transport.',
        ], array_column($errors, 'message'));

        // Drain the restored client report so it does not leak into subsequent tests
        SentrySdk::init(new Client(new Options(['send_client_reports' => true]), StubTransport::getInstance()));
        ClientReportAggregator::getInstance()->flush();
        StubTransport::$events = [];
    }

    public function testFlushSendsClientReports(): void
    {
        SentrySdk::init(new Client(new Options(['send_client_reports' => true]), StubTransport::getInstance()));

        ClientReportAggregator::getInstance()->add(DataCategory::error(), Reason::beforeSend(), 2);

        SentrySdk::flush();

        $this->assertCount(1, StubTransport::$events);
        $this->assertSame('client_report', (string) StubTransport::$events[0]->getType());

        $reports = StubTransport::$events[0]->getClientReports();

        $this->assertCount(1, $reports);
        $this->assertSame('error', $reports[0]->getCategory());
        $this->assertSame('before_send', $reports[0]->getReason());
        $this->assertSame(2, $reports[0]->getQuantity());

        // The reports are sent once
        SentrySdk::flush();

        $this->assertCount(1, StubTransport::$events);
    }

    public function testFlushSendsNoClientReportWithoutDiscardedTelemetry(): void
    {
        SentrySdk::init(new Client(new Options(['send_client_reports' => true]), StubTransport::getInstance()));

        SentrySdk::flush();

        $this->assertSame([], StubTransport::$events);
    }

    public function testEndContextSendsClientReportsWithTheClientOfTheContext(): void
    {
        SentrySdk::init(new Client(new Options(['send_client_reports' => true]), StubTransport::getInstance()));

        SentrySdk::startContext();

        ClientReportAggregator::getInstance()->add(DataCategory::transaction(), Reason::sampleRate(), 1);

        SentrySdk::endContext();

        $this->assertCount(1, StubTransport::$events);
        $this->assertSame('client_report', (string) StubTransport::$events[0]->getType());

        $reports = StubTransport::$events[0]->getClientReports();

        $this->assertCount(1, $reports);
        $this->assertSame('transaction', $reports[0]->getCategory());
        $this->assertSame('sample_rate', $reports[0]->getReason());
        $this->assertSame(1, $reports[0]->getQuantity());
    }

    /**
     * @dataProvider cancellationCallbackDataProvider
     */
    public function testCancellationPropagatesFromSdkCallbacks(?string $option, callable $capture): void
    {
        $cancellation = new \RuntimeException('Request canceled');
        SentrySdk::setCancellationDetector(static function (\Throwable $exception) use ($cancellation): bool {
            return $exception === $cancellation;
        });
        $cancel = static function () use ($cancellation): void {
            throw $cancellation;
        };
        $options = ['traces_sample_rate' => 1.0];
        if ($option !== null) {
            $options[$option] = $cancel;
        }
        SentrySdk::init(new Client(new Options($options), StubTransport::getInstance()));

        try {
            $capture($cancel);
            $this->fail('Expected the cancellation to propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public static function cancellationCallbackDataProvider(): \Generator
    {
        yield 'breadcrumb' => ['before_breadcrumb', static function (): void {
            addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'test'));
        }];

        $startTransaction = static function (): void {
            startTransaction(TransactionContext::make());
        };
        yield 'trace sampler' => ['traces_sampler', $startTransaction];
        yield 'profile sampler' => ['profiles_sampler', $startTransaction];

        yield 'event processor' => [null, static function (callable $cancel): void {
            SentrySdk::getIsolationScope()->addEventProcessor($cancel);
            captureEvent(Event::createEvent());
        }];
        yield 'user resolver' => [null, static function (callable $cancel): void {
            SentrySdk::getIsolationScope()->setUserResolver($cancel);
            captureEvent(Event::createEvent());
        }];
        yield 'log' => ['before_send_log', static function (): void {
            Logs::getInstance()->info('message');
        }];
        yield 'metric' => ['before_send_metric', static function (): void {
            Metrics::getInstance()->count('counter', 1);
        }];
    }

    public function testEndContextReleasesTheContextWhenFlushingIsCanceled(): void
    {
        $cancellation = new \RuntimeException('Request canceled');
        SentrySdk::setCancellationDetector(static function (\Throwable $exception) use ($cancellation): bool {
            return $exception === $cancellation;
        });

        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options());
        $client->expects($this->once())->method('flush')->willThrowException($cancellation);
        SentrySdk::init($client);
        $isolationScope = SentrySdk::getIsolationScope();
        SentrySdk::startContext();

        try {
            SentrySdk::endContext();
            $this->fail('Expected the cancellation to propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame($isolationScope, SentrySdk::getIsolationScope());
    }

    public function testEndContextFlushesResourcesIndependently(): void
    {
        StubLogger::$logs = [];

        /** @var ClientInterface&MockObject $client */
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->atLeastOnce())
            ->method('getOptions')
            ->willReturn(new Options(['logger' => StubLogger::getInstance()]));
        $client->expects($this->exactly(3))
            ->method('captureEvent')
            ->willReturnCallback(static function (Event $event): void {
                throw new \RuntimeException('Failed capturing ' . (string) $event->getType());
            });
        $client->expects($this->once())
            ->method('flush')
            ->willThrowException(new \RuntimeException('Failed flushing transport'));

        SentrySdk::init($client);
        SentrySdk::startContext();

        Logs::getInstance()->info('log');
        Metrics::getInstance()->count('metric', 1);
        SentrySdk::getCurrentRuntimeContext()->getSpansAggregator()->add(self::createChildSpan(), $client);

        SentrySdk::endContext();

        $errors = array_filter(StubLogger::$logs, static function (array $log): bool {
            return $log['level'] === 'error';
        });

        $this->assertSame([
            'Failed to flush logs while ending a runtime context.',
            'Failed to flush trace metrics while ending a runtime context.',
            'Failed to flush spans while ending a runtime context.',
            'Failed to flush the client transport while ending a runtime context.',
        ], array_column($errors, 'message'));
    }

    public function testEndContextSendsOnlyTheSpansOfTheContext(): void
    {
        $client = new Client(new Options(), StubTransport::getInstance());
        SentrySdk::init($client);

        $globalSpan = self::createChildSpan();
        SentrySdk::getCurrentRuntimeContext()->getSpansAggregator()->add($globalSpan, $client);

        SentrySdk::startContext();
        $contextSpan = self::createChildSpan();
        SentrySdk::getCurrentRuntimeContext()->getSpansAggregator()->add($contextSpan, $client);
        SentrySdk::endContext();

        $this->assertCount(1, StubTransport::$events);
        $this->assertCount(1, StubTransport::$events[0]->getStreamedSpans());
        $this->assertSame($contextSpan->getSpanId(), StubTransport::$events[0]->getStreamedSpans()[0]->getSpanId());

        SentrySdk::flush();

        $this->assertCount(2, StubTransport::$events);
        $this->assertCount(1, StubTransport::$events[1]->getStreamedSpans());
        $this->assertSame($globalSpan->getSpanId(), StubTransport::$events[1]->getStreamedSpans()[0]->getSpanId());
    }

    public function testWithContextReturnsCallbackResultAndRestoresGlobalIsolationScope(): void
    {
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();
        $callbackScope = null;

        $result = SentrySdk::withContext(static function () use (&$callbackScope): string {
            $callbackScope = SentrySdk::getIsolationScope();

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertNotNull($callbackScope);
        $this->assertNotSame($globalScope, $callbackScope);
        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
    }

    public function testNestedWithContextReusesOuterContext(): void
    {
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();
        $outerScope = null;
        $innerScope = null;
        $outerContextId = null;
        $innerContextId = null;

        SentrySdk::withContext(function () use (&$outerScope, &$innerScope, &$outerContextId, &$innerContextId, $globalScope): void {
            $outerScope = SentrySdk::getIsolationScope();
            $outerContextId = SentrySdk::getCurrentRuntimeContext()->getId();

            SentrySdk::getIsolationScope()->setTag('outer', 'yes');

            SentrySdk::withContext(static function () use (&$innerScope, &$innerContextId): void {
                $innerScope = SentrySdk::getIsolationScope();
                $innerContextId = SentrySdk::getCurrentRuntimeContext()->getId();
            });

            $event = Event::createEvent();

            $event = SentrySdk::getGlobalScope()->merge(SentrySdk::getIsolationScope())->applyToEvent($event);

            $this->assertNotSame($globalScope, SentrySdk::getIsolationScope());
            $this->assertSame('yes', $event->getTags()['outer'] ?? null);
            $this->assertSame($outerContextId, SentrySdk::getCurrentRuntimeContext()->getId());
        });

        $this->assertNotNull($outerScope);
        $this->assertNotNull($innerScope);
        $this->assertNotNull($outerContextId);
        $this->assertNotNull($innerContextId);
        $this->assertSame($outerScope, $innerScope);
        $this->assertSame($outerContextId, $innerContextId);
        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
    }

    public function testWithContextEndsContextWhenCallbackThrows(): void
    {
        SentrySdk::init();

        $globalScope = SentrySdk::getIsolationScope();
        $callbackScope = null;

        try {
            SentrySdk::withContext(static function () use (&$callbackScope): void {
                $callbackScope = SentrySdk::getIsolationScope();

                throw new \RuntimeException('boom');
            });

            $this->fail('The callback exception should be rethrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        $this->assertNotNull($callbackScope);
        $this->assertNotSame($globalScope, $callbackScope);
        $this->assertSame($globalScope, SentrySdk::getIsolationScope());
    }

    /**
     * @backupGlobals enabled
     */
    public function testGlobalContextReadsTraceFromEnvironmentVariables(): void
    {
        $_SERVER['SENTRY_TRACE'] = '771a43a4192642f0b136d5159a501700-1234567890abcdef-1';
        $_SERVER['SENTRY_BAGGAGE'] = 'sentry-trace_id=771a43a4192642f0b136d5159a501700';

        SentrySdk::init(new Client(new Options(), StubTransport::getInstance()));

        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();

        $this->assertSame('771a43a4192642f0b136d5159a501700', (string) $propagationContext->getTraceId());
        $this->assertSame('1234567890abcdef', (string) $propagationContext->getParentSpanId());
        $this->assertTrue($propagationContext->getParentSampled());
        $this->assertNotNull($propagationContext->getDynamicSamplingContext());
        $this->assertSame('771a43a4192642f0b136d5159a501700', $propagationContext->getDynamicSamplingContext()->get('trace_id'));
    }

    /**
     * @backupGlobals enabled
     */
    public function testGlobalContextAppliesStrictTraceContinuationWhenClientBoundAfterGetClientCheck(): void
    {
        $_SERVER['SENTRY_TRACE'] = '771a43a4192642f0b136d5159a501700-1234567890abcdef-1';
        $_SERVER['SENTRY_BAGGAGE'] = 'sentry-trace_id=771a43a4192642f0b136d5159a501700,sentry-org_id=2';

        SentrySdk::init(new NoOpClient());

        // Simulates framework bootstrap (e.g. sentry-laravel) checking getClient() before binding the client on GlobalScope.
        $this->assertInstanceOf(NoOpClient::class, SentrySdk::getClient());

        SentrySdk::getGlobalScope()->setClient(new Client(new Options([
            'strict_trace_continuation' => true,
            'org_id' => 1,
        ]), StubTransport::getInstance()));

        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();

        $this->assertNotSame('771a43a4192642f0b136d5159a501700', (string) $propagationContext->getTraceId());
        $this->assertNull($propagationContext->getParentSpanId());
        $this->assertNull($propagationContext->getDynamicSamplingContext());
    }

    /**
     * @backupGlobals enabled
     */
    public function testStartContextDoesNotInheritStartupEnvironmentTrace(): void
    {
        $_SERVER['SENTRY_TRACE'] = '771a43a4192642f0b136d5159a501700-1234567890abcdef-1';
        $_SERVER['SENTRY_BAGGAGE'] = 'sentry-trace_id=771a43a4192642f0b136d5159a501700';

        SentrySdk::init(new Client(new Options(['traces_sample_rate' => 1.0]), StubTransport::getInstance()));

        $this->assertSame(
            '771a43a4192642f0b136d5159a501700',
            (string) SentrySdk::getIsolationScope()->getPropagationContext()->getTraceId()
        );

        SentrySdk::withContext(function (): void {
            $contextPropagation = SentrySdk::getIsolationScope()->getPropagationContext();

            $this->assertNotSame('771a43a4192642f0b136d5159a501700', (string) $contextPropagation->getTraceId());
            $this->assertNull($contextPropagation->getParentSpanId());

            $transaction = startTransaction(TransactionContext::make()->setName('GET /worker-request'));

            $this->assertNotSame('771a43a4192642f0b136d5159a501700', (string) $transaction->getTraceId());
            $this->assertNull($transaction->getParentSpanId());
        });
    }

    public function testSentrySdkMethodsHaveMatchingNamespaceFunctions(): void
    {
        $sentrySdkReflection = new \ReflectionClass(SentrySdk::class);
        $sdkOnlyMethods = [
            'getCurrentRuntimeContext',
            'isCancellation',
            'setCancellationDetector',
            'setRuntimeContextStorage',
        ];

        $sdkMethods = [];
        foreach ($sentrySdkReflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (!$method->isStatic() || \in_array($method->getName(), $sdkOnlyMethods, true)) {
                continue;
            }

            $sdkMethods[$method->getName()] = $method;
        }

        $namespaceFunctions = [];
        foreach (get_defined_functions()['user'] as $functionName) {
            if (strpos($functionName, 'sentry\\') !== 0) {
                continue;
            }

            $reflection = new \ReflectionFunction($functionName);
            if ($reflection->getFileName() !== realpath(__DIR__ . '/../src/functions.php')) {
                continue;
            }

            $namespaceFunctions[$reflection->getShortName()] = $reflection;
        }

        foreach ($sdkMethods as $name => $method) {
            $this->assertArrayHasKey(
                $name,
                $namespaceFunctions,
                \sprintf('Expected Sentry\\%s() to exist for SentrySdk::%s().', $name, $name)
            );

            if ($name === 'init') {
                continue;
            }

            $function = $namespaceFunctions[$name];

            $this->assertSame(
                $this->describeSignature($method),
                $this->describeSignature($function),
                \sprintf('Signature mismatch between SentrySdk::%s() and Sentry\\%s().', $name, $name)
            );
        }
    }

    /**
     * @return array{parameters: list<array<string, mixed>>, returnType: ?string}
     */
    private function describeSignature(\ReflectionFunctionAbstract $reflection): array
    {
        $parameters = [];

        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();
            $parameters[] = [
                'name' => $parameter->getName(),
                'type' => $type instanceof \ReflectionNamedType ? ($type->allowsNull() ? '?' : '') . $type->getName() : null,
                'optional' => $parameter->isOptional(),
                'hasDefault' => $parameter->isDefaultValueAvailable(),
                'default' => $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
            ];
        }

        $returnType = $reflection->getReturnType();

        return [
            'parameters' => $parameters,
            'returnType' => $returnType instanceof \ReflectionNamedType ? ($returnType->allowsNull() ? '?' : '') . $returnType->getName() : null,
        ];
    }

    private function getCurrentScopeTraceparent(): string
    {
        $traceparent = '';

        $traceparent = SentrySdk::getIsolationScope()->getPropagationContext()->toTraceparent();

        return $traceparent;
    }

    private function getCurrentScopeTag(string $key): ?string
    {
        $event = SentrySdk::getGlobalScope()->merge(SentrySdk::getIsolationScope())->applyToEvent(Event::createEvent());

        return $event !== null ? $event->getTags()[$key] ?? null : null;
    }

    private static function createChildSpan(): StreamedSpan
    {
        $segment = new StreamedSpan('job', TraceId::generate());
        $span = new StreamedSpan('SELECT', $segment->getTraceId(), [], $segment->getSpanId(), $segment);
        $span->end();

        return $span;
    }

    private static function initWithProfileLifecycleTrace(): void
    {
        SentrySdk::init(new Client(new Options([
            'traces_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'profile_session_sample_rate' => 1.0,
        ]), StubTransport::getInstance()));
    }

    /**
     * Replaces the continuous profiler of the SDK, so that a test can complete chunks quickly, and
     * returns the previous one.
     */
    private static function replaceContinuousProfiler(ContinuousProfiler $continuousProfiler): ContinuousProfiler
    {
        $profiles = Profiles::getInstance();
        $previousContinuousProfiler = $profiles->continuousProfiler();

        $reflectionProperty = new \ReflectionProperty(Profiles::class, 'continuousProfiler');
        if (\PHP_VERSION_ID < 80100) {
            $reflectionProperty->setAccessible(true);
        }
        $reflectionProperty->setValue($profiles, $continuousProfiler);
        if (\PHP_VERSION_ID < 80100) {
            $reflectionProperty->setAccessible(false);
        }

        return $previousContinuousProfiler;
    }

    private static function busyWait(float $seconds): void
    {
        $end = microtime(true) + $seconds;

        while (microtime(true) < $end) {
            // Burn CPU so that Excimer collects samples
        }
    }
}
