<?php

declare(strict_types=1);

namespace Sentry\Tests;

use PHPUnit\Framework\Constraint\StringMatchesFormatDescription;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sentry\Client;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Sentry\ExceptionMechanism;
use Sentry\Frame;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\Integration\IntegrationInterface;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Serializer\RepresentationSerializerInterface;
use Sentry\Severity;
use Sentry\Stacktrace;
use Sentry\State\IsolationScope;
use Sentry\Tests\ClientReport\ClientReportAssertions;
use Sentry\Tracing\DynamicSamplingContext;
use Sentry\Tracing\Span;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

final class ClientTest extends TestCase
{
    use ClientReportAssertions;

    public function testConstructorSetupsIntegrations(): void
    {
        $integrationCalled = false;

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
               ->method('debug');

        $logger->expects($this->once())
               ->method('info')
               ->with(new StringMatchesFormatDescription('The event [%s] will be discarded because one of the event processors returned "null".'));

        $integration = new class($integrationCalled) implements IntegrationInterface {
            private $integrationCalled;

            public function __construct(bool &$integrationCalled)
            {
                $this->integrationCalled = &$integrationCalled;
            }

            public function setupOnce(): void
            {
                SentrySdk::getGlobalScope()->addEventProcessor(function (): ?Event {
                    $this->integrationCalled = true;

                    return null;
                });
            }
        };

        $client = new Client(
            new Options([
                'default_integrations' => false,
                'integrations' => [$integration],
                'logger' => $logger,
            ]),
            $this->createMock(TransportInterface::class)
        );

        $client->captureEvent(Event::createEvent(), null, new IsolationScope());

        $this->assertTrue($integrationCalled);
    }

    public function testCaptureMessage(): void
    {
        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(function (Event $event): bool {
                      $this->assertSame('foo', $event->getMessage());
                      $this->assertEquals(Severity::fatal(), $event->getLevel());

                      return true;
                  }))
                  ->willReturnCallback(static function (Event $event): Result {
                      return new Result(ResultStatus::success(), $event);
                  });

        $client = ClientBuilder::create()
                               ->setTransport($transport)
                               ->getClient();

