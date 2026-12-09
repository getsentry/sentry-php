<?php

declare(strict_types=1);

namespace Sentry\Serializer\EnvelopItems;

use Sentry\Attributes\Attribute;
use Sentry\Event;
use Sentry\EventType;
use Sentry\Metrics\Types\Metric;
use Sentry\Util\JSON;

/**
 * @internal
 */
class MetricsItem implements EnvelopeItemInterface
{
    public static function toEnvelopeItem(Event $event): string
    {
        $metrics = $event->getMetrics();

        $header = [
            'type' => (string) EventType::metrics(),
            'item_count' => \count($metrics),
            'content_type' => 'application/vnd.sentry.items.trace-metric+json',
        ];

        return \sprintf(
            "%s\n%s",
            JSON::encode($header),
            JSON::encode([
                'items' => array_map(static function (Metric $metric): array {
                    $item = [
                        'timestamp' => $metric->getTimestamp(),
                        'trace_id' => (string) $metric->getTraceId(),
                        'name' => $metric->getName(),
                        'value' => $metric->getValue(),
                        'type' => $metric->getType(),
                        'attributes' => (object) array_map(static function (Attribute $attribute): array {
                            return [
                                'type' => $attribute->getType(),
                                'value' => $attribute->getValue(),
                            ];
                        }, $metric->getAttributes()->all()),
                    ];

                    if ($metric->getSpanId() !== null) {
                        $item['span_id'] = (string) $metric->getSpanId();
                    }

                    if ($metric->getUnit() !== null) {
                        $item['unit'] = (string) $metric->getUnit();
                    }

                    return $item;
                }, $metrics),
            ])
        );
    }
}
