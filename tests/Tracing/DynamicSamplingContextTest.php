<?php

declare(strict_types=1);

namespace Sentry\Tests\Tracing;

use PHPUnit\Framework\TestCase;
use Sentry\ClientInterface;
use Sentry\NoOpClient;
use Sentry\Options;
use Sentry\State\IsolationScope;
use Sentry\Tracing\DynamicSamplingContext;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\TraceId;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Sentry\Tracing\TransactionSource;

final class DynamicSamplingContextTest extends TestCase
{
    /**
     * @dataProvider fromHeaderDataProvider
     */
    public function testFromHeader(
        string $header,
        ?string $expectedTraceId,
        ?string $expectedPublicKey,
        ?string $expectedSampleRate,
        ?string $expectedRelease,
        ?string $expectedEnvironment,
        ?string $expectedTransaction,
        ?string $expectedSampleRand
    ): void {
        $samplingContext = DynamicSamplingContext::fromHeader($header);

        $this->assertSame($expectedTraceId, $samplingContext->get('trace_id'));
        $this->assertSame($expectedPublicKey, $samplingContext->get('public_key'));
        $this->assertSame($expectedSampleRate, $samplingContext->get('sample_rate'));
        $this->assertSame($expectedRelease, $samplingContext->get('release'));
        $this->assertSame($expectedEnvironment, $samplingContext->get('environment'));
        $this->assertSame($expectedTransaction, $samplingContext->get('transaction'));
        $this->assertSame($expectedSampleRand, $samplingContext->get('sample_rand'));
    }

    public static function fromHeaderDataProvider(): \Generator
    {
        yield [
            '',
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
        ];

        yield [
            'sentry-trace_id=d49d9bf66f13450b81f65bc51cf49c03,sentry-public_key=public,sentry-sample_rate=1',
            'd49d9bf66f13450b81f65bc51cf49c03',
            'public',
            '1',
            null,
            null,
            null,
            null,
        ];

        yield [
            'sentry-trace_id=d49d9bf66f13450b81f65bc51cf49c03,sentry-public_key=public,sentry-sample_rate=1,sentry-release=1.0.0,sentry-environment=test,sentry-transaction=<unlabeled transaction>,sentry-sample_rand=0.5',
            'd49d9bf66f13450b81f65bc51cf49c03',
            'public',
            '1',
            '1.0.0',
            'test',
            '<unlabeled transaction>',
            '0.5',
        ];

        yield 'optional whitespace around the delimiters is ignored' => [
            "sentry-trace_id = d49d9bf66f13450b81f65bc51cf49c03 , sentry-public_key\t=\tpublic,sentry-sample_rate= 1,sentry-release =dock%207 ; property = value",
            'd49d9bf66f13450b81f65bc51cf49c03',
            'public',
            '1',
            'dock 7',
            null,
            null,
            null,
        ];

        yield 'percent-encoded whitespace is part of the value' => [
            'sentry-release=%20dock%207%20',
            null,
            null,
            null,
            ' dock 7 ',
            null,
            null,
            null,
        ];
    }

    public function testFromTransaction(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options([
                'dsn' => 'http://public@example.com/sentry/1',
                'release' => '1.0.0',
                'environment' => 'test',
            ]));

        $transactionContext = new TransactionContext();
        $transactionContext->setName('foo');

        $transaction = new Transaction($transactionContext);
        $transaction->getMetadata()->setSamplingRate(1.0);
        $transaction->getMetadata()->setSampleRand(0.5);

        $samplingContext = DynamicSamplingContext::fromTransaction($transaction, $client);

