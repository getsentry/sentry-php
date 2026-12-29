<?php

declare(strict_types=1);

namespace Sentry\Tests\Integration;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Integration\TransactionIntegration;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\Tracing\NoOpStreamedSpan;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\TraceId;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;

use function Sentry\withIsolationScope;

final class TransactionIntegrationTest extends TestCase
{
    /**
     * @dataProvider setupOnceDataProvider
     *
     * @backupGlobals
     */
    public function testSetupOnce(Event $event, bool $isIntegrationEnabled, ?EventHint $hint, array $serverGlobals, ?string $expectedTransaction): void
    {
        $_SERVER = array_merge($_SERVER, $serverGlobals);

        $integration = new TransactionIntegration();
        $integration->setupOnce();

        /** @var ClientInterface&MockObject $client */
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getIntegration')
            ->willReturn($isIntegrationEnabled ? $integration : null);

        SentrySdk::init($client);

        withIsolationScope(function (IsolationScope $scope) use ($event, $hint, $expectedTransaction): void {
            $event = SentrySdk::getGlobalScope()->merge($scope)->applyToEvent($event, $hint);

            $this->assertNotNull($event);
            $this->assertSame($event->getTransaction(), $expectedTransaction);
        });
    }

    public static function setupOnceDataProvider(): \Generator
    {
        yield [
            Event::createEvent(),
            true,
            null,
            [],
            null,
        ];

        yield [
            Event::createEvent(),
            false,
            null,
            [],
            null,
        ];

        yield [
            Event::createEvent(),
            true,
            null,
            ['PATH_INFO' => '/foo/bar'],
            '/foo/bar',
        ];

        yield [
            Event::createEvent(),
            true,
            null,
            ['PATH_INFO' => ''],
            null,
        ];

        yield [
            Event::createEvent(),
            true,
            null,
            ['REQUEST_URI' => '/foo/bar?baz=qux'],
            '/foo/bar',
        ];

        yield [
            Event::createEvent(),
            true,
            null,
            ['PATH_INFO' => '', 'REQUEST_URI' => '/foo/bar'],
            '/foo/bar',
        ];

        yield [
            Event::createEvent(),
            true,
            null,
            ['PATH_INFO' => '/foo/bar', 'REQUEST_URI' => '/index.php/foo/bar'],
            '/foo/bar',
        ];

        yield [
            Event::createEvent(),
            true,
            null,
            ['REQUEST_URI' => '?baz=qux'],
            null,
        ];

        yield [
            Event::createEvent(),
            false,
            null,
            ['REQUEST_URI' => '/foo/bar'],
            null,
        ];

        yield [
            Event::createEvent(),
            true,
            null,
            ['PATH_INFO' => ['/foo/bar']],
            null,
        ];

        yield [
            Event::createEvent(),
            true,
            EventHint::fromArray([
                'extra' => [
                    'transaction' => '/foo/bar',
                ],
            ]),
            [],
            '/foo/bar',
        ];

        $event = Event::createEvent();
        $event->setTransaction('/foo/bar');

        yield [
            $event,
            true,
            null,
            [],
            '/foo/bar',
        ];

        $event = Event::createEvent();
        $event->setTransaction('/foo/bar');

        yield [
            $event,
            false,
            null,
            [],
            '/foo/bar',
        ];

        yield [
            Event::createEvent(),
            true,
            EventHint::fromArray([
                'extra' => [
                    'transaction' => '/some/other',
                ],
            ]),
            ['PATH_INFO' => '/foo/bar'],
            '/some/other',
        ];

        yield [
            Event::createEvent(),
            false,
            EventHint::fromArray([
                'extra' => [
                    'transaction' => '/some/other',
                ],
            ]),
            ['PATH_INFO' => '/foo/bar'],
            null,
        ];
    }

    /**
     * @dataProvider setupOnceWithActiveTransactionDataProvider
     *
     * @backupGlobals
     */
    public function testSetupOnceWithActiveTransaction(Event $event, ?EventHint $hint, string $expectedTransaction): void
    {
        $_SERVER = array_merge($_SERVER, ['PATH_INFO' => '/foo/bar', 'REQUEST_URI' => '/foo/bar']);

        $integration = new TransactionIntegration();
        $integration->setupOnce();

        /** @var ClientInterface&MockObject $client */
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getIntegration')
            ->willReturn($integration);

        $client->method('getOptions')
            ->willReturn(new Options());

        SentrySdk::init($client);

        withIsolationScope(function (IsolationScope $scope) use ($event, $hint, $expectedTransaction): void {
            $scope->setSpan(new Transaction(new TransactionContext('GET /users/{id}')));

            $event = SentrySdk::getGlobalScope()->merge($scope)->applyToEvent($event, $hint);

            $this->assertNotNull($event);
            $this->assertSame($expectedTransaction, $event->getTransaction());
        });
    }

