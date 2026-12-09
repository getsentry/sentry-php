<?php

declare(strict_types=1);

namespace Sentry\Transport;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sentry\EventType;
use Sentry\HttpClient\Response;

final class RateLimiter
{
    /**
     * @var string
     */
    public const DATA_CATEGORY_PROFILE = 'profile';

    /**
     * @var string
     */
    public const DATA_CATEGORY_ATTACHMENT = 'attachment';

    /**
     * @var string
     */
    private const DATA_CATEGORY_ATTACHMENT_ITEM = 'attachment_item';

    /**
     * @var string
     */
    private const DATA_CATEGORY_ERROR = 'error';

    /**
     * @var string
     */
    private const DATA_CATEGORY_LOG_ITEM = 'log_item';

    /**
     * @var string
     */
    private const DATA_CATEGORY_CHECK_IN = 'monitor';

    /**
     * The name of the header to look at to know the rate limits for the events
     * categories supported by the server.
     */
    private const RATE_LIMITS_HEADER = 'X-Sentry-Rate-Limits';

    /**
     * The name of the header to look at to know after how many seconds the HTTP
     * request should be retried.
     */
    private const RETRY_AFTER_HEADER = 'Retry-After';

    /**
     * The number of seconds after which an HTTP request can be retried.
     */
    private const DEFAULT_RETRY_AFTER_SECONDS = 60;

    /**
     * @var array<string, float> The map of time instants (in float seconds) for each
     *                           event category after which an HTTP request can be retried
     */
    private $rateLimits = [];

    /**
     * @var LoggerInterface A PSR-3 logger
     */
    private $logger;

    public function __construct(?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? new NullLogger();
    }

    public function handleResponse(Response $response): bool
    {
        $now = microtime(true);

        if ($response->hasHeader(self::RATE_LIMITS_HEADER)) {
            foreach (explode(',', $response->getHeaderLine(self::RATE_LIMITS_HEADER)) as $limit) {
                $limit = trim($limit);

                // Skip empty limits, e.g. caused by a trailing comma
                if ($limit === '') {
                    continue;
                }

                /**
                 * $parameters[0] - retry_after
                 * $parameters[1] - categories (if missing or empty, the limit applies to all categories)
                 * $parameters[2] - scope (not used)
                 * $parameters[3] - reason_code (not used)
                 * $parameters[4] - namespaces (only returned if categories contains "metric_bucket").
                 */
                $parameters = explode(':', $limit, 5);

                $retryAfter = $now + $this->parseRateLimitRetryAfter($parameters[0]);

                foreach (explode(';', $parameters[1] ?? '') as $category) {
                    $disabledUntil = $this->updateRateLimit($category ?: 'all', $retryAfter);

                    $this->logger->warning(
                        \sprintf('Rate limited exceeded for category "%s", backing off until "%s".', $category, gmdate(\DATE_ATOM, (int) ceil($disabledUntil)))
                    );
                }
            }

            return $this->rateLimits !== [];
        }

        if ($response->hasHeader(self::RETRY_AFTER_HEADER)) {
            $retryAfter = $now + $this->parseRetryAfterHeader($now, $response->getHeaderLine(self::RETRY_AFTER_HEADER));
        } elseif ($response->getStatusCode() === 429) {
            // Rate limited responses without any rate limit headers back off all categories for the default duration
            $retryAfter = $now + self::DEFAULT_RETRY_AFTER_SECONDS;
        } else {
            return false;
        }

        $disabledUntil = $this->updateRateLimit('all', $retryAfter);

        $this->logger->warning(
            \sprintf('Rate limited exceeded for all categories, backing off until "%s".', gmdate(\DATE_ATOM, (int) ceil($disabledUntil)))
        );

        return true;
    }

    /**
     * @param string|EventType $eventType
     */
    public function isRateLimited($eventType): bool
    {
        return $this->getDisabledUntilTimestamp($eventType) > microtime(true);
    }

    /**
     * @param string|EventType $eventType
     */
    public function getDisabledUntil($eventType): int
    {
        return (int) ceil($this->getDisabledUntilTimestamp($eventType));
    }

    /**
     * @param string|EventType $eventType
     */
    private function getDisabledUntilTimestamp($eventType): float
    {
        $eventType = $eventType instanceof EventType ? (string) $eventType : $eventType;

        if ($eventType === 'event') {
            $eventType = self::DATA_CATEGORY_ERROR;
        } elseif ($eventType === 'log') {
            $eventType = self::DATA_CATEGORY_LOG_ITEM;
        } elseif ($eventType === 'check_in') {
            $eventType = self::DATA_CATEGORY_CHECK_IN;
        }

        $disabledUntil = max($this->rateLimits['all'] ?? 0.0, $this->rateLimits[$eventType] ?? 0.0);

        // Attachments can be dropped for size or for count, so we have to check the count here as well
        if ($eventType === self::DATA_CATEGORY_ATTACHMENT) {
            $disabledUntil = max($disabledUntil, $this->rateLimits[self::DATA_CATEGORY_ATTACHMENT_ITEM] ?? 0.0);
        }

        return $disabledUntil;
    }

    private function parseRetryAfterHeader(float $currentTime, string $header): float
    {
        if (is_numeric($header) && preg_match('/^\d+$/', $header) === 1) {
            return (float) $header;
        }

        $headerDate = \DateTimeImmutable::createFromFormat(\DateTimeImmutable::RFC1123, $header);

        if ($headerDate !== false && $headerDate->getTimestamp() >= $currentTime) {
            return (float) $headerDate->getTimestamp() - $currentTime;
        }

        return (float) self::DEFAULT_RETRY_AFTER_SECONDS;
    }

    /**
     * Stores the rate limit for the given category, keeping the existing one if it
     * lasts longer, and returns the time until it is rate limited.
     */
    private function updateRateLimit(string $category, float $disabledUntil): float
    {
        $this->rateLimits[$category] = max($this->rateLimits[$category] ?? 0.0, $disabledUntil);

        return $this->rateLimits[$category];
    }

    /**
     * Parses the number of seconds of a limit in the X-Sentry-Rate-Limits header,
     * which can be either an integer or a floating point number.
     */
    private function parseRateLimitRetryAfter(string $retryAfter): float
    {
        if (is_numeric($retryAfter)) {
            return max(0.0, (float) $retryAfter);
        }

        return (float) self::DEFAULT_RETRY_AFTER_SECONDS;
    }
}