        $this->assertSame((string) $transaction->getTraceId(), $samplingContext->get('trace_id'));
        $this->assertSame((string) $transaction->getMetaData()->getSamplingRate(), $samplingContext->get('sample_rate'));
        $this->assertSame('foo', $samplingContext->get('transaction'));
        $this->assertSame('public', $samplingContext->get('public_key'));
        $this->assertSame('1.0.0', $samplingContext->get('release'));
        $this->assertSame('test', $samplingContext->get('environment'));
        $this->assertSame('0.5', $samplingContext->get('sample_rand'));
        $this->assertTrue($samplingContext->isFrozen());
    }

    public function testFromTransactionSourceUrl(): void
    {
        $transactionContext = new TransactionContext();
        $transactionContext->setName('/foo/bar/123');
        $transactionContext->setSource(TransactionSource::url());

        $transaction = new Transaction($transactionContext);

        $samplingContext = DynamicSamplingContext::fromTransaction($transaction, new NoOpClient());

        $this->assertNull($samplingContext->get('transaction'));
    }

    public function testFromStreamedSpan(): void
    {
        $options = new Options([
            'dsn' => 'http://public@o1.example.com/1',
            'release' => '1.0.0',
            'environment' => 'test',
        ]);

        $span = new StreamedSpan('GET /users/{id}', new TraceId('21160e9b836d479f81611368b2aa3d2c'), [
            'sentry.segment.name.source' => 'route',
        ]);

        $samplingContext = DynamicSamplingContext::fromStreamedSpan($span, $options, 0.5, 0.25);

        $this->assertSame([
            'trace_id' => '21160e9b836d479f81611368b2aa3d2c',
            'sample_rate' => '0.5',
            'transaction' => 'GET /users/{id}',
            'public_key' => 'public',
            'org_id' => '1',
            'release' => '1.0.0',
            'environment' => 'test',
            'sampled' => 'true',
            'sample_rand' => '0.25',
        ], $samplingContext->getEntries());
        $this->assertTrue($samplingContext->isFrozen());
    }

    public function testFromStreamedSpanUsesConfiguredOrgIdOverDsnOrgId(): void
    {
        $options = new Options([
            'dsn' => 'http://public@o1.example.com/1',
            'org_id' => 2,
        ]);

        $span = new StreamedSpan('job', TraceId::generate());
        $samplingContext = DynamicSamplingContext::fromStreamedSpan($span, $options, null, 0.5);

        $this->assertSame('2', $samplingContext->get('org_id'));
        $this->assertNull($samplingContext->get('sample_rate'));
        $this->assertSame('job', $samplingContext->get('transaction'));
    }

    public function testFromStreamedSpanOmitsLowQualityOrEmptyTransactionName(): void
    {
        $options = new Options();

        $urlSpan = new StreamedSpan('/foo/bar/123', TraceId::generate(), [
            'sentry.segment.name.source' => (string) TransactionSource::url(),
        ]);
        $emptySpan = new StreamedSpan('', TraceId::generate());

        $this->assertNull(DynamicSamplingContext::fromStreamedSpan($urlSpan, $options, 1.0, 0.5)->get('transaction'));
        $this->assertNull(DynamicSamplingContext::fromStreamedSpan($emptySpan, $options, 1.0, 0.5)->get('transaction'));
    }

    public function testFromUnsampledPropagationContext(): void
    {
        $options = new Options([
            'dsn' => 'http://public@o1.example.com/1',
            'release' => '1.0.0',
            'environment' => 'test',
        ]);

        $propagationContext = PropagationContext::fromDefaults();
        $propagationContext->setTraceId(new TraceId('21160e9b836d479f81611368b2aa3d2c'));

        $samplingContext = DynamicSamplingContext::fromUnsampledPropagationContext($options, $propagationContext, 0.25, 0.8);

        $this->assertSame([
            'trace_id' => '21160e9b836d479f81611368b2aa3d2c',
            'sample_rate' => '0.25',
            'public_key' => 'public',
            'org_id' => '1',
            'release' => '1.0.0',
            'environment' => 'test',
            'sampled' => 'false',
            'sample_rand' => '0.8',
        ], $samplingContext->getEntries());
        $this->assertTrue($samplingContext->isFrozen());

        $withoutSampleRate = DynamicSamplingContext::fromUnsampledPropagationContext($options, $propagationContext, null, 0.8);

        $this->assertNull($withoutSampleRate->get('sample_rate'));
        $this->assertSame('false', $withoutSampleRate->get('sampled'));
    }

    public function testFromOptions(): void
    {
        $options = new Options([
            'dsn' => 'http://public@example.com/sentry/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'traces_sample_rate' => 0.5,
        ]);

        $propagationContext = PropagationContext::fromDefaults();
        $propagationContext->setTraceId(new TraceId('21160e9b836d479f81611368b2aa3d2c'));
        $propagationContext->setSampleRand(0.5);

        $scope = new IsolationScope();
        $scope->setPropagationContext($propagationContext);

        $samplingContext = DynamicSamplingContext::fromOptions($options, $scope);

        $this->assertSame('21160e9b836d479f81611368b2aa3d2c', $samplingContext->get('trace_id'));
        $this->assertSame('0.5', $samplingContext->get('sample_rate'));
        $this->assertSame('public', $samplingContext->get('public_key'));
        $this->assertSame('1.0.0', $samplingContext->get('release'));
        $this->assertSame('test', $samplingContext->get('environment'));
        $this->assertSame('0.5', $samplingContext->get('sample_rand'));
        $this->assertTrue($samplingContext->isFrozen());
    }

    public function testFromOptionsUsesConfiguredOrgIdOverDsnOrgId(): void
    {
        $options = new Options([
            'dsn' => 'http://public@o1.example.com/1',
            'org_id' => 2,
        ]);

        $scope = new IsolationScope();
        $samplingContext = DynamicSamplingContext::fromOptions($options, $scope);

        $this->assertSame('2', $samplingContext->get('org_id'));
    }

    public function testFromOptionsFallsBackToDsnOrgId(): void
    {
        $options = new Options([
            'dsn' => 'http://public@o1.example.com/1',
        ]);

        $scope = new IsolationScope();
        $samplingContext = DynamicSamplingContext::fromOptions($options, $scope);

        $this->assertSame('1', $samplingContext->get('org_id'));
    }

    public function testFromTransactionUsesConfiguredOrgIdOverDsnOrgId(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options([
                'dsn' => 'http://public@o1.example.com/1',
                'org_id' => 2,
            ]));

        $transaction = new Transaction(new TransactionContext());
        $samplingContext = DynamicSamplingContext::fromTransaction($transaction, $client);

        $this->assertSame('2', $samplingContext->get('org_id'));
    }

    public function testFromTransactionFallsBackToDsnOrgId(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options([
                'dsn' => 'http://public@o1.example.com/1',
            ]));

        $transaction = new Transaction(new TransactionContext());
        $samplingContext = DynamicSamplingContext::fromTransaction($transaction, $client);

        $this->assertSame('1', $samplingContext->get('org_id'));
    }

    /**
     * @dataProvider getEntriesDataProvider
     */
    public function testGetEntries(DynamicSamplingContext $samplingContext, array $expectedDynamicSamplingContext): void
    {
        $this->assertSame($expectedDynamicSamplingContext, $samplingContext->getEntries());
    }

    public static function getEntriesDataProvider(): \Generator
    {
        yield [
            DynamicSamplingContext::fromHeader(''),
            [],
        ];

        yield [
            DynamicSamplingContext::fromHeader('sentry-trace_id=d49d9bf66f13450b81f65bc51cf49c03,sentry-public_key=public,sentry-sample_rate=1'),
            [
                'trace_id' => 'd49d9bf66f13450b81f65bc51cf49c03',
                'public_key' => 'public',
                'sample_rate' => '1',
            ],
        ];

        yield [
            DynamicSamplingContext::fromHeader('sentry-trace_id=d49d9bf66f13450b81f65bc51cf49c03,sentry-public_key=public,sentry-sample_rate=1,foo=bar;foo;bar;bar=baz'),
            [
                'trace_id' => 'd49d9bf66f13450b81f65bc51cf49c03',
                'public_key' => 'public',
                'sample_rate' => '1',
            ],
        ];
    }

    /**
     * @dataProvider toStringDataProvider
     */
    public function testToString(DynamicSamplingContext $samplingContext, string $expectedString): void
    {
        $this->assertSame($expectedString, (string) $samplingContext);
    }

    public static function toStringDataProvider(): \Generator
    {
        yield [
            DynamicSamplingContext::fromHeader(''),
            '',
        ];

        yield [
            DynamicSamplingContext::fromHeader('sentry-trace_id=d49d9bf66f13450b81f65bc51cf49c03,sentry-public_key=public,sentry-sample_rate=1'),
            'sentry-trace_id=d49d9bf66f13450b81f65bc51cf49c03,sentry-public_key=public,sentry-sample_rate=1',
        ];

        yield [
            DynamicSamplingContext::fromHeader('sentry-trace_id=d49d9bf66f13450b81f65bc51cf49c03,sentry-public_key=public,sentry-sample_rate=1,foo=bar;foo;bar;bar=baz'),
            'sentry-trace_id=d49d9bf66f13450b81f65bc51cf49c03,sentry-public_key=public,sentry-sample_rate=1',
        ];

        yield [
            DynamicSamplingContext::fromHeader('foo=bar;foo;bar;bar=baz'),
            '',
        ];
    }
}
