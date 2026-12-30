<?php

declare(strict_types=1);

namespace Sentry\Tests\Tracing;

use PHPUnit\Framework\TestCase;
use Sentry\Options;
use Sentry\Tests\StubLogger;
use Sentry\Tracing\SpanFilter;

final class SpanFilterTest extends TestCase
{
    protected function setUp(): void
    {
        StubLogger::$logs = [];
    }

    public function testInvalidRegexIsLoggedOnlyOnceAtCompileTime(): void
    {
        $options = new Options([
            'logger' => StubLogger::getInstance(),
            'ignore_spans' => [
                '/[invalid/',
                ['name' => '/[bad-name/', 'attributes' => ['db.system' => 'mysql']],
                ['attributes' => ['db.system' => '/[bad-attr/']],
                'GET /health',
            ],
        ]);

        StubLogger::$logs = [];

        $filter = $options->getIgnoreSpansFilter();
        $this->assertNotNull($filter);
        $this->assertSame($filter, $options->getIgnoreSpansFilter());

        $this->assertFalse($filter->matches('GET /users', ['db.system' => 'mysql']));
        $this->assertFalse($filter->matches('GET /users', ['db.system' => 'mysql']));
        $this->assertTrue($filter->matches('GET /health', []));

        $this->assertSame([
            [
                'level' => 'warning',
                'message' => 'Invalid regex pattern in ignore_spans: "/[invalid/".',
                'context' => [],
            ],
            [
                'level' => 'warning',
                'message' => 'Invalid regex pattern in ignore_spans: "/[bad-name/".',
                'context' => [],
            ],
            [
                'level' => 'warning',
                'message' => 'Invalid regex pattern in ignore_spans: "/[bad-attr/".',
                'context' => [],
            ],
        ], StubLogger::$logs);
    }

    public function testOptionsCachesAndInvalidatesCompiledFilter(): void
    {
        $options = new Options();
        $this->assertNull($options->getIgnoreSpansFilter());

        $options->setIgnoreSpans(['GET /health']);
        $firstFilter = $options->getIgnoreSpansFilter();

        $this->assertNotNull($firstFilter);
        $this->assertSame($firstFilter, $options->getIgnoreSpansFilter());
        $this->assertTrue($firstFilter->matches('GET /health', []));
        $this->assertFalse($firstFilter->matches('GET /ping', []));

        $options->setIgnoreSpans(['GET /ping']);
        $secondFilter = $options->getIgnoreSpansFilter();

        $this->assertNotNull($secondFilter);
        $this->assertNotSame($firstFilter, $secondFilter);
        $this->assertFalse($secondFilter->matches('GET /health', []));
        $this->assertTrue($secondFilter->matches('GET /ping', []));

        $options->setIgnoreSpans([]);
        $this->assertNull($options->getIgnoreSpansFilter());
    }

    public function testFromRulesWithOnlyInvalidRegexesMatchesNothing(): void
    {
        $filter = new SpanFilter(['/[invalid/'], StubLogger::getInstance());

        $this->assertFalse($filter->matches('GET /users', []));
        $this->assertCount(1, StubLogger::$logs);
    }
}
