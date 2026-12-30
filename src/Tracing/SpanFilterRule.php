<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Sentry\Attributes\Attribute;

/**
 * This class is a single rule of the `ignore_spans` option. A span matches if
 * its name and all attributes of the rule match.
 *
 * @internal
 */
final class SpanFilterRule
{
    /**
     * Regex pattern to detect if a string is a regex pattern (starts and ends with / optionally followed by flags).
     * Supported flags: i (case-insensitive), m (multiline), s (dotall), u (unicode).
     */
    private const REGEX_PATTERN_DETECTION = '/^\/.*\/[imsu]*$/';

    /**
     * @var string|null
     */
    private $name;

    /**
     * @var array<string, mixed>
     */
    private $attributes;

    /**
     * @var array<array-key, true> The strings of this rule that are regular expressions
     */
    private $regexes = [];

    /**
     * @param array<string, mixed> $attributes
     *
     * @throws \InvalidArgumentException If the rule contains an invalid regular expression
     */
    public function __construct(?string $name, array $attributes)
    {
        $this->name = $name;
        $this->attributes = $attributes;

        /** @var string[] $patterns */
        $patterns = array_filter(array_merge([$name], array_values($attributes)), '\is_string');

        foreach ($patterns as $pattern) {
            if (preg_match(self::REGEX_PATTERN_DETECTION, $pattern) !== 1) {
                continue;
            }

            if (@preg_match($pattern, '') === false) {
                throw new \InvalidArgumentException(\sprintf('Invalid regex pattern in ignore_spans: "%s".', $pattern));
            }

            $this->regexes[$pattern] = true;
        }
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function matches(string $name, array $attributes): bool
    {
        if ($this->name !== null && !$this->matchesValue($this->name, $name)) {
            return false;
        }

        foreach (array_keys($this->attributes) as $key) {
            if (!\array_key_exists($key, $attributes) || !$this->matchesValue($this->attributes[$key], $attributes[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param mixed $expected
     * @param mixed $actual
     */
    private function matchesValue($expected, $actual): bool
    {
        if ($actual instanceof Attribute) {
            $actual = $actual->getValue();
        }

        if (\is_string($expected) && isset($this->regexes[$expected])) {
            return \is_string($actual) && preg_match($expected, $actual) === 1;
        }

        return $actual === $expected;
    }
}
