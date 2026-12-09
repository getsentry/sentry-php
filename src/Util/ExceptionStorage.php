<?php

declare(strict_types=1);

namespace Sentry\Util;

/**
 * Stores seen {@see \Throwable} instances by object identity using a WeakMap on
 * PHP 8.0+ and a bounded RingBuffer fallback on older PHP versions.
 *
 * @internal
 */
final class ExceptionStorage
{
    /**
     * Maximum number of exception references kept on PHP < 8.0 where WeakMap is
     * not available.
     */
    private const FALLBACK_CAPACITY = 100;

    /**
     * @var \WeakMap<\Throwable, bool>|null
     */
    private $weakMap;

    /**
     * @var RingBuffer<\Throwable>|null
     */
    private $fallbackBuffer;

    public function contains(\Throwable $exception): bool
    {
        if (\PHP_VERSION_ID >= 80000) {
            return $this->weakMap !== null && isset($this->weakMap[$exception]);
        }

        return $this->fallbackBuffer !== null
            && \in_array($exception, $this->fallbackBuffer->toArray(), true);
    }

    public function add(\Throwable $exception): void
    {
        if (\PHP_VERSION_ID >= 80000) {
            if ($this->weakMap === null) {
                /** @var \WeakMap<\Throwable, bool> $weakMap */
                $weakMap = new \WeakMap();
                $this->weakMap = $weakMap;
            }

            $this->weakMap[$exception] = true;

            return;
        }

        if ($this->fallbackBuffer === null) {
            /** @var RingBuffer<\Throwable> $fallbackBuffer */
            $fallbackBuffer = new RingBuffer(self::FALLBACK_CAPACITY);
            $this->fallbackBuffer = $fallbackBuffer;
        }

        if (!\in_array($exception, $this->fallbackBuffer->toArray(), true)) {
            $this->fallbackBuffer->push($exception);
        }
    }
}