    public static function setupOnceWithActiveTransactionDataProvider(): \Generator
    {
        yield [
            Event::createEvent(),
            null,
            'GET /users/{id}',
        ];

        yield [
            Event::createEvent(),
            EventHint::fromArray([
                'extra' => [
                    'transaction' => '/some/other',
                ],
            ]),
            '/some/other',
        ];

        $event = Event::createEvent();
        $event->setTransaction('/some/other');

        yield [
            $event,
            null,
            '/some/other',
        ];
    }

    /**
     * @dataProvider setupOnceInStreamModeDataProvider
     *
     * @backupGlobals
     */
    public function testSetupOnceInStreamMode(
        Event $event,
        ?EventHint $hint,
        ?StreamedSpan $streamedSpan,
        ?Transaction $legacyTransaction,
        ?string $expectedTransaction
    ): void {
        $_SERVER = array_merge($_SERVER, ['PATH_INFO' => '/foo/bar', 'REQUEST_URI' => '/foo/bar']);

        $integration = new TransactionIntegration();
        $integration->setupOnce();

        /** @var ClientInterface&MockObject $client */
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getIntegration')
            ->willReturn($integration);
        $client->method('getOptions')
            ->willReturn(new Options(['trace_lifecycle' => 'stream']));

        SentrySdk::init($client);

        withIsolationScope(function (IsolationScope $scope) use ($event, $hint, $streamedSpan, $legacyTransaction, $expectedTransaction): void {
            if ($legacyTransaction !== null) {
                $scope->setSpan($legacyTransaction);
            }

            if ($streamedSpan !== null) {
                $scope->setStreamedSpan($streamedSpan);
            }

            $event = SentrySdk::getGlobalScope()->merge($scope)->applyToEvent($event, $hint, $scope->getClient()->getOptions());

            $this->assertNotNull($event);
            $this->assertSame($expectedTransaction, $event->getTransaction());
        });
    }

    public static function setupOnceInStreamModeDataProvider(): \Generator
    {
        $segment = new StreamedSpan('GET /users/{id}', TraceId::generate());
        $child = new StreamedSpan('SELECT 1', $segment->getTraceId(), [], $segment->getSpanId(), $segment);
        $legacyTransaction = new Transaction(new TransactionContext('legacy-tx'));

        yield 'active segment sets transaction name' => [
            Event::createEvent(),
            null,
            $segment,
            $legacyTransaction,
            'GET /users/{id}',
        ];

        yield 'active child uses segment name' => [
            Event::createEvent(),
            null,
            $child,
            $legacyTransaction,
            'GET /users/{id}',
        ];

        yield 'hint transaction overrides active segment name' => [
            Event::createEvent(),
            EventHint::fromArray(['extra' => ['transaction' => '/from/hint']]),
            $segment,
            null,
            '/from/hint',
        ];

        $eventWithTransaction = Event::createEvent();
        $eventWithTransaction->setTransaction('/explicit');

        yield 'explicit event transaction is preserved' => [
            $eventWithTransaction,
            null,
            $segment,
            null,
            '/explicit',
        ];

        $unsampledSegment = new NoOpStreamedSpan(null, null, null, 'GET /users/{id}');

        yield 'unsampled segment sets transaction name' => [
            Event::createEvent(),
            null,
            $unsampledSegment,
            $legacyTransaction,
            'GET /users/{id}',
        ];

        yield 'unsampled child uses segment name' => [
            Event::createEvent(),
            null,
            new NoOpStreamedSpan(null, $unsampledSegment),
            $legacyTransaction,
            'GET /users/{id}',
        ];

        yield 'empty segment name falls back to request path' => [
            Event::createEvent(),
            null,
            new StreamedSpan('', TraceId::generate()),
            $legacyTransaction,
            '/foo/bar',
        ];

        yield 'legacy transaction alone is ignored in stream mode' => [
            Event::createEvent(),
            null,
            null,
            $legacyTransaction,
            '/foo/bar',
        ];
    }
}
