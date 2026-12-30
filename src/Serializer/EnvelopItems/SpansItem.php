<?php

declare(strict_types=1);

namespace Sentry\Serializer\EnvelopItems;

use Sentry\Attributes\Attribute;
use Sentry\Event;
use Sentry\EventType;
use Sentry\Tracing\StreamedSpan;
use Sentry\Util\JSON;

/**
 * @internal
 */
class SpansItem implements EnvelopeItemInterface
{
    public static function toEnvelopeItem(Event $event): string
    {
        $spans = $event->getStreamedSpans();

        $header = [
            'type' => (string) EventType::spans(),
            'item_count' => \count($spans),
            'content_type' => 'application/vnd.sentry.items.span.v2+json',
        ];

        return \sprintf(
            "%s\n%s",
            JSON::encode($header),
            JSON::encode([
                'version' => 2,
                'items' => array_map(static function (StreamedSpan $span): array {
                    $item = [
                        'trace_id' => (string) $span->getTraceId(),
                        'span_id' => (string) $span->getSpanId(),
                        'name' => $span->getName(),
                        'status' => (string) $span->getStatus(),
                        'is_segment' => $span->isSegment(),
                        'start_timestamp' => $span->getStartTimestamp(),
                        'end_timestamp' => $span->getEndTimestamp(),
                        'attributes' => (object) array_map(static function (Attribute $attribute): array {
                            return [
                                'type' => $attribute->getType(),
                                'value' => $attribute->getValue(),
                            ];
                        }, $span->getAttributes()->all()),
                    ];

                    if ($span->getParentSpanId() !== null) {
                        $item['parent_span_id'] = (string) $span->getParentSpanId();
                    }

                    return $item;
                }, $spans),
            ])
        );
    }
}