        $this->assertNotNull($client->captureMessage('foo', Severity::fatal()));
    }

    public function testCaptureMessageWithEventHint(): void
    {
        $hint = new EventHint();
        $hint->extra = ['foo' => 'bar'];

        $beforeSendCallbackCalled = false;
        $options = new Options([
            'before_send' => function (Event $event, ?EventHint $hintArg) use ($hint, &$beforeSendCallbackCalled) {
                $this->assertSame($hint, $hintArg);

                $beforeSendCallbackCalled = true;

                return null;
            },
        ]);

        $client = new Client($options, $this->createMock(TransportInterface::class));
        $client->captureMessage('foo', null, null, $hint);

        $this->assertTrue($beforeSendCallbackCalled);
    }

    public function testCaptureException(): void
    {
        $exception = new \Exception('Some foo error');

        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(function (Event $event) use ($exception): bool {
                      $this->assertCount(1, $event->getExceptions());
                      $this->assertEquals(Severity::error(), $event->getLevel());

                      $exceptionData = $event->getExceptions()[0];

                      $this->assertSame(\get_class($exception), $exceptionData->getType());
                      $this->assertSame($exception->getMessage(), $exceptionData->getValue());

                      return true;
                  }))
                  ->willReturnCallback(static function (Event $event): Result {
                      return new Result(ResultStatus::success(), $event);
                  });

        $client = ClientBuilder::create()
                               ->setTransport($transport)
                               ->getClient();

        $this->assertNotNull($client->captureException($exception));
    }

    public function testCaptureEventWithExceptionKeepsLevelAlreadySet(): void
    {
        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(function (Event $event): bool {
                      $this->assertEquals(Severity::warning(), $event->getLevel());

                      return true;
                  }))
                  ->willReturnCallback(static function (Event $event): Result {
                      return new Result(ResultStatus::success(), $event);
                  });

        $client = ClientBuilder::create()
                               ->setTransport($transport)
                               ->getClient();

        $event = Event::createEvent();
        $event->setLevel(Severity::warning());

        $this->assertNotNull($client->captureEvent($event, EventHint::fromArray([
            'exception' => new \Exception('Some foo error'),
        ])));
    }

    /**
     * @dataProvider captureExceptionWithEventHintDataProvider
     */
    public function testCaptureExceptionWithEventHint(EventHint $hint): void
    {
        $beforeSendCallbackCalled = false;
        $exception = $hint->exception ?? new \Exception();

        $options = new Options([
            'before_send' => function (Event $event, ?EventHint $hintArg) use ($exception, $hint, &$beforeSendCallbackCalled) {
                $this->assertSame($hint, $hintArg);
                $this->assertSame($exception, $hintArg->exception);

                $beforeSendCallbackCalled = true;

                return null;
            },
        ]);

        $client = new Client($options, $this->createMock(TransportInterface::class));
        $client->captureException($exception, null, $hint);

        $this->assertTrue($beforeSendCallbackCalled);
    }

    public static function captureExceptionWithEventHintDataProvider(): \Generator
    {
        yield [
            EventHint::fromArray([
                'extra' => ['foo' => 'bar'],
            ]),
        ];

        yield [
            EventHint::fromArray([
                'exception' => new \Exception('foo'),
            ]),
        ];
    }

    /**
     * @group        legacy
     *
     * @dataProvider captureEventDataProvider
     */
    public function testCaptureEvent(array $options, Event $event, Event $expectedEvent): void
    {
        $optionsObject = new Options($options);
        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();
        $expectedEvent->setContext('trace', $propagationContext->getTraceContext());
        $expectedEvent->setSdkMetadata(
            'dynamic_sampling_context',
            DynamicSamplingContext::fromOptionsAndPropagationContext($optionsObject, $propagationContext)
        );

        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($expectedEvent)
                  ->willReturnCallback(static function (Event $event): Result {
                      return new Result(ResultStatus::success(), $event);
                  });

        $client = (new ClientBuilder($optionsObject))
                               ->setTransport($transport)
                               ->getClient();

        $this->assertSame($event->getId(), $client->captureEvent($event));
    }

    public function testCaptureExceptionWithoutScopeAppliesGlobalAndCurrentIsolationScope(): void
    {
        $capturedEvent = null;

        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
            ->method('send')
            ->willReturnCallback(static function (Event $event) use (&$capturedEvent): Result {
                $capturedEvent = $event;

                return new Result(ResultStatus::success(), $event);
            });

        $client = ClientBuilder::create(['default_integrations' => false])
            ->setTransport($transport)
            ->getClient();

        SentrySdk::init($client);
        SentrySdk::getGlobalScope()->setTag('global_tag', 'yes');
        SentrySdk::getGlobalScope()->addEventProcessor(static function (Event $event): Event {
            $event->setExtra(['global_processor' => true]);

            return $event;
        });
        SentrySdk::getIsolationScope()->setTag('isolation_tag', 'yes');

        $eventId = $client->captureException(new \RuntimeException('boom'));

        $this->assertNotNull($eventId);
        $this->assertNotNull($capturedEvent);
        $this->assertSame(['global_tag' => 'yes', 'isolation_tag' => 'yes'], $capturedEvent->getTags());
        $this->assertSame(['global_processor' => true], $capturedEvent->getExtra());
        $this->assertSame(
            SentrySdk::getIsolationScope()->getPropagationContext()->getTraceContext(),
            $capturedEvent->getContexts()['trace']
        );
    }

    public function testCaptureExceptionWithExplicitScopeOverridesCurrentIsolationScope(): void
    {
        $capturedEvent = null;

        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
            ->method('send')
            ->willReturnCallback(static function (Event $event) use (&$capturedEvent): Result {
                $capturedEvent = $event;

                return new Result(ResultStatus::success(), $event);
            });

        $client = ClientBuilder::create(['default_integrations' => false])
            ->setTransport($transport)
            ->getClient();

        SentrySdk::init($client);
        SentrySdk::getGlobalScope()->setTag('global_tag', 'yes');
        SentrySdk::getIsolationScope()->setTag('current_isolation_tag', 'yes');

        $explicitScope = new IsolationScope();
        $explicitScope->setTag('explicit_isolation_tag', 'yes');

        $eventId = $client->captureException(new \RuntimeException('boom'), $explicitScope);

        $this->assertNotNull($eventId);
        $this->assertNotNull($capturedEvent);
        $this->assertSame(['global_tag' => 'yes', 'explicit_isolation_tag' => 'yes'], $capturedEvent->getTags());
        $this->assertSame(
            $explicitScope->getPropagationContext()->getTraceContext(),
            $capturedEvent->getContexts()['trace']
        );
    }

    public static function captureEventDataProvider(): \Generator
    {
        $event = Event::createEvent();
        $expectedEvent = clone $event;
        $expectedEvent->setServerName('example.com');
        $expectedEvent->setRelease('0beec7b5ea3f0fdbc95d0dd47f3c5bc275da8a33');
        $expectedEvent->setEnvironment('development');
        $expectedEvent->setTags(['context' => 'development']);

        yield 'Options set && no event properties set => use options' => [
            [
                'server_name' => 'example.com',
                'release' => '0beec7b5ea3f0fdbc95d0dd47f3c5bc275da8a33',
                'environment' => 'development',
                'tags' => ['context' => 'development'],
            ],
            $event,
            $expectedEvent,
        ];

        $event = Event::createEvent();
        $event->setServerName('foo.example.com');
        $event->setRelease('721e41770371db95eee98ca2707686226b993eda');
        $event->setEnvironment('production');
        $event->setTags(['context' => 'production', '404' => 'event']);

        $expectedEvent = clone $event;
        $expectedEvent->setTags(['context' => 'production', 'ios_version' => '14.0', '404' => 'event']);

        yield 'Options set && event properties set => event properties override options' => [
            [
                'server_name' => 'example.com',
                'release' => '0beec7b5ea3f0fdbc95d0dd47f3c5bc275da8a33',
                'environment' => 'development',
                'tags' => ['context' => 'development', 'ios_version' => '14.0', '404' => 'default'],
            ],
            $event,
            $expectedEvent,
        ];

        $event = Event::createEvent();
        $event->setServerName('example.com');

        $expectedEvent = clone $event;
        $expectedEvent->setEnvironment('production');

        yield 'Environment option set to null && no event property set => fallback to default value' => [
            ['environment' => null],
            $event,
            $expectedEvent,
        ];

        $event = Event::createEvent();
        $event->setServerName('example.com');
        $event->setLevel(Severity::warning());
        $event->setExceptions([new ExceptionDataBag(new \ErrorException())]);

        $expectedEvent = clone $event;
        $expectedEvent->setEnvironment('production');

        yield 'Error level is set && exception is instance of ErrorException => preserve the error level set by the user' => [
            [],
            $event,
            $expectedEvent,
        ];
    }

    public function testCaptureEventWithEventHint(): void
    {
        $hint = new EventHint();
        $hint->extra = ['foo' => 'bar'];

        $beforeSendCallbackCalled = false;
        $options = new Options([
            'before_send' => function (Event $event, ?EventHint $hintArg) use ($hint, &$beforeSendCallbackCalled) {
                $this->assertSame($hint, $hintArg);

                $beforeSendCallbackCalled = true;

                return null;
            },
        ]);

        $client = new Client($options, $this->createMock(TransportInterface::class));
        $client->captureEvent(Event::createEvent(), $hint);

        $this->assertTrue($beforeSendCallbackCalled);
    }

    /**
     * @dataProvider captureEventAttachesStacktraceAccordingToAttachStacktraceOptionDataProvider
     */
    public function testCaptureEventAttachesStacktraceAccordingToAttachStacktraceOption(bool $attachStacktraceOption, ?EventHint $hint, bool $shouldAttachStacktrace): void
    {
        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(static function (Event $event) use ($shouldAttachStacktrace): bool {
                      if ($shouldAttachStacktrace && $event->getStacktrace() === null) {
                          return false;
                      }

                      if (!$shouldAttachStacktrace && $event->getStacktrace() !== null) {
                          return false;
                      }

                      return true;
                  }))
                  ->willReturnCallback(static function (Event $event): Result {
                      return new Result(ResultStatus::success(), $event);
                  });

        $client = ClientBuilder::create(['attach_stacktrace' => $attachStacktraceOption])
                               ->setTransport($transport)
                               ->getClient();

        $this->assertNotNull($client->captureEvent(Event::createEvent(), $hint));
    }

    public static function captureEventAttachesStacktraceAccordingToAttachStacktraceOptionDataProvider(): \Generator
    {
        yield 'Stacktrace attached when attach_stacktrace = true and both payload.exception and payload.stacktrace are unset' => [
            true,
            null,
            true,
        ];

        yield 'No stacktrace attached when attach_stacktrace = false' => [
            false,
            null,
            false,
        ];

        yield 'No stacktrace attached when attach_stacktrace = true and payload.exception is set' => [
            true,
            EventHint::fromArray([
                'exception' => new \Exception(),
            ]),
            false,
        ];

        yield 'No stacktrace attached when attach_stacktrace = false and payload.exception is set' => [
            true,
            EventHint::fromArray([
                'exception' => new \Exception(),
            ]),
            false,
        ];
    }

    /**
     * @dataProvider captureEventDoesNotAttachStacktraceToNonErrorEventsDataProvider
     */
    public function testCaptureEventDoesNotAttachStacktraceToNonErrorEvents(Event $event): void
    {
        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(static function (Event $event): bool {
                      return $event->getStacktrace() === null;
                  }))
                  ->willReturnCallback(static function (Event $event): Result {
                      return new Result(ResultStatus::success(), $event);
                  });

        $client = ClientBuilder::create(['attach_stacktrace' => true])
                               ->setTransport($transport)
                               ->getClient();

        $this->assertNotNull($client->captureEvent($event));
    }

    public static function captureEventDoesNotAttachStacktraceToNonErrorEventsDataProvider(): \Generator
    {
        yield 'transaction' => [Event::createTransaction()];

        yield 'check-in' => [Event::createCheckIn()];

        yield 'logs' => [Event::createLogs()];

        yield 'metrics' => [Event::createMetrics()];

        yield 'spans' => [Event::createSpans()];
    }

    public function testCaptureEventPrefersExplicitStacktrace(): void
    {
        $stacktrace = new Stacktrace([
            new Frame(__METHOD__, __FILE__, __LINE__),
        ]);

        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(static function (Event $event) use ($stacktrace): bool {
                      return $stacktrace === $event->getStacktrace();
                  }))
                  ->willReturnCallback(static function (Event $event): Result {
                      return new Result(ResultStatus::success(), $event);
                  });

        $client = ClientBuilder::create(['attach_stacktrace' => true])
                               ->setTransport($transport)
                               ->getClient();

        $this->assertNotNull($client->captureEvent(Event::createEvent(), EventHint::fromArray([
            'stacktrace' => $stacktrace,
        ])));
    }

    public function testCaptureLastError(): void
    {
        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(function (Event $event): bool {
                      $exception = $event->getExceptions()[0];

                      $this->assertEquals('ErrorException', $exception->getType());
                      $this->assertEquals('foo', $exception->getValue());

                      return true;
                  }))
                  ->willReturnCallback(static function (Event $event): Result {
                      return new Result(ResultStatus::success(), $event);
                  });

        $client = ClientBuilder::create(['dsn' => 'http://public:secret@example.com/1'])
                               ->setTransport($transport)
                               ->getClient();

        @trigger_error('foo', \E_USER_NOTICE);

        $this->assertNotNull($client->captureLastError());

        error_clear_last();
    }

    public function testCaptureLastErrorWithEventHint(): void
    {
        $hint = new EventHint();
        $hint->extra = ['foo' => 'bar'];

        $beforeSendCallbackCalled = false;
        $options = new Options([
            'before_send' => function (Event $event, ?EventHint $hintArg) use ($hint, &$beforeSendCallbackCalled) {
                $this->assertSame($hint, $hintArg);

                $beforeSendCallbackCalled = true;

                return null;
            },
        ]);

        $client = new Client($options, $this->createMock(TransportInterface::class));

        @trigger_error('foo', \E_USER_NOTICE);

        $client->captureLastError(null, $hint);

        error_clear_last();

        $this->assertTrue($beforeSendCallbackCalled);
    }

    public function testCaptureLastErrorDoesNothingWhenThereIsNoError(): void
    {
        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->never())
                  ->method('send')
                  ->with($this->anything());

        $client = ClientBuilder::create(['dsn' => 'http://public:secret@example.com/1'])
                               ->setTransport($transport)
                               ->getClient();

        error_clear_last();

        $this->assertNull($client->captureLastError());
    }

    /**
     * @dataProvider processEventChecksBeforeSendOptionDataProvider
     */
    public function testProcessEventChecksBeforeSendOption(Event $event, bool $expectedBeforeSendCall): void
    {
        $beforeSendCalled = false;
        $options = [
            'before_send' => static function () use (&$beforeSendCalled) {
                $beforeSendCalled = true;

                return null;
            },
        ];

        $client = ClientBuilder::create($options)->getClient();
        $client->captureEvent($event);

        $this->assertSame($expectedBeforeSendCall, $beforeSendCalled);
    }

    public static function processEventChecksBeforeSendOptionDataProvider(): \Generator
    {
        yield [
            Event::createEvent(),
            true,
        ];

        yield [
            Event::createTransaction(),
            false,
        ];

        yield [
            Event::createCheckIn(),
            false,
        ];
    }

    public function testProcessEventRecordsClientReportWhenBeforeSendDiscardsEvent(): void
    {
        $client = ClientBuilder::create([
            'before_send' => static function (): ?Event {
                return null;
            },
            'send_client_reports' => true,
        ])->setTransport(StubTransport::getInstance())->getClient();

        SentrySdk::init($client);

        $client->captureEvent(Event::createEvent());

        $this->assertClientReports(['error' => ['before_send' => 1]]);
    }

    public function testProcessEventRecordsClientReportWhenEventProcessorDiscardsEvent(): void
    {
        $client = ClientBuilder::create([
            'send_client_reports' => true,
        ])->setTransport(StubTransport::getInstance())->getClient();

        SentrySdk::init($client);

        $scope = new IsolationScope();
        $scope->addEventProcessor(static function (): ?Event {
            return null;
        });

        $client->captureEvent(Event::createEvent(), null, $scope);

        $this->assertClientReports(['error' => ['event_processor' => 1]]);
    }

    public function testProcessEventRecordsClientReportWhenEventIsSampled(): void
    {
        $client = ClientBuilder::create([
            'sample_rate' => 0.0,
            'send_client_reports' => true,
        ])->setTransport(StubTransport::getInstance())->getClient();

        SentrySdk::init($client);

        $client->captureEvent(Event::createEvent());

        $this->assertClientReports(['error' => ['sample_rate' => 1]]);
    }

    public function testCaptureExceptionRecordsClientReportWhenIgnoreExceptionsMatches(): void
    {
        $client = ClientBuilder::create([
            'ignore_exceptions' => [\RuntimeException::class],
            'send_client_reports' => true,
        ])->setTransport(StubTransport::getInstance())->getClient();

        SentrySdk::init($client);

        $client->captureException(new \RuntimeException());

        $this->assertClientReports(['error' => ['event_processor' => 1]]);
    }

    public function testProcessEventRecordsClientReportWhenIgnoreExceptionsMatches(): void
    {
        $client = ClientBuilder::create([
            'ignore_exceptions' => [\RuntimeException::class],
            'send_client_reports' => true,
        ])->setTransport(StubTransport::getInstance())->getClient();

        SentrySdk::init($client);

        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag(new \RuntimeException())]);

        $client->captureEvent($event);

        $this->assertClientReports(['error' => ['event_processor' => 1]]);
    }

    public function testProcessEventRecordsClientReportWhenIgnoreTransactionsMatches(): void
    {
        $client = ClientBuilder::create([
            'ignore_transactions' => ['GET /health'],
            'send_client_reports' => true,
        ])->setTransport(StubTransport::getInstance())->getClient();

        SentrySdk::init($client);

        $event = Event::createTransaction();
        $event->setTransaction('GET /health');

        $client->captureEvent($event);

        $this->assertClientReports([
            'transaction' => ['event_processor' => 1],
            'span' => ['event_processor' => 1],
        ]);
    }

    public function testProcessEventRecordsClientReportWhenEventProcessorRemovesSpans(): void
    {
        $client = ClientBuilder::create([
            'send_client_reports' => true,
        ])->setTransport(StubTransport::getInstance())->getClient();

        SentrySdk::init($client);

        $scope = new IsolationScope();
        $scope->addEventProcessor(static function (Event $event): Event {
            return $event->setSpans(\array_slice($event->getSpans(), 0, 1));
        });

        $event = Event::createTransaction();
        $event->setSpans([new Span(), new Span(), new Span()]);

        $client->captureEvent($event, null, $scope);

        $this->assertClientReports(['span' => ['event_processor' => 2]]);
    }

    public function testProcessEventRecordsClientReportWhenBeforeSendTransactionRemovesSpans(): void
    {
        $client = ClientBuilder::create([
            'before_send_transaction' => static function (Event $event): Event {
                return $event->setSpans([]);
            },
            'send_client_reports' => true,
        ])->setTransport(StubTransport::getInstance())->getClient();

        SentrySdk::init($client);

        $event = Event::createTransaction();
        $event->setSpans([new Span(), new Span()]);

        $client->captureEvent($event);

        $this->assertClientReports(['span' => ['before_send' => 2]]);
    }

    /**
     * @dataProvider processEventChecksBeforeSendTransactionOptionDataProvider
     */
    public function testProcessEventChecksBeforeSendTransactionOption(Event $event, bool $expectedBeforeSendCall): void
    {
        $beforeSendTransactionCalled = false;
        $options = [
            'before_send_transaction' => static function () use (&$beforeSendTransactionCalled) {
                $beforeSendTransactionCalled = true;

                return null;
            },
        ];

        $client = ClientBuilder::create($options)->getClient();
        $client->captureEvent($event);

        $this->assertSame($expectedBeforeSendCall, $beforeSendTransactionCalled);
    }

    public static function processEventChecksBeforeSendTransactionOptionDataProvider(): \Generator
    {
        yield [
            Event::createEvent(),
            false,
        ];

        yield [
            Event::createTransaction(),
            true,
        ];

        yield [
            Event::createCheckIn(),
            false,
        ];
    }

    /**
     * @dataProvider processEventChecksBeforeSendCheckInOptionDataProvider
     */
    public function testProcessEventChecksBeforeSendCheckInOption(Event $event, bool $expectedBeforeSendCall): void
    {
        $beforeSendCalled = false;
        $options = [
            'before_send_check_in' => static function () use (&$beforeSendCalled) {
                $beforeSendCalled = true;

                return null;
            },
        ];

        $client = ClientBuilder::create($options)->getClient();
        $client->captureEvent($event);

        $this->assertSame($expectedBeforeSendCall, $beforeSendCalled);
    }

    public static function processEventChecksBeforeSendCheckInOptionDataProvider(): \Generator
    {
        yield [
            Event::createEvent(),
            false,
        ];

        yield [
            Event::createTransaction(),
            false,
        ];

        yield [
            Event::createCheckIn(),
            true,
        ];
    }

    public function testProcessEventDiscardsEventWhenSampleRateOptionIsZero(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->never())
                  ->method('send')
                  ->with($this->anything());

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
               ->method('info')
               ->with(
                   new StringMatchesFormatDescription('The event [%s] will be discarded because it has been sampled.'),
                   $this->callback(static function (array $context): bool {
                       return isset($context['event']) && $context['event'] instanceof Event;
                   })
               );

        $client = ClientBuilder::create(['sample_rate' => 0, 'logger' => $logger])
                               ->setTransport($transport)
                               ->getClient();

        $client->captureEvent(Event::createEvent());
    }

    public function testProcessEventDoesNotBuildStacktracesWhenEventIsNotSampled(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))
               ->method('info')
               ->with(
                   new StringMatchesFormatDescription('The event [%s] will be discarded because it has been sampled.'),
                   $this->callback(static function (array $context): bool {
                       return $context['event'] instanceof Event
                           && $context['event']->getExceptions() === []
                           && $context['event']->getStacktrace() === null;
                   })
               );

        $client = ClientBuilder::create(['sample_rate' => 0, 'attach_stacktrace' => true, 'logger' => $logger])
                               ->setTransport($this->createMock(TransportInterface::class))
                               ->getClient();

        $client->captureException(new \Exception('foo'));
        $client->captureMessage('foo');
    }

    public function testProcessEventCapturesEventWhenSampleRateOptionIsAboveZero(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->anything());

        $client = ClientBuilder::create(['sample_rate' => 1])
                               ->setTransport($transport)
                               ->getClient();

        $client->captureEvent(Event::createEvent());
    }

    public function testProcessEventDiscardsEventWhenSampleRateOptionIsNegative(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->never())
                  ->method('send')
                  ->with($this->anything());

        $client = ClientBuilder::create(['sample_rate' => -0.5, 'default_integrations' => false])
                               ->setTransport($transport)
                               ->getClient();

        $client->captureEvent(Event::createEvent());
    }

    public function testProcessEventSamplesEventsWhenSampleRateOptionIsBelowOnePercent(): void
    {
        $transport = new class implements TransportInterface {
            /**
             * @var int
             */
            public $sent = 0;

            public function send(Event $event): Result
            {
                ++$this->sent;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        $client = ClientBuilder::create([
            'sample_rate' => 0.005,
            'default_integrations' => false,
        ])
            ->setTransport($transport)
            ->getClient();

        $attempts = 20000;

        for ($i = 0; $i < $attempts; ++$i) {
            $client->captureEvent(Event::createEvent());
        }

        $this->assertGreaterThan(0, $transport->sent);
        $this->assertLessThan(500, $transport->sent);
    }

    /**
     * @dataProvider ignoreExceptionsDataProvider
     */
    public function testProcessEventDiscardsEventWhenIgnoreExceptionMatches(string $exceptionClass, array $ignorePatterns, bool $shouldIgnore): void
    {
        if (class_exists($exceptionClass)) {
            $exception = new $exceptionClass('Test exception message');
        } else {
            $exception = new \Exception('Test exception message');
        }

        /** @var LoggerInterface&MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);

        if ($shouldIgnore) {
            $logger->expects($this->once())
                   ->method('info')
                   ->with('The exception will be discarded because it matches an entry in "ignore_exceptions".');
        } else {
            $logger->expects($this->never())
                   ->method('info');
        }

        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);

        if ($shouldIgnore) {
            $transport->expects($this->never())
                      ->method('send');
        } else {
            $transport->expects($this->once())
                      ->method('send')
                      ->with($this->anything())
                      ->willReturnCallback(static function (Event $event): Result {
                          return new Result(ResultStatus::success(), $event);
                      });
        }

        $options = [
            'ignore_exceptions' => $ignorePatterns,
            'logger' => $logger,
        ];

        $client = ClientBuilder::create($options)
                               ->setTransport($transport)
                               ->getClient();

        $client->captureException($exception);
    }

    public static function ignoreExceptionsDataProvider(): \Generator
    {
        yield 'Exact class name match' => [
            \Exception::class,
            [\Exception::class],
            true,
        ];

        yield 'Class hierarchy match' => [
            \RuntimeException::class,
            [\Exception::class],
            true,
        ];

        yield 'No class match' => [
            \Exception::class,
            [\RuntimeException::class],
            false,
        ];

        yield 'Regex pattern matches exception class' => [
            \InvalidArgumentException::class,
            ['/.*ArgumentException$/'],
            true,
        ];

        yield 'Regex pattern no match' => [
            \Exception::class,
            ['/.*RuntimeException$/'],
            false,
        ];

        yield 'Multiple patterns, first matches (class hierarchy)' => [
            \RuntimeException::class,
            [\Exception::class, '/.*NotFound.*/'],
            true,
        ];

        yield 'Multiple patterns, second matches (regex)' => [
            \InvalidArgumentException::class,
            [\RuntimeException::class, '/.*Argument.*/'],
            true,
        ];

        yield 'Multiple patterns, none match' => [
            \Exception::class,
            [\RuntimeException::class, '/.*NotFound.*/'],
            false,
        ];

        yield 'Regex with namespace matching' => [
            \InvalidArgumentException::class,
            ['/^InvalidArgumentException$/'],
            true,
        ];

        yield 'Regex with full namespace' => [
            \InvalidArgumentException::class,
            ['/^InvalidArgumentException$/'],
            true,
        ];

        yield 'Case sensitive regex' => [
            \Exception::class,
            ['/^exception$/'],
            false,
        ];

        yield 'Case insensitive regex' => [
            \Exception::class,
            ['/^exception$/i'],
            true,
        ];

        yield 'Regex with wildcards for any exception' => [
            \LogicException::class,
            ['/.*Exception$/'],
            true,
        ];

        yield 'Mixed class and regex patterns' => [
            \InvalidArgumentException::class,
            [\RuntimeException::class, '/.*Argument.*/'],
            true,
        ];
    }

    /**
     * @dataProvider ignoreTransactionsDataProvider
     */
    public function testProcessEventDiscardsEventWhenIgnoreTransactionsMatches(string $transactionName, array $ignorePatterns, bool $shouldIgnore): void
    {
        $event = Event::createTransaction();
        $event->setTransaction($transactionName);

        /** @var LoggerInterface&MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);

        if ($shouldIgnore) {
            $logger->expects($this->once())
                   ->method('info')
                   ->with(
                       new StringMatchesFormatDescription('The transaction [%s] will be discarded because it matches a entry in "ignore_transactions".'),
                       $this->callback(static function (array $context): bool {
                           return isset($context['event']) && $context['event'] instanceof Event;
                       })
                   );
        } else {
            $logger->expects($this->never())
                   ->method('info');
        }

        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);

        if ($shouldIgnore) {
            $transport->expects($this->never())
                      ->method('send');
        } else {
            $transport->expects($this->once())
                      ->method('send')
                      ->with($event)
                      ->willReturnCallback(static function (Event $event): Result {
                          return new Result(ResultStatus::success(), $event);
                      });
        }

        $options = [
            'ignore_transactions' => $ignorePatterns,
            'logger' => $logger,
        ];

        $client = ClientBuilder::create($options)
                               ->setTransport($transport)
                               ->getClient();

        $client->captureEvent($event);
    }

    public function testProcessEventRecordsClientReportWhenTraceIgnoreStatusCodesMatches(): void
    {
        $client = ClientBuilder::create([
            'trace_ignore_status_codes' => [404],
            'send_client_reports' => true,
        ])->setTransport(StubTransport::getInstance())->getClient();

        SentrySdk::init($client);

        $event = Event::createTransaction();
        $event->setTransaction('GET /api/users');
        $event->setContext('trace', [
            'data' => ['http.response.status_code' => 404],
        ]);
        $event->setSpans([new Span()]);

        $client->captureEvent($event);

        $this->assertSame([], StubTransport::$events);
        $this->assertClientReports(['transaction' => ['event_processor' => 1], 'span' => ['event_processor' => 2]]);
    }

    /**
     * @dataProvider traceIgnoreStatusCodesDataProvider
     */
    public function testProcessEventDiscardsEventWhenTraceIgnoreStatusCodesMatches(?int $statusCode, ?array $ignoredStatusCodes, bool $shouldIgnore): void
    {
        $event = Event::createTransaction();
        $event->setTransaction('GET /api/users');

        if ($statusCode !== null) {
            $event->setContext('trace', [
                'data' => ['http.response.status_code' => $statusCode],
            ]);
        }

        /** @var LoggerInterface&MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);

        if ($shouldIgnore) {
            $logger->expects($this->once())
                   ->method('info')
                   ->with(
                       new StringMatchesFormatDescription('The transaction [%s] will be discarded because its HTTP status code %d matches an entry in "trace_ignore_status_codes".'),
                       $this->callback(static function (array $context): bool {
                           return isset($context['event']) && $context['event'] instanceof Event;
                       })
                   );
        } else {
            $logger->expects($this->never())
                   ->method('info');
        }

        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);

        if ($shouldIgnore) {
            $transport->expects($this->never())
                      ->method('send');
        } else {
            $transport->expects($this->once())
                      ->method('send')
                      ->with($event)
                      ->willReturnCallback(static function (Event $event): Result {
                          return new Result(ResultStatus::success(), $event);
                      });
        }

        $options = [
            'logger' => $logger,
        ];

        if ($ignoredStatusCodes !== null) {
            $options['trace_ignore_status_codes'] = $ignoredStatusCodes;
        }

        $client = ClientBuilder::create($options)
                               ->setTransport($transport)
                               ->getClient();

        $client->captureEvent($event);
    }

    public static function traceIgnoreStatusCodesDataProvider(): \Generator
    {
        yield 'Default does not ignore 300' => [
            300,
            null,
            false,
        ];

        yield 'Default ignores 301' => [
            301,
            null,
            true,
        ];

        yield 'Default does not ignore 302' => [
            302,
            null,
            false,
        ];

        yield 'Default does not ignore 303' => [
            303,
            null,
            false,
        ];

        yield 'Default does not ignore 304' => [
            304,
            null,
            false,
        ];

        yield 'Default ignores 305' => [
            305,
            null,
            true,
        ];

        yield 'Default ignores 399' => [
            399,
            null,
            true,
        ];

        yield 'Default does not ignore 400' => [
            400,
            null,
            false,
        ];

        yield 'Default ignores 401' => [
            401,
            null,
            true,
        ];

        yield 'Default ignores 404' => [
            404,
            null,
            true,
        ];

        yield 'Default does not ignore 405' => [
            405,
            null,
            false,
        ];

        yield 'Default does not ignore 500' => [
            500,
            null,
            false,
        ];

        yield 'Empty list does not ignore any status code' => [
            404,
            [],
            false,
        ];

        yield 'Exact status code match' => [
            404,
            [404],
            true,
        ];

        yield 'Exact status code no match' => [
            200,
            [404],
            false,
        ];

        yield 'Range lower bound match' => [
            500,
            [[500, 599]],
            true,
        ];

        yield 'Range upper bound match' => [
            599,
            [[500, 599]],
            true,
        ];

        yield 'Range no match' => [
            404,
            [[500, 599]],
            false,
        ];

        yield 'Mixed status codes and ranges, second matches' => [
            503,
            [404, [500, 599]],
            true,
        ];

        yield 'Transaction without status code' => [
            null,
            [404, [500, 599]],
            false,
        ];
    }

    public static function ignoreTransactionsDataProvider(): \Generator
    {
        yield 'Exact string match' => [
            'GET /api/users',
            ['GET /api/users'],
            true,
        ];

        yield 'Exact string no match' => [
            'GET /api/posts',
            ['GET /api/users'],
            false,
        ];

        yield 'Regex pattern matches' => [
            'GET /api/users/123',
            ['/^GET \/api\/users\/\d+$/'],
            true,
        ];

        yield 'Regex pattern no match' => [
            'POST /api/users/123',
            ['/^GET \/api\/users\/\d+$/'],
            false,
        ];

        yield 'Multiple patterns, first matches' => [
            'GET /health',
            ['GET /health', '/^POST \/api\/.*$/'],
            true,
        ];

        yield 'Multiple patterns, second matches' => [
            'POST /api/data',
            ['GET /health', '/^POST \/api\/.*$/'],
            true,
        ];

        yield 'Multiple patterns, none match' => [
            'PUT /api/data',
            ['GET /health', '/^POST \/api\/.*$/'],
            false,
        ];

        yield 'Regex with wildcards' => [
            'GET /api/v1/users/active',
            ['/\/api\/v\d+\/users\/.*$/'],
            true,
        ];

        yield 'Case sensitive regex' => [
            'get /api/users',
            ['/^GET \/api\/users$/'],
            false,
        ];

        yield 'Case insensitive regex' => [
            'get /api/users',
            ['/^get \/api\/users$/i'],
            true,
        ];

        yield 'Mixed exact and regex patterns' => [
            'DELETE /api/cache',
            ['GET /health', '/^DELETE \/api\/.*$/'],
            true,
        ];
    }

    public function testProcessEventDiscardsEventWhenBeforeSendCallbackThrows(): void
    {
        $this->assertCallbackFailureDropsEvent(
            'before_send',
            Event::createEvent(),
            'The "before_send" callback failed with exception: "test".'
        );
    }

    public function testOrdinaryCallbackFailuresAreStillDroppedWithACancellationDetector(): void
    {
        SentrySdk::setCancellationDetector(static function (\Throwable $exception): bool {
            return $exception instanceof \LogicException;
        });

        $this->assertCallbackFailureDropsEvent(
            'before_send',
            Event::createEvent(),
            'The "before_send" callback failed with exception: "test".'
        );
    }

    public function testCaptureEventPropagatesCancellationFromTheHttpClient(): void
    {
        $cancellation = new \RuntimeException('Request canceled');
        SentrySdk::setCancellationDetector(static function (\Throwable $exception) use ($cancellation): bool {
            return $exception === $cancellation;
        });

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->once())->method('sendRequest')->willThrowException($cancellation);
        $client = ClientBuilder::create([
            'dsn' => 'http://public@example.com/1',
            'default_integrations' => false,
        ])->setHttpClient($httpClient)->getClient();

        try {
            $client->captureEvent(Event::createEvent());
            $this->fail('Expected the cancellation to propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testProcessEventDiscardsEventWhenBeforeSendTransactionCallbackThrows(): void
    {
        $this->assertCallbackFailureDropsEvent(
            'before_send_transaction',
            Event::createTransaction(),
            'The "before_send_transaction" callback failed with exception: "test".'
        );
    }

    public function testProcessEventDiscardsEventWhenBeforeSendCheckInCallbackThrows(): void
    {
        $this->assertCallbackFailureDropsEvent(
            'before_send_check_in',
            Event::createCheckIn(),
            'The "before_send_check_in" callback failed with exception: "test".'
        );
    }

    public function testProcessEventDiscardsEventWhenBeforeSendCallbackReturnsNull(): void
    {
        /** @var LoggerInterface&MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
               ->method('info')
               ->with(
                   new StringMatchesFormatDescription('The event [%s] will be discarded because the "before_send" callback returned "null".'),
                   $this->callback(static function (array $context): bool {
                       return isset($context['event']) && $context['event'] instanceof Event;
                   })
               );

        $options = [
            'before_send' => static function () {
                return null;
            },
            'logger' => $logger,
        ];

        $client = ClientBuilder::create($options)
                               ->getClient();

        $client->captureEvent(Event::createEvent());
    }

    public function testProcessEventDiscardsEventWhenBeforeSendTransactionCallbackReturnsNull(): void
    {
        /** @var LoggerInterface&MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
               ->method('info')
               ->with(
                   new StringMatchesFormatDescription('The transaction [%s] will be discarded because the "before_send_transaction" callback returned "null".'),
                   $this->callback(static function (array $context): bool {
                       return isset($context['event']) && $context['event'] instanceof Event;
                   })
               );

        $options = [
            'before_send_transaction' => static function () {
                return null;
            },
            'logger' => $logger,
        ];

        $client = ClientBuilder::create($options)
                               ->getClient();

        $client->captureEvent(Event::createTransaction());
    }

    public function testProcessEventDiscardsEventWhenBeforeSendCheckInCallbackReturnsNull(): void
    {
        /** @var LoggerInterface&MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
               ->method('info')
               ->with(
                   new StringMatchesFormatDescription('The check_in [%s] will be discarded because the "before_send_check_in" callback returned "null".'),
                   $this->callback(static function (array $context): bool {
                       return isset($context['event']) && $context['event'] instanceof Event;
                   })
               );

        $options = [
            'before_send_check_in' => static function () {
                return null;
            },
            'logger' => $logger,
        ];

        $client = ClientBuilder::create($options)
                               ->getClient();

        $client->captureEvent(Event::createCheckIn());
    }

    private function assertCallbackFailureDropsEvent(string $option, Event $event, string $message): void
    {
        StubLogger::$logs = [];
        StubTransport::$events = [];

        $client = ClientBuilder::create([
            $option => static function (): void {
                throw new \RuntimeException('test');
            },
            'default_integrations' => false,
            'logger' => StubLogger::getInstance(),
        ])->setTransport(StubTransport::getInstance())->getClient();

        $this->assertNull($client->captureEvent($event));
        $this->assertEmpty(StubTransport::$events);
        $this->assertContains([
            'level' => 'error',
            'message' => $message,
            'context' => [],
        ], StubLogger::$logs);
    }

    public function testProcessEventDiscardsEventWhenEventProcessorReturnsNull(): void
    {
        /** @var LoggerInterface&MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
               ->method('info')
               ->with(
                   new StringMatchesFormatDescription('The debug event [%s] will be discarded because one of the event processors returned "null".'),
                   $this->callback(static function (array $context): bool {
                       return isset($context['event']) && $context['event'] instanceof Event;
                   })
               );

        $client = ClientBuilder::create(['logger' => $logger])
                               ->getClient();

        $scope = new IsolationScope();
        $scope->addEventProcessor(static function () {
            return null;
        });

        $client->captureMessage('foo', Severity::debug(), $scope);
    }

    public function testAttachStacktrace(): void
    {
        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(static function (Event $event): bool {
                      $result = $event->getStacktrace();

                      return $result !== null;
                  }))
                  ->willReturnCallback(static function (Event $event): Result {
                      return new Result(ResultStatus::success(), $event);
                  });

        $client = ClientBuilder::create(['attach_stacktrace' => true])
                               ->setTransport($transport)
                               ->getClient();

        $this->assertNotNull($client->captureMessage('test'));
    }

    public function testFlush(): void
    {
        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('close')
                  ->with(10)
                  ->willReturn(new Result(ResultStatus::success()));

        $client = ClientBuilder::create()
                               ->setTransport($transport)
                               ->getClient();

        $response = $client->flush(10);

        $this->assertSame(ResultStatus::success(), $response->getStatus());
    }

    public function testBuildEventInCLIDoesntSetTransaction(): void
    {
        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(function (Event $event): bool {
                      $this->assertNull($event->getTransaction());

                      return true;
                  }));

        $client = new Client(
            new Options(),
            $transport,
            'sentry.sdk.identifier',
            '1.2.3',
            $this->createMock(RepresentationSerializerInterface::class)
        );

        $client->captureEvent(Event::createEvent());
    }

    public function testBuildEventWithException(): void
    {
        $options = new Options();
        $previousException = new \RuntimeException('testMessage2');
        $exception = new \Exception('testMessage', 1, $previousException);

        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(function (Event $event): bool {
                      $capturedExceptions = $event->getExceptions();

                      $this->assertCount(2, $capturedExceptions);
                      $this->assertNotNull($capturedExceptions[0]->getStacktrace());
                      $this->assertEquals(new ExceptionMechanism(ExceptionMechanism::TYPE_GENERIC, true, ['code' => 1]), $capturedExceptions[0]->getMechanism());
                      $this->assertSame(\Exception::class, $capturedExceptions[0]->getType());
                      $this->assertSame('testMessage', $capturedExceptions[0]->getValue());

                      $this->assertNotNull($capturedExceptions[1]->getStacktrace());
                      $this->assertEquals(new ExceptionMechanism(ExceptionMechanism::TYPE_GENERIC, true, ['code' => 0]), $capturedExceptions[1]->getMechanism());
                      $this->assertSame(\RuntimeException::class, $capturedExceptions[1]->getType());
                      $this->assertSame('testMessage2', $capturedExceptions[1]->getValue());

                      return true;
                  }));

        $client = new Client(
            $options,
            $transport,
            'sentry.sdk.identifier',
            '1.2.3',
            $this->createMock(RepresentationSerializerInterface::class)
        );

        $client->captureEvent(Event::createEvent(), EventHint::fromArray([
            'exception' => $exception,
        ]));
    }

    public function testBuildEventWithExceptionAndMechansim(): void
    {
        $options = new Options();
        $exception = new \Exception('testMessage');

        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(function (Event $event): bool {
                      $capturedExceptions = $event->getExceptions();

                      $this->assertCount(1, $capturedExceptions);
                      $this->assertNotNull($capturedExceptions[0]->getStacktrace());
                      $this->assertEquals(new ExceptionMechanism(ExceptionMechanism::TYPE_GENERIC, false), $capturedExceptions[0]->getMechanism());
                      $this->assertSame(\Exception::class, $capturedExceptions[0]->getType());
                      $this->assertSame('testMessage', $capturedExceptions[0]->getValue());

                      return true;
                  }));

        $client = new Client(
            $options,
            $transport,
            'sentry.sdk.identifier',
            '1.2.3',
            $this->createMock(RepresentationSerializerInterface::class)
        );

        $client->captureEvent(Event::createEvent(), EventHint::fromArray([
            'exception' => $exception,
            'mechanism' => new ExceptionMechanism(ExceptionMechanism::TYPE_GENERIC, false),
        ]));
    }

    public function testBuildWithErrorException(): void
    {
        $options = new Options();
        $exception = new \ErrorException('testMessage', 0, \E_USER_ERROR);
        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(function (Event $event): bool {
                      $this->assertTrue(Severity::error()->isEqualTo($event->getLevel()));

                      return true;
                  }));

        $client = new Client(
            $options,
            $transport,
            'sentry.sdk.identifier',
            '1.2.3',
            $this->createMock(RepresentationSerializerInterface::class)
        );

        $client->captureEvent(Event::createEvent(), EventHint::fromArray([
            'exception' => $exception,
        ]));
    }

    public function testBuildWithStacktrace(): void
    {
        $options = new Options();
        $options->setAttachStacktrace(true);

        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(function (Event $event): bool {
                      $stacktrace = $event->getStacktrace();

                      $this->assertInstanceOf(Stacktrace::class, $stacktrace);

                      /** @var Frame $lastFrame */
                      $lastFrame = array_reverse($stacktrace->getFrames())[0];

                      $this->assertSame(
                          'Client.php',
                          basename($lastFrame->getFile())
                      );

                      return true;
                  }));

        $client = new Client(
            $options,
            $transport,
            'sentry.sdk.identifier',
            '1.2.3',
            $this->createMock(RepresentationSerializerInterface::class)
        );

        $client->captureEvent(Event::createEvent());
    }

    public function testBuildWithCustomStacktrace(): void
    {
        $options = new Options();

        /** @var TransportInterface&MockObject $transport */
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
                  ->method('send')
                  ->with($this->callback(function (Event $event): bool {
                      $stacktrace = $event->getStacktrace();

                      $this->assertNotNull($stacktrace);

                      /** @var Frame $lastFrame */
                      $lastFrame = array_reverse($stacktrace->getFrames())[0];

                      $this->assertSame(
                          'MyApp.php',
                          $lastFrame->getFile()
                      );

                      return true;
                  }));

        $client = new Client(
            $options,
            $transport,
            'sentry.sdk.identifier',
            '1.2.3',
            $this->createMock(RepresentationSerializerInterface::class)
        );

        $stacktrace = $client->getStacktraceBuilder()->buildFromBacktrace(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 1), 'MyApp.php', 42);

        $event = Event::createEvent();
        $event->setStacktrace($stacktrace);

        $client->captureEvent($event);
    }

    /**
     * @dataProvider getCspReportUrlDataProvider
     */
    public function testGetCspReportUrl(array $options, ?string $expectedUrl): void
    {
        $client = new Client(
            new Options($options),
            $this->createMock(TransportInterface::class),
            'sentry.sdk.identifier',
            '1.2.3',
            $this->createMock(RepresentationSerializerInterface::class)
        );

        $this->assertSame($expectedUrl, $client->getCspReportUrl());
    }

    public static function getCspReportUrlDataProvider(): \Generator
    {
        yield [
            ['dsn' => null],
            null,
            null,
        ];

        yield [
            ['dsn' => 'https://public:secret@example.com/1'],
            'https://example.com/api/1/security/?sentry_key=public',
        ];

        yield [
            [
                'dsn' => 'https://public:secret@example.com/1',
                'release' => 'dev-release',
            ],
            'https://example.com/api/1/security/?sentry_key=public&sentry_release=dev-release',
        ];

        yield [
            [
                'dsn' => 'https://public:secret@example.com/1',
                'environment' => 'development',
            ],
            'https://example.com/api/1/security/?sentry_key=public&sentry_environment=development',
        ];

        yield [
            [
                'dsn' => 'https://public:secret@example.com/1',
                'release' => 'dev-release',
                'environment' => 'development',
            ],
            'https://example.com/api/1/security/?sentry_key=public&sentry_release=dev-release&sentry_environment=development',
        ];
    }
}
