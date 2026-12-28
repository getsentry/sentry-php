<?php

declare(strict_types=1);

namespace Sentry\Tests\ClientReport;

use PHPUnit\Framework\TestCase;
use Sentry\Attachment\Attachment;
use Sentry\Client;
use Sentry\ClientReport\ClientReportAggregator;
use Sentry\ClientReport\Reason;
use Sentry\Event;
use Sentry\EventType;
use Sentry\Logs\Log;
use Sentry\Logs\LogLevel;
use Sentry\Metrics\Types\CounterMetric;
use Sentry\Metrics\Types\DistributionMetric;
use Sentry\NoOpClient;
use Sentry\Options;
use Sentry\Profiling\Profile;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\Tests\StubLogger;
use Sentry\Tests\StubTransport;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\TraceId;
use Sentry\Transport\DataCategory;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Sentry\Unit;

use function Sentry\captureMessage;

class ClientReportAggregatorTest extends TestCase
{
    use ClientReportAssertions;

    protected function setUp(): void
    {
        ini_set('zend.exception_ignore_args', '0');
        StubTransport::$events = [];
        SentrySdk::init(new Client(new Options([
            'logger' => StubLogger::getInstance(),
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));
        StubLogger::$logs = [];
    }

    public function testAddClientReport(): void
    {
        ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::eventProcessor(), 10);
        ClientReportAggregator::getInstance()->add(DataCategory::error(), Reason::beforeSend(), 10);
        ClientReportAggregator::getInstance()->flush();

        $this->assertCount(1, StubTransport::$events);
        $reports = StubTransport::$events[0]->getClientReports();
        $this->assertCount(2, $reports);

        $report = $reports[0];
        $this->assertSame(DataCategory::profile()->getValue(), $report->getCategory());
        $this->assertSame(Reason::eventProcessor()->getValue(), $report->getReason());
        $this->assertSame(10, $report->getQuantity());

        $report = $reports[1];
        $this->assertSame(DataCategory::error()->getValue(), $report->getCategory());
        $this->assertSame(Reason::beforeSend()->getValue(), $report->getReason());
        $this->assertSame(10, $report->getQuantity());
    }

    public function testClientReportAggregation(): void
    {
        ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::eventProcessor(), 10);
        ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::eventProcessor(), 10);
        ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::eventProcessor(), 10);
        ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::eventProcessor(), 10);
        ClientReportAggregator::getInstance()->flush();

        $this->assertCount(1, StubTransport::$events);
        $reports = StubTransport::$events[0]->getClientReports();
        $this->assertCount(1, $reports);

        $report = $reports[0];
        $this->assertSame(DataCategory::profile()->getValue(), $report->getCategory());
        $this->assertSame(Reason::eventProcessor()->getValue(), $report->getReason());
        $this->assertSame(40, $report->getQuantity());
    }

    public function testFlushDoesNotOverwriteLastEventId(): void
    {
        $eventId = captureMessage('foo');

        $this->assertNotNull($eventId);
        $this->assertSame($eventId, SentrySdk::getLastEventId());

        ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::eventProcessor(), 10);
        ClientReportAggregator::getInstance()->flush();

        $this->assertSame($eventId, SentrySdk::getLastEventId());
    }

    public function testNegativeQuantityDiscarded(): void
    {
        ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::eventProcessor(), -10);
        ClientReportAggregator::getInstance()->flush();

        $this->assertEmpty(StubTransport::$events);
        $this->assertNotEmpty(StubLogger::$logs);
        $this->assertSame(['level' => 'debug', 'message' => 'Dropping Client report with category={category} and reason={reason} because quantity is zero or negative ({quantity})', 'context' => ['category' => 'profile', 'reason' => 'event_processor', 'quantity' => -10]], StubLogger::$logs[0]);
    }

    public function testZeroQuantityDiscarded(): void
    {
        ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::eventProcessor(), 0);
        ClientReportAggregator::getInstance()->flush();

        $this->assertEmpty(StubTransport::$events);
        $this->assertCount(1, StubLogger::$logs);
        $this->assertSame(['level' => 'debug', 'message' => 'Dropping Client report with category={category} and reason={reason} because quantity is zero or negative ({quantity})', 'context' => ['category' => 'profile', 'reason' => 'event_processor', 'quantity' => 0]], StubLogger::$logs[0]);
    }

    public function testNegativeQuantityDiscardedWhenNoClientIsBound(): void
    {
        SentrySdk::init(new NoOpClient());

        ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::eventProcessor(), -10);

        SentrySdk::init(new Client(new Options([
            'logger' => StubLogger::getInstance(),
        ]), StubTransport::getInstance()));
        StubLogger::$logs = [];

        ClientReportAggregator::getInstance()->flush();

        $this->assertEmpty(StubTransport::$events);
        $this->assertEmpty(StubLogger::$logs);
    }

    public function testAddEventForError(): void
    {
        $event = Event::createEvent();
        $event->setAttachments([
            Attachment::fromBytes('foo.txt', 'foo'),
            Attachment::fromBytes('bar.txt', 'barbaz'),
        ]);

        ClientReportAggregator::getInstance()->addEvent($event, Reason::beforeSend());

        $this->assertClientReports([
            'error' => ['before_send' => 1],
            'attachment' => ['before_send' => 9],
        ]);
    }

    public function testAddEventForTransaction(): void
    {
        $event = Event::createTransaction();
        $event->setSpans([new Span(), new Span()]);
        $event->setSdkMetadata('profile', new Profile());

        ClientReportAggregator::getInstance()->addEvent($event, Reason::ratelimitBackoff());

        $this->assertClientReports([
            'transaction' => ['ratelimit_backoff' => 1],
            'span' => ['ratelimit_backoff' => 3],
            'profile' => ['ratelimit_backoff' => 1],
        ]);
    }

    public function testAddEventForTransactionWithoutSpans(): void
    {
        ClientReportAggregator::getInstance()->addEvent(Event::createTransaction(), Reason::sampleRate());

        $this->assertClientReports([
            'transaction' => ['sample_rate' => 1],
            'span' => ['sample_rate' => 1],
        ]);
    }

    public function testAddEventForCheckIn(): void
    {
        ClientReportAggregator::getInstance()->addEvent(Event::createCheckIn(), Reason::beforeSend());

        $this->assertClientReports([
            'monitor' => ['before_send' => 1],
        ]);
    }

    public function testAddEventForLogs(): void
    {
        $event = Event::createLogs()->setLogs([
            new Log(1597790835.0, '566e3688a61d4bc888951642d6f14a19', LogLevel::info(), 'foo'),
            new Log(1597790835.0, '566e3688a61d4bc888951642d6f14a19', LogLevel::error(), 'bar'),
        ]);

        ClientReportAggregator::getInstance()->addEvent($event, Reason::ratelimitBackoff());

        $this->assertClientReports([
            'log_item' => ['ratelimit_backoff' => 2],
        ]);
    }

    public function testAddEventForMetrics(): void
    {
        $event = Event::createMetrics()->setMetrics([
            new CounterMetric('foo', 1, new TraceId('566e3688a61d4bc888951642d6f14a19'), new SpanId('566e3688a61d4bc8'), [], 1597790835.0, null),
            new DistributionMetric('bar', 12.75, new TraceId('566e3688a61d4bc888951642d6f14a19'), new SpanId('566e3688a61d4bc8'), [], 1597790835.0, Unit::millisecond()),
        ]);

        ClientReportAggregator::getInstance()->addEvent($event, Reason::ratelimitBackoff());

        $this->assertClientReports([
            'trace_metric' => ['ratelimit_backoff' => 2],
        ]);
    }

    public function testAddEventForSpans(): void
    {
        $segment = new StreamedSpan('GET /users', new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $event = Event::createSpans()->setStreamedSpans([
            $segment,
            new StreamedSpan('SELECT', $segment->getTraceId(), [], $segment->getSpanId(), $segment),
        ]);

        ClientReportAggregator::getInstance()->addEvent($event, Reason::ratelimitBackoff());

        $this->assertClientReports([
            'span' => ['ratelimit_backoff' => 2],
        ]);
    }

    public function testAddEventForProfileChunk(): void
    {
        ClientReportAggregator::getInstance()->addEvent(Event::createProfileChunk(), Reason::ratelimitBackoff());

        $this->assertClientReports([
            'profile_chunk' => ['ratelimit_backoff' => 1],
        ]);
    }

    public function testAddEventIgnoresClientReports(): void
    {
        ClientReportAggregator::getInstance()->addEvent(Event::createClientReport(), Reason::sendError());

        $this->assertClientReports([]);
    }

    public function testNothingIsRecordedWhenClientReportsAreDisabled(): void
    {
        SentrySdk::init(new Client(new Options([
            'send_client_reports' => false,
        ]), StubTransport::getInstance()));

        ClientReportAggregator::getInstance()->add(DataCategory::error(), Reason::beforeSend(), 1);
        ClientReportAggregator::getInstance()->addEvent(Event::createEvent(), Reason::beforeSend());

        $this->assertClientReports([]);
    }

    public function testReportsAreIsolatedPerClientAcrossRuntimeContexts(): void
    {
        $transportA = $this->createRecordingTransport();
        $transportB = $this->createRecordingTransport();

        $clientA = new Client(new Options([
            'sample_rate' => 0.0,
            'send_client_reports' => true,
        ]), $transportA);
        $clientB = new Client(new Options([
            'sample_rate' => 1.0,
            'send_client_reports' => false,
        ]), $transportB);

        SentrySdk::init($clientA);

        captureMessage('Discarded by project A');

        SentrySdk::startContext((new IsolationScope())->setClient($clientB));
        captureMessage('Accepted by project B');
        SentrySdk::endContext();

        $this->assertCount(1, $transportB->events);
        $this->assertSame(EventType::event(), $transportB->events[0]->getType());
        $this->assertEmpty($transportB->events[0]->getClientReports());
        $this->assertClientReports(['error' => ['sample_rate' => 1]], $clientA);

        SentrySdk::flush();

        $this->assertCount(1, $transportA->events);
        $this->assertSame(EventType::clientReport(), $transportA->events[0]->getType());
        $reportsA = $transportA->events[0]->getClientReports();
        $this->assertCount(1, $reportsA);
        $this->assertSame(DataCategory::error()->getValue(), $reportsA[0]->getCategory());
        $this->assertSame(Reason::sampleRate()->getValue(), $reportsA[0]->getReason());
        $this->assertSame(1, $reportsA[0]->getQuantity());
    }

    public function testFlushOnlySendsReportsForSpecifiedClient(): void
    {
        $transportA = $this->createRecordingTransport();
        $transportB = $this->createRecordingTransport();

        $clientA = new Client(new Options(['send_client_reports' => true]), $transportA);
        $clientB = new Client(new Options(['send_client_reports' => true]), $transportB);

        SentrySdk::init($clientA);

        ClientReportAggregator::getInstance()->add(DataCategory::error(), Reason::sampleRate(), 2, $clientA);
        ClientReportAggregator::getInstance()->add(DataCategory::transaction(), Reason::beforeSend(), 3, $clientB);

        ClientReportAggregator::getInstance()->flush($clientB);

        $this->assertEmpty($transportA->events);
        $this->assertCount(1, $transportB->events);
        $reportsB = $transportB->events[0]->getClientReports();
        $this->assertCount(1, $reportsB);
        $this->assertSame(DataCategory::transaction()->getValue(), $reportsB[0]->getCategory());
        $this->assertSame(Reason::beforeSend()->getValue(), $reportsB[0]->getReason());
        $this->assertSame(3, $reportsB[0]->getQuantity());

        $this->assertClientReports(['error' => ['sample_rate' => 2]], $clientA);
        $this->assertClientReports([], $clientB);

        ClientReportAggregator::getInstance()->flush($clientA);

        $this->assertCount(1, $transportA->events);
        $reportsA = $transportA->events[0]->getClientReports();
        $this->assertCount(1, $reportsA);
        $this->assertSame(DataCategory::error()->getValue(), $reportsA[0]->getCategory());
        $this->assertSame(Reason::sampleRate()->getValue(), $reportsA[0]->getReason());
        $this->assertSame(2, $reportsA[0]->getQuantity());
        $this->assertClientReports([], $clientA);
    }

    public function testFlushPreservesDiscardsRecordedDuringInFlightUpload(): void
    {
        $quantities = [];
        $inFlightTriggered = false;

        $transport = new class($quantities, $inFlightTriggered) implements TransportInterface {
            /**
             * @var int[]
             */
            private $quantities;

            /**
             * @var bool
             */
            private $inFlightTriggered;

            /**
             * @param int[] $quantities
             */
            public function __construct(array &$quantities, bool &$inFlightTriggered)
            {
                $this->quantities = &$quantities;
                $this->inFlightTriggered = &$inFlightTriggered;
            }

            public function send(Event $event): Result
            {
                $reports = $event->getClientReports();
                $this->quantities[] = $reports[0]->getQuantity();

                if (!$this->inFlightTriggered) {
                    $this->inFlightTriggered = true;
                    ClientReportAggregator::getInstance()->add(DataCategory::error(), Reason::sampleRate(), 1);
                }

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        SentrySdk::init(new Client(new Options([
            'send_client_reports' => true,
        ]), $transport));

        ClientReportAggregator::getInstance()->add(DataCategory::error(), Reason::sampleRate(), 1);
        ClientReportAggregator::getInstance()->flush();
        ClientReportAggregator::getInstance()->flush();

        $this->assertSame([1, 1], $quantities);
        $this->assertClientReports([]);
    }

    public function testOverlappingFlushDoesNotDoubleCountInFlightDiscards(): void
    {
        $quantities = [];
        $inFlightTriggered = false;

        $transport = new class($quantities, $inFlightTriggered) implements TransportInterface {
            /**
             * @var int[]
             */
            private $quantities;

            /**
             * @var bool
             */
            private $inFlightTriggered;

            /**
             * @param int[] $quantities
             */
            public function __construct(array &$quantities, bool &$inFlightTriggered)
            {
                $this->quantities = &$quantities;
                $this->inFlightTriggered = &$inFlightTriggered;
            }

            public function send(Event $event): Result
            {
                $reports = $event->getClientReports();
                $this->quantities[] = $reports[0]->getQuantity();

                if (!$this->inFlightTriggered) {
                    $this->inFlightTriggered = true;
                    ClientReportAggregator::getInstance()->add(DataCategory::error(), Reason::sampleRate(), 1);
                    ClientReportAggregator::getInstance()->flush();
                }

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        SentrySdk::init(new Client(new Options([
            'send_client_reports' => true,
        ]), $transport));

        ClientReportAggregator::getInstance()->add(DataCategory::error(), Reason::sampleRate(), 1);
        ClientReportAggregator::getInstance()->flush();
        ClientReportAggregator::getInstance()->flush();

        $this->assertSame([1, 1], $quantities);
        $this->assertClientReports([]);
    }

    public function testFailedFlushMergesPendingReportsBackWithNewDiscards(): void
    {
        $quantities = [];
        $attempt = 0;

        $transport = new class($quantities, $attempt) implements TransportInterface {
            /**
             * @var int[]
             */
            private $quantities;

            /**
             * @var int
             */
            private $attempt;

            /**
             * @param int[] $quantities
             */
            public function __construct(array &$quantities, int &$attempt)
            {
                $this->quantities = &$quantities;
                $this->attempt = &$attempt;
            }

            public function send(Event $event): Result
            {
                ++$this->attempt;

                if ($this->attempt === 1) {
                    ClientReportAggregator::getInstance()->add(DataCategory::error(), Reason::sampleRate(), 1);

                    return new Result(ResultStatus::failed());
                }

                $reports = $event->getClientReports();
                $this->quantities[] = $reports[0]->getQuantity();

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        SentrySdk::init(new Client(new Options([
            'send_client_reports' => true,
        ]), $transport));

        ClientReportAggregator::getInstance()->add(DataCategory::error(), Reason::sampleRate(), 1);
        ClientReportAggregator::getInstance()->flush();

        $this->assertClientReports(['error' => ['sample_rate' => 2]]);

        ClientReportAggregator::getInstance()->flush();

        $this->assertSame([2], $quantities);
        $this->assertClientReports([]);
    }

    private function createRecordingTransport(): TransportInterface
    {
        return new class implements TransportInterface {
            /**
             * @var Event[]
             */
            public $events = [];

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };
    }
}
