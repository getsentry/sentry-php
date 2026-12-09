<?php

declare(strict_types=1);

namespace Sentry\Integration;

use Sentry\Event;
use Sentry\EventHint;
use Sentry\EventType;
use Sentry\SentrySdk;

/**
 * This integration prevents capturing the same exception instance more than
 * once within the same runtime context.
 */
final class DedupeIntegration implements IntegrationInterface
{
    /**
     * {@inheritdoc}
     */
    public function setupOnce(): void
    {
        SentrySdk::getGlobalScope()->addEventProcessor(static function (Event $event, EventHint $hint): ?Event {
            $integration = SentrySdk::getClient()->getIntegration(self::class);

            if ($integration === null) {
                return $event;
            }

            if ($event->getType() !== EventType::event() || $hint->exception === null) {
                return $event;
            }

            $seenExceptions = SentrySdk::getCurrentRuntimeContext()->getSeenExceptions();

            if ($seenExceptions->contains($hint->exception)) {
                SentrySdk::getClient()->getOptions()->getLoggerOrNullLogger()->debug(
                    'Dropping duplicate exception because it was already captured.',
                    ['exception' => $hint->exception]
                );

                return null;
            }

            $seenExceptions->add($hint->exception);

            return $event;
        });
    }
}
