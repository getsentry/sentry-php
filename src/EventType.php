<?php

declare(strict_types=1);

namespace Sentry;

/**
 * This enum represents all the possible types of events that a Sentry server
 * supports.
 *
 * @author Stefano Arlandini <sarlandini@alice.it>
 */
final class EventType
{
    /**
     * @var string The value of the enum instance
     */
    private $value;

    /**
     * @var array<string, self> A list of cached enum instances
     */
    private static $instances = [];

    private function __construct(string $value)
    {
        $this->value = $value;
    }

    public static function event(): self
    {
        return self::getInstance('event');
    }

    public static function transaction(): self
    {
        return self::getInstance('transaction');
    }

    public static function checkIn(): self
    {
        return self::getInstance('check_in');
    }

    public static function logs(): self
    {
        return self::getInstance('log');
    }

    public static function metrics(): self
    {
        return self::getInstance('trace_metric');
    }

    public static function spans(): self
    {
        return self::getInstance('span');
    }

    public static function profileChunk(): self
    {
        return self::getInstance('profile_chunk');
    }

    public static function clientReport(): self
    {
        return self::getInstance('client_report');
    }

    /**
     * List of all cases on the enum.
     *
     * @return self[]
     */
    public static function cases(): array
    {
        return [
            self::event(),
            self::transaction(),
            self::checkIn(),
            self::logs(),
            self::metrics(),
            self::spans(),
            self::profileChunk(),
            self::clientReport(),
        ];
    }

    public function requiresEventId(): bool
    {
        switch ($this) {
            case self::metrics():
            case self::logs():
            case self::spans():
            case self::profileChunk():
            case self::clientReport():
                return false;
            default:
                return true;
        }
    }

    /**
     * Specifies whether event processors should run for this type of event.
     */
    public function requiresEventProcessors(): bool
    {
        switch ($this) {
            case self::event():
            case self::transaction():
                return true;
            default:
                return false;
        }
    }

    /**
     * Returns false if rate limiting should not be applied.
     */
    public function requiresRateLimiting(): bool
    {
        return $this !== self::clientReport();
    }

    public function __toString(): string
    {
        return $this->value;
    }

    private static function getInstance(string $value): self
    {
        if (!isset(self::$instances[$value])) {
            self::$instances[$value] = new self($value);
        }

        return self::$instances[$value];
    }
}
