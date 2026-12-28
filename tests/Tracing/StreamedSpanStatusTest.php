<?php

declare(strict_types=1);

namespace Sentry\Tests\Tracing;

use PHPUnit\Framework\TestCase;
use Sentry\Tracing\StreamedSpanStatus;

final class StreamedSpanStatusTest extends TestCase
{
    public function testOk(): void
    {
        $this->assertSame('ok', (string) StreamedSpanStatus::ok());
        $this->assertSame(StreamedSpanStatus::ok(), StreamedSpanStatus::ok());
    }

    public function testError(): void
    {
        $this->assertSame('error', (string) StreamedSpanStatus::error());
        $this->assertSame(StreamedSpanStatus::error(), StreamedSpanStatus::error());
    }
}
