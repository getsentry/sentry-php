<?php

declare(strict_types=1);

namespace Sentry\Tests\Transport;

use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Sentry\Client;
use Sentry\Event;
use Sentry\EventId;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Tests\ClientReport\ClientReportAssertions;
use Sentry\Tracing\GuzzleTracingMiddleware;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\HttpTransport;

use function Sentry\continueTrace;
use function Sentry\getBaggage;
use function Sentry\getTraceparent;
use function Sentry\startTransaction;
use function Sentry\trace;

final class UnsampledSpotlightTest extends TestCase
{
    use ClientReportAssertions;

    /**
     * @var Event[]
     */
    private $spotlightEvents = [];

    public function testSendsUnsampledErrorToSpotlightOnly(): void
    {
        $client = $this->initClient();

        $this->assertNull($client->captureException(new \RuntimeException('unsampled')));

        $this->assertCount(1, $this->spotlightEvents);
        $this->assertSame('unsampled', $this->spotlightEvents[0]->getExceptions()[0]->getValue());
        $this->assertClientReports(['error' => ['sample_rate' => 1]]);
    }

    public function testSendsUnsampledTransactionWithSpansToSpotlightOnly(): void
    {
        $this->initClient();

        $this->assertNull($this->runTransaction());

        $this->assertCount(1, $this->spotlightEvents);
        $this->assertSame(['child', 'http.client'], array_map(static function (Span $span): ?string {
            return $span->getOp();
        }, $this->spotlightEvents[0]->getSpans()));
        $this->assertClientReports([
            'transaction' => ['sample_rate' => 1],
            'span' => ['sample_rate' => 1],
        ]);
    }

    public function testDoesNotSendOrCountWhatIsDroppedAfterSampling(): void
    {
        $client = $this->initClient([
            'before_send' => static function (): ?Event {
                return null;
            },
            'ignore_transactions' => ['ignored'],
        ]);

        $client->captureException(new \RuntimeException('unsampled'));
        $this->runTransaction();

        $this->assertSame([], $this->spotlightEvents);
        $this->assertClientReports([
            'error' => ['sample_rate' => 1],
            'transaction' => ['sample_rate' => 1],
            'span' => ['sample_rate' => 1],
        ]);
    }

    public function testSendsTransactionWithoutTracesSampleRateToSpotlightOnly(): void
    {
        $this->initClient(['traces_sample_rate' => null]);

        $this->assertNull($this->runTransaction());

        $this->assertCount(1, $this->spotlightEvents);
        $this->assertCount(2, $this->spotlightEvents[0]->getSpans());
        $this->assertClientReports([]);
    }

    public function testAddsNoSamplingDecisionToTraceHeadersWithoutTracesSampleRate(): void
    {
        $this->initClient(['traces_sample_rate' => null]);

        $transaction = startTransaction(TransactionContext::make()->setSampled(true));
        SentrySdk::getIsolationScope()->setSpan($transaction);

        $this->assertSame($transaction->getTraceId() . '-' . $transaction->getSpanId(), getTraceparent());
        $this->assertStringNotContainsString('sentry-sampled', getBaggage());
        $this->assertStringNotContainsString('sentry-sample_rate', getBaggage());
    }

    public function testPassesOnIncomingTraceWithoutTracesSampleRate(): void
    {
        $this->initClient(['traces_sample_rate' => null]);
        $baggage = 'sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-sample_rate=0.5,sentry-sampled=true';

        $transaction = startTransaction(continueTrace('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', $baggage));
        SentrySdk::getIsolationScope()->setSpan($transaction);

        $this->assertSame('566e3688a61d4bc888951642d6f14a19-' . $transaction->getSpanId(), getTraceparent());
        $this->assertSame($baggage, getBaggage());
    }

    public function testRecordsNoSpansWithoutSpotlight(): void
    {
        $this->initClient(['spotlight' => false]);

        $transaction = startTransaction(TransactionContext::make());

        $this->assertNull($transaction->getSpanRecorder());

        // Apps also drop a sampled transaction this way, and it has a recorder
        $transaction->initSpanRecorder();
        SentrySdk::getIsolationScope()->setSpan($transaction);
        trace(function () use ($transaction): void {
            $this->assertSame($transaction, SentrySdk::getIsolationScope()->getSpan());
        }, SpanContext::make());
        $transaction->finish();

        $this->assertSame([], $this->spotlightEvents);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function initClient(array $options = []): Client
    {
        $transport = $this->createMock(HttpTransport::class);
        $transport->expects($this->never())->method('send');
        $transport->method('sendToSpotlight')->willReturnCallback(function (Event $event): void {
            $this->spotlightEvents[] = $event;
        });

        $client = new Client(new Options(array_merge([
            'sample_rate' => 0.0,
            'traces_sample_rate' => 0.0,
            'send_client_reports' => true,
            'spotlight' => true,
        ], $options)), $transport);
        SentrySdk::init($client);

        return $client;
    }

    private function runTransaction(): ?EventId
    {
        $transaction = startTransaction(TransactionContext::make()->setName('ignored'));
        SentrySdk::getIsolationScope()->setSpan($transaction);

        trace(static function (): void {}, SpanContext::make()->setOp('child'));

        $handler = GuzzleTracingMiddleware::trace()(static function (): FulfilledPromise {
            return new FulfilledPromise(new Response());
        });
        $handler(new Request('GET', 'https://example.com'), [])->wait();

        return $transaction->finish();
    }
}
