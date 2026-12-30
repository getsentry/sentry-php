<?php

declare(strict_types=1);

namespace Sentry\Tests\Tracing;

use PHPUnit\Framework\TestCase;
use Sentry\Tracing\NoOpStreamedSpan;
use Sentry\Tracing\StreamedSpanStatus;

final class NoOpStreamedSpanTest extends TestCase
{
    public function testRecordsNoData(): void
    {
        $span = new NoOpStreamedSpan();
        $result = $span->setName('GET /users')
            ->setStatus(StreamedSpanStatus::error())
            ->setAttribute('foo', 'bar')
            ->setAttributes(['bar' => 'baz'])
            ->removeAttribute('foo');
        $span->getAttributes()->set('foo', 'bar');
        $span->end();

        $this->assertSame($span, $result);
        $this->assertSame('', $span->getName());
        $this->assertSame(StreamedSpanStatus::ok(), $span->getStatus());
        $this->assertSame([], $span->getAttributes()->all());
        $this->assertNull($span->getEndTimestamp());
    }

    public function testUsesPlaceholderIds(): void
    {
        $span = new NoOpStreamedSpan();

        $this->assertSame('00000000000000000000000000000000', (string) $span->getTraceId());
        $this->assertSame('0000000000000000', (string) $span->getSpanId());
        $this->assertNull($span->getParentSpanId());
    }
}
