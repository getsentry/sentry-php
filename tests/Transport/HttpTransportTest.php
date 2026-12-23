<?php

declare(strict_types=1);

namespace Sentry\Tests\Transport;

use PHPUnit\Framework\Constraint\StringMatchesFormatDescription;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sentry\Attachment\Attachment;
use Sentry\Client;
use Sentry\Event;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\HttpClient\Response;
use Sentry\Options;
use Sentry\Profiling\Profile;
use Sentry\SentrySdk;
use Sentry\Serializer\PayloadSerializerInterface;
use Sentry\Tests\ClientReport\ClientReportAssertions;
use Sentry\Tests\HttpClient\TestServer;
use Sentry\Tests\StubTransport;
use Sentry\Tests\TestUtil\ClockMock;
use Sentry\Transport\HttpTransport;
use Sentry\Transport\ResultStatus;

final class HttpTransportTest extends TestCase
{
    use ClientReportAssertions;
    use TestServer;

    /**
     * @var LoggerInterface&MockObject
     */
    private $logger;

    /**
     * @var MockObject&HttpClientInterface
     */
    private $httpClient;

    /**
     * @var MockObject&PayloadSerializerInterface
     */
    private $payloadSerializer;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->httpClient = $this->createMock(HttpClientInterface::class);
        $this->payloadSerializer = $this->createMock(PayloadSerializerInterface::class);
    }

    /**
     * @dataProvider sendDataProvider
     */
    public function testSend(Response $response, ResultStatus $expectedResultStatus, bool $expectEventReturned, array $expectedLogMessages): void
    {
        $event = Event::createEvent();

        $this->payloadSerializer->expects($this->once())
            ->method('serialize')
            ->with($event)
            ->willReturn('{"foo":"bar"}');

        $this->httpClient->expects($this->once())
            ->method('sendRequest')
            ->willReturn($response);

        foreach ($expectedLogMessages as $level => $messages) {
            $this->logger->expects($this->exactly(\count($messages)))
                ->method($level)
                ->with($this->logicalOr(
                    ...array_map(static function (string $message) {
                        return new StringMatchesFormatDescription($message);
                    }, $messages)
                ));
        }

        $transport = new HttpTransport(
            new Options([
                'dsn' => 'http://public@example.com/1',
                'logger' => $this->logger,
            ]),
            $this->httpClient,
            $this->payloadSerializer
        );

        // We need to mock the time to ensure that the rate limiter works as expected and we can easily assert the log messages
        ClockMock::withClockMock(1644105600);

        $result = $transport->send($event);

        $this->assertSame($expectedResultStatus, $result->getStatus());
        if ($expectEventReturned) {
            $this->assertSame($event, $result->getEvent());
        }
    }

    public static function sendDataProvider(): iterable
    {
        yield [
            new Response(200, [], ''),
            ResultStatus::success(),
            true,
            [
                'info' => [
                    'Sending event [%s] to %s [project:%s].',
                    'Sent event [%s] to %s [project:%s]. Result: "success" (status: 200).',
                ],
            ],
        ];

        yield [
            new Response(401, [], ''),
            ResultStatus::invalid(),
            false,
            [
                'info' => [
                    'Sending event [%s] to %s [project:%s].',
                    'Sent event [%s] to %s [project:%s]. Result: "invalid" (status: 401).',
                ],
            ],
        ];

        yield [
            new Response(413, [], ''),
            ResultStatus::contentTooLarge(),
            false,
            [
                'info' => [
                    'Sending event [%s] to %s [project:%s].',
                    'Sent event [%s] to %s [project:%s]. Result: "content_too_large" (status: 413).',
                ],
            ],
        ];

        ClockMock::withClockMock(1644105600);

        yield [
            new Response(429, ['Retry-After' => ['60']], ''),
            ResultStatus::rateLimit(),
            false,
            [
                'info' => [
                    'Sending event [%s] to %s [project:%s].',
                    'Sent event [%s] to %s [project:%s]. Result: "rate_limit" (status: 429).',
                ],
                'warning' => [
                    'Rate limited exceeded for all categories, backing off until "2022-02-06T00:01:00+00:00".',
                ],
            ],
        ];

        yield [
            new Response(500, [], ''),
            ResultStatus::failed(),
            false,
            [
                'info' => [
                    'Sending event [%s] to %s [project:%s].',
                    'Sent event [%s] to %s [project:%s]. Result: "failed" (status: 500).',
                ],
            ],
        ];
    }

    public function testSendFailsDueToHttpClientException(): void
    {
        SentrySdk::init(new Client(new Options([
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        $exception = new \Exception('foo');
        $event = Event::createEvent();

        /** @var LoggerInterface&MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                new StringMatchesFormatDescription('Failed to send event [%s] to %s [project:%s]. Reason: "foo".'),
                ['exception' => $exception, 'event' => $event]
            );

        $this->payloadSerializer->expects($this->once())
            ->method('serialize')
            ->with($event)
            ->willReturn('{"foo":"bar"}');

        $this->httpClient->expects($this->once())
            ->method('sendRequest')
            ->will($this->throwException($exception));

        $transport = new HttpTransport(
            new Options([
                'dsn' => 'http://public@example.com/1',
                'logger' => $logger,
            ]),
            $this->httpClient,
            $this->payloadSerializer
        );

        $result = $transport->send($event);

        $this->assertSame(ResultStatus::failed(), $result->getStatus());
        $this->assertClientReports(['error' => ['network_error' => 1]]);
    }

    public function testRecordsClientReportWhenSerializationFails(): void
    {
        SentrySdk::init(new Client(new Options([
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        $exception = new \Exception('foo');
        $event = Event::createEvent();

        /** @var LoggerInterface&MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                new StringMatchesFormatDescription('Failed to serialize event [%s]. Reason: "foo".'),
                ['exception' => $exception, 'event' => $event]
            );

        $this->payloadSerializer->expects($this->once())
            ->method('serialize')
            ->with($event)
            ->will($this->throwException($exception));

        $this->httpClient->expects($this->never())
            ->method('sendRequest');

        $transport = new HttpTransport(
            new Options([
                'dsn' => 'http://public@example.com/1',
                'logger' => $logger,
            ]),
            $this->httpClient,
            $this->payloadSerializer
        );

        $result = $transport->send($event);

        $this->assertSame(ResultStatus::failed(), $result->getStatus());
        $this->assertClientReports(['error' => ['internal_sdk_error' => 1]]);
    }

    public function testSendFailsDueToCurlError(): void
    {
        SentrySdk::init(new Client(new Options([
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        $event = Event::createEvent();

        /** @var LoggerInterface&MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                new StringMatchesFormatDescription('Failed to send event [%s] to %s [project:%s]. Reason: "cURL Error (6) Could not resolve host: example.com".'),
                ['event' => $event]
            );

        $this->payloadSerializer->expects($this->once())
            ->method('serialize')
            ->with($event)
            ->willReturn('{"foo":"bar"}');

        $this->httpClient->expects($this->once())
            ->method('sendRequest')
            ->willReturn(new Response(0, [], 'cURL Error (6) Could not resolve host: example.com'));

        $transport = new HttpTransport(
            new Options([
                'dsn' => 'http://public@example.com/1',
                'logger' => $logger,
            ]),
            $this->httpClient,
            $this->payloadSerializer
        );

        $result = $transport->send($event);

        $this->assertSame(ResultStatus::unknown(), $result->getStatus());
        $this->assertClientReports(['error' => ['network_error' => 1]]);
    }

    /**
     * @dataProvider recordsClientReportForErrorResponseDataProvider
     */
    public function testRecordsClientReportForErrorResponse(Response $response): void
    {
        SentrySdk::init(new Client(new Options([
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        $this->payloadSerializer->expects($this->once())
            ->method('serialize')
            ->willReturn('{"foo":"bar"}');

        $this->httpClient->expects($this->once())
            ->method('sendRequest')
            ->willReturn($response);

        $transport = new HttpTransport(
            new Options([
                'dsn' => 'http://public@example.com/1',
                'logger' => $this->logger,
            ]),
            $this->httpClient,
            $this->payloadSerializer
        );

        $transport->send(Event::createEvent());

        $this->assertClientReports(['error' => ['send_error' => 1]]);
    }

    public static function recordsClientReportForErrorResponseDataProvider(): iterable
    {
        yield 'client error with body' => [new Response(400, [], '{"detail":"invalid event"}')];

        yield 'content too large' => [new Response(413, [], '')];

        yield 'server error' => [new Response(500, [], '')];
    }

    /**
     * @group time-sensitive
     */
    public function testSendFailsDueToExceedingRateLimits(): void
    {
        ClockMock::withClockMock(1644105600);

        $event = Event::createEvent();

        /** @var LoggerInterface&MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))
            ->method('warning')
            ->withConsecutive(
                ['Rate limited exceeded for all categories, backing off until "2022-02-06T00:01:00+00:00".'],
                ['Rate limit exceeded for sending requests of type "event".', ['event' => $event]]
            );

        $this->payloadSerializer->expects($this->once())
            ->method('serialize')
            ->with($event)
            ->willReturn('{"foo":"bar"}');

        $this->httpClient->expects($this->once())
            ->method('sendRequest')
            ->willReturn(new Response(429, ['Retry-After' => ['60']], ''));

        $transport = new HttpTransport(
            new Options([
                'dsn' => 'http://public@example.com/1',
                'logger' => $logger,
            ]),
            $this->httpClient,
            $this->payloadSerializer
        );

        // Event should be sent, but the server should reply with a HTTP 429
        $result = $transport->send($event);

        $this->assertSame(ResultStatus::rateLimit(), $result->getStatus());

        // Event should not be sent at all because rate-limit is in effect
        $result = $transport->send($event);

        $this->assertSame(ResultStatus::rateLimit(), $result->getStatus());
    }

    /**
     * @group time-sensitive
     */
    public function testRecordsClientReportWhenEventIsRateLimited(): void
    {
        ClockMock::withClockMock(1644105600);

        SentrySdk::init(new Client(new Options([
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        $this->payloadSerializer->expects($this->once())
            ->method('serialize')
            ->willReturn('{"foo":"bar"}');

        $this->httpClient->expects($this->once())
            ->method('sendRequest')
            ->willReturn(new Response(429, ['Retry-After' => ['60']], ''));

        $transport = new HttpTransport(
            new Options([
                'dsn' => 'http://public@example.com/1',
                'logger' => $this->logger,
            ]),
            $this->httpClient,
            $this->payloadSerializer
        );

        // The first event is sent and the server replies with a HTTP 429
        $transport->send(Event::createEvent());

        $this->assertClientReports([]);

        // The second event is dropped because the rate limit is in effect
        $transport->send(Event::createEvent());

        $this->assertClientReports(['error' => ['ratelimit_backoff' => 1]]);
    }

    /**
     * @group time-sensitive
     */
    public function testSendBacksOffWhenRateLimitedResponseHasBody(): void
    {
        ClockMock::withClockMock(1644105600);

        $event = Event::createEvent();

        $this->payloadSerializer->expects($this->once())
            ->method('serialize')
            ->with($event)
            ->willReturn('{"foo":"bar"}');

        // Sentry replies to rate limited envelopes with a JSON body, which the
        // default HTTP client exposes as the response error.
        $this->httpClient->expects($this->once())
            ->method('sendRequest')
            ->willReturn(new Response(
                429,
                [
                    'Retry-After' => ['60'],
                    'X-Sentry-Rate-Limits' => ['60:error:organization'],
                ],
                '{"detail":"event submission rejected with_reason: RateLimited"}'
            ));

        $transport = new HttpTransport(
            new Options([
                'dsn' => 'http://public@example.com/1',
                'logger' => $this->logger,
            ]),
            $this->httpClient,
            $this->payloadSerializer
        );

        $transport->send($event);

        // The rate limit must be respected, so no second HTTP request is made
        $result = $transport->send($event);

        $this->assertSame(ResultStatus::rateLimit(), $result->getStatus());
    }

    /**
     * @group time-sensitive
     */
    public function testDropsProfileAndSendsTransactionWhenProfileRateLimited(): void
    {
        ClockMock::withClockMock(1644105600);

        SentrySdk::init(new Client(new Options([
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        $transport = new HttpTransport(
            new Options([
                'dsn' => 'http://public@example.com/1',
                'logger' => $this->logger,
            ]),
            $this->httpClient,
            $this->payloadSerializer
        );

        $event = Event::createTransaction();
        $event->setSdkMetadata('profile', new Profile());

        $this->payloadSerializer->expects($this->exactly(2))
            ->method('serialize')
            ->willReturn('{"foo":"bar"}');

        $this->httpClient->expects($this->exactly(2))
            ->method('sendRequest')
            ->willReturnOnConsecutiveCalls(
                new Response(429, ['X-Sentry-Rate-Limits' => ['60:profile:key']], ''),
                new Response(200, [], '')
            );

        // First request is rate limited because of profiles
        $result = $transport->send($event);

        $this->assertEquals(ResultStatus::rateLimit(), $result->getStatus());

        // profile information is still present
        $this->assertNotNull($event->getSdkMetadata('profile'));

        $event = Event::createTransaction();
        $event->setSdkMetadata('profile', new Profile());

        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('Rate limit exceeded for sending requests of type "profile".'),
                ['event' => $event]
            );

        $result = $transport->send($event);

        // Sending transaction is successful because only profiles are rate limited
        $this->assertEquals(ResultStatus::success(), $result->getStatus());

        // profile information is removed because it was rate limited
        $this->assertNull($event->getSdkMetadata('profile'));
        $this->assertClientReports(['profile' => ['ratelimit_backoff' => 1]]);
    }

    /**
     * @group time-sensitive
     *
     * @dataProvider eventsWithAttachmentsDataProvider
     */
    public function testDropsAttachmentsAndSendsEventWhenAttachmentsRateLimited(callable $eventFactory, string $rateLimitsHeader): void
    {
        ClockMock::withClockMock(1644105600);

        $transport = new HttpTransport(
            new Options([
                'dsn' => 'http://public@example.com/1',
                'logger' => $this->logger,
            ]),
            $this->httpClient,
            $this->payloadSerializer
        );

        /** @var Event $event */
        $event = $eventFactory();
        $event->setAttachments([Attachment::fromBytes('test.txt', 'test')]);

        $this->payloadSerializer->expects($this->exactly(2))
            ->method('serialize')
            ->willReturn('{"foo":"bar"}');

        $this->httpClient->expects($this->exactly(2))
            ->method('sendRequest')
            ->willReturnOnConsecutiveCalls(
                new Response(200, ['X-Sentry-Rate-Limits' => [$rateLimitsHeader]], ''),
                new Response(200, [], '')
            );

        // First request informs about the attachment rate limit
        $result = $transport->send($event);

        $this->assertEquals(ResultStatus::success(), $result->getStatus());

        // attachments are still present
        $this->assertCount(1, $event->getAttachments());

        $event = $eventFactory();
        $event->setAttachments([Attachment::fromBytes('test.txt', 'test')]);

        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('Rate limit exceeded for sending requests of type "attachment".'),
                ['event' => $event]
            );

        $result = $transport->send($event);

        // Sending the event is successful because only attachments are rate limited
        $this->assertEquals(ResultStatus::success(), $result->getStatus());

        // attachments are removed because they were rate limited
        $this->assertSame([], $event->getAttachments());
    }

    public static function eventsWithAttachmentsDataProvider(): \Generator
    {
        yield 'Event with attachment rate limit' => [
            [Event::class, 'createEvent'],
            '60:attachment:organization',
        ];

        yield 'Event with attachment_item rate limit' => [
            [Event::class, 'createEvent'],
            '60:attachment_item:organization',
        ];

        yield 'Transaction with attachment rate limit' => [
            [Event::class, 'createTransaction'],
            '60:attachment:organization',
        ];
    }

    /**
     * @group time-sensitive
     */
    public function testKeepsAttachmentsWhenNotRateLimited(): void
    {
        ClockMock::withClockMock(1644105600);

        $transport = new HttpTransport(
            new Options([
                'dsn' => 'http://public@example.com/1',
                'logger' => $this->logger,
            ]),
            $this->httpClient,
            $this->payloadSerializer
        );

        $this->payloadSerializer->expects($this->exactly(2))
            ->method('serialize')
            ->willReturn('{"foo":"bar"}');

        $this->httpClient->expects($this->exactly(2))
            ->method('sendRequest')
            ->willReturn(new Response(200, ['X-Sentry-Rate-Limits' => ['60:profile:organization']], ''));

        // First request informs about a rate limit unrelated to attachments
        $transport->send(Event::createEvent());

        $event = Event::createEvent();
        $event->setAttachments([Attachment::fromBytes('test.txt', 'test')]);

        $result = $transport->send($event);

        $this->assertEquals(ResultStatus::success(), $result->getStatus());
        $this->assertCount(1, $event->getAttachments());
    }

    /**
     * @group time-sensitive
     */
    public function testCheckInsAreRateLimited(): void
    {
        ClockMock::withClockMock(1644105600);

        $transport = new HttpTransport(
            new Options([
                'dsn' => 'http://public@example.com/1',
                'logger' => $this->logger,
            ]),
            $this->httpClient,
            $this->payloadSerializer
        );

        $event = Event::createCheckIn();

        $this->payloadSerializer->expects($this->exactly(1))
            ->method('serialize')
            ->willReturn('{"foo":"bar"}');

        $this->httpClient->expects($this->exactly(1))
            ->method('sendRequest')
            ->willReturn(
                new Response(429, ['X-Sentry-Rate-Limits' => ['60:monitor:key']], '')
            );

        $result = $transport->send($event);

        $this->assertEquals(ResultStatus::rateLimit(), $result->getStatus());

        $event = Event::createCheckIn();

        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('Rate limit exceeded for sending requests of type "check_in".'),
                ['event' => $event]
            );

        $result = $transport->send($event);

        $this->assertEquals(ResultStatus::rateLimit(), $result->getStatus());
    }

    /**
     * @group time-sensitive
     */
    public function testWarnsOnceAndPausesWhenSpotlightFails(): void
    {
        ClockMock::withClockMock(1644105600);

        $messages = [];
        $this->logger->method('warning')
            ->willReturnCallback(static function (string $message) use (&$messages): void {
                $messages[] = $message;
            });
        $this->payloadSerializer->method('serialize')
            ->willReturn('{"foo":"bar"}');
        $this->httpClient->expects($this->exactly(3))
            ->method('sendRequest')
            ->willReturn(new Response(200, [], ''));

        $options = new Options([
            'dsn' => 'http://public@example.com/1',
            'logger' => $this->logger,
            'spotlight' => 'http://127.0.0.1:1/stream',
        ]);
        $transport = new HttpTransport($options, $this->httpClient, $this->payloadSerializer);

        $transport->send(Event::createEvent());
        $this->assertCount(1, $messages);
        $this->assertStringStartsWith('Failed to send the event to Spotlight. Reason: "cURL Error (7)', $messages[0]);

        $address = $this->startTestServer();
        $options->enableSpotlight("http://{$address}/api/200/envelope/");

        $transport->send(Event::createEvent());
        $this->assertFalse(file_exists(self::$serverOutputFile));

        ClockMock::withClockMock(1644105602);
        $transport->send(Event::createEvent());

        $this->assertSame('{"foo":"bar"}', $this->stopTestServer()['body']);
        $this->assertCount(1, $messages);
    }

    public function testWritesSpotlightFailureToErrorLogWithoutLogger(): void
    {
        $this->payloadSerializer->method('serialize')
            ->willReturn('{"foo":"bar"}');

        $errorLog = tempnam(sys_get_temp_dir(), 'sentry');
        $previousErrorLog = ini_set('error_log', $errorLog);

        try {
            $transport = new HttpTransport(
                new Options(['dsn' => null, 'spotlight' => 'http://127.0.0.1:1/stream']),
                $this->httpClient,
                $this->payloadSerializer
            );
            $transport->send(Event::createEvent());

            $this->assertStringContainsString('[Sentry] Failed to send the event to Spotlight.', file_get_contents($errorLog));
        } finally {
            ini_set('error_log', (string) $previousErrorLog);
            unlink($errorLog);
        }
    }

    public function testClose(): void
    {
        $transport = new HttpTransport(
            new Options(),
            $this->createMock(HttpClientInterface::class),
            $this->createMock(PayloadSerializerInterface::class)
        );

        $result = $transport->close();

        $this->assertSame(ResultStatus::success(), $result->getStatus());
    }
}
