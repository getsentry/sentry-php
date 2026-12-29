<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Psr\Log\LoggerInterface;

/**
 * This class matches spans against the rules of the `ignore_spans` option. The
 * rules are prepared once, so that invalid patterns are only logged once.
 *
 * @internal
 */
final class SpanFilter
{
    /**
     * @var SpanFilterRule[]
     */
    private $rules = [];

    /**
     * @param array<string|array{name?: string, attributes?: array<string, mixed>}> $rules
     */
    public function __construct(array $rules, LoggerInterface $logger)
    {
        foreach ($rules as $rule) {
            if (\is_string($rule)) {
                $rule = ['name' => $rule];
            }

            try {
                $this->rules[] = new SpanFilterRule($rule['name'] ?? null, $rule['attributes'] ?? []);
            } catch (\InvalidArgumentException $exception) {
                $logger->warning($exception->getMessage());
            }
        }
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function matches(string $name, array $attributes): bool
    {
        foreach ($this->rules as $rule) {
            if ($rule->matches($name, $attributes)) {
                return true;
            }
        }

        return false;
    }
}
