<?php

declare(strict_types=1);

namespace Sentry\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\Integration\DedupeIntegration;
use Sentry\Integration\IntegrationInterface;
use Sentry\SentrySdk;
use Sentry\Tests\StubLogger;
use Sentry\Tests\StubTransport;
use Sentry\Tracing\TransactionContext;

use function Sentry\captureException;
use function Sentry\captureMessage;
use function Sentry\startTransaction;

final class DedupeIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        StubTransport::$events = [];
        StubLogger::$logs = [];
    }

    protected function tearDown(): void
    {
        StubTransport::$events = [];
        StubLogger::$logs = [];
    }

    public function testDropsDuplicateCaptureOfSameExceptionInstance(): void
    {
        $this->initClient();

        $exception = new \RuntimeException('boom');

        $firstEventId = captureException($exception);
        $secondEventId = captureException($exception);

        $this->assertNotNull($firstEventId);
        $this->assertNull($secondEventId);
        $this->assertCount(1, StubTransport::$events);
        $this->assertContains([
            'level' => 'debug',
            'message' => 'Dropping duplicate exception because it was already captured.',
            'context' => ['exception' => $exception],
        ], StubLogger::$logs);
    }

    public function testCapturesDistinctExceptionInstancesWithSameMessage(): void
    {
        $this->initClient();

        $firstEventId = captureException(new \RuntimeException('boom'));
        $secondEventId = captureException(new \RuntimeException('boom'));

        $this->assertNotNull($firstEventId);
        $this->assertNotNull($secondEventId);
        $this->assertNotEquals($firstEventId, $secondEventId);
        $this->assertCount(2, StubTransport::$events);
    }

    public function testDropsDuplicateExceptionWhenInterleavedWithAnotherException(): void
    {
        $this->initClient();

        $firstException = new \RuntimeException('first');
        $secondException = new \LogicException('second');

        $this->assertNotNull(captureException($firstException));
        $this->assertNotNull(captureException($secondException));
        $this->assertNull(captureException($firstException));
        $this->assertCount(2, StubTransport::$events);
    }

    public function testDoesNotDeduplicateMessagesOrTransactions(): void
    {
        $this->initClient(['traces_sample_rate' => 1.0]);

        $this->assertNotNull(captureMessage('same message'));
        $this->assertNotNull(captureMessage('same message'));

        $transaction1 = startTransaction(TransactionContext::make()->setName('GET /test'));
        $transaction1->finish();

        $transaction2 = startTransaction(TransactionContext::make()->setName('GET /test'));
        $transaction2->finish();

        $this->assertCount(4, StubTransport::$events);
    }

    public function testDeduplicationIsScopedPerRuntimeContext(): void
    {
        $this->initClient();

        $exception = new \RuntimeException('shared exception');

        SentrySdk::withContext(function () use ($exception): void {
            $this->assertNotNull(captureException($exception));
            $this->assertNull(captureException($exception));
        });

        SentrySdk::withContext(function () use ($exception): void {
            $this->assertNotNull(captureException($exception));
            $this->assertNull(captureException($exception));
        });

        $this->assertCount(2, StubTransport::$events);
    }

    public function testDoesNotDeduplicateWhenIntegrationIsDisabled(): void
    {
        $this->initClient([
            'integrations' => static function (array $integrations): array {
                return array_values(array_filter($integrations, static function (IntegrationInterface $integration): bool {
                    return !$integration instanceof DedupeIntegration;
                }));
            },
        ]);

        $exception = new \RuntimeException('boom');

        $this->assertNotNull(captureException($exception));
        $this->assertNotNull(captureException($exception));
        $this->assertCount(2, StubTransport::$events);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function initClient(array $options = []): void
    {
        $client = ClientBuilder::create(array_merge([
            'logger' => StubLogger::getInstance(),
        ], $options))
            ->setTransport(StubTransport::getInstance())
            ->getClient();

        SentrySdk::init($client);
        StubLogger::$logs = [];
    }
}
