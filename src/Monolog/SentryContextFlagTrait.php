<?php

declare(strict_types=1);

namespace Sentry\Monolog;

use Monolog\LogRecord;

/**
 * Allows a single log record to opt out of being reported as a Sentry issue
 * by setting the `sentry_ignore` key of its context to `true`, e.g.:
 *
 *     $logger->warning('Invalid CSV row', ['sentry_ignore' => true]);
 *
 * The record is still handled by every other handler (including the
 * {@see BreadcrumbHandler} and the {@see LogsHandler}), so it remains
 * available as context should another record trigger an issue.
 *
 * @internal
 */
trait SentryContextFlagTrait
{
    /**
     * @param array<string, mixed>|LogRecord $record
     */
    private static function isSentryIssueDisabled($record): bool
    {
        if ($record instanceof LogRecord) {
            return ($record->context['sentry_ignore'] ?? null) === true;
        }

        if (isset($record['context']) && \is_array($record['context'])) {
            return ($record['context']['sentry_ignore'] ?? null) === true;
        }

        return false;
    }
}
