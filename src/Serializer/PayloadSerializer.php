<?php

declare(strict_types=1);

namespace Sentry\Serializer;

use Sentry\Event;
use Sentry\EventType;
use Sentry\Options;
use Sentry\Serializer\EnvelopItems\AttachmentItem;
use Sentry\Serializer\EnvelopItems\CheckInItem;
use Sentry\Serializer\EnvelopItems\ClientReportItem;
use Sentry\Serializer\EnvelopItems\EventItem;
use Sentry\Serializer\EnvelopItems\LogsItem;
use Sentry\Serializer\EnvelopItems\MetricsItem;
use Sentry\Serializer\EnvelopItems\ProfileChunkItem;
use Sentry\Serializer\EnvelopItems\ProfileItem;
use Sentry\Serializer\EnvelopItems\SpansItem;
use Sentry\Serializer\EnvelopItems\TransactionItem;
use Sentry\Tracing\DynamicSamplingContext;
use Sentry\Util\JSON;

/**
 * This is a simple implementation of a serializer that takes in input an event
 * object and returns a serialized string ready to be sent off to Sentry.
 *
 * @internal
 */
final class PayloadSerializer implements PayloadSerializerInterface
{
    /**
     * @var Options The SDK client options
     */
    private $options;

    public function __construct(Options $options)
    {
        $this->options = $options;
    }

    /**
     * {@inheritdoc}
     */
    public function serialize(Event $event): string
    {
        $envelopeHeader = null;
        if ($event->getType() !== EventType::clientReport()) {
            // @see https://develop.sentry.dev/sdk/envelopes/#envelope-headers
            $envelopeHeader = [
                'sent_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'dsn' => (string) $this->options->getDsn(),
                'sdk' => $event->getSdkPayload(),
            ];

            if ($event->getType()->requiresEventId()) {
                $envelopeHeader['event_id'] = (string) $event->getId();
            }

            $sdkMetadata = $event->getSdkMetadata();
            if (isset($sdkMetadata['dynamic_sampling_context']) && $sdkMetadata['dynamic_sampling_context'] instanceof DynamicSamplingContext) {
                $entries = $sdkMetadata['dynamic_sampling_context']->getEntries();

                if (!empty($entries)) {
                    $envelopeHeader['trace'] = $entries;
                }
            }
        }

        $items = [];

        switch ($event->getType()) {
            case EventType::event():
                $items[] = EventItem::toEnvelopeItem($event);
                foreach ($event->getAttachments() as $attachment) {
                    $items[] = AttachmentItem::toAttachmentItem($attachment);
                }
                break;
            case EventType::transaction():
                $items[] = TransactionItem::toEnvelopeItem($event);
                if ($event->getSdkMetadata('profile') !== null) {
                    $items[] = ProfileItem::toEnvelopeItem($event);
                }
                foreach ($event->getAttachments() as $attachment) {
                    $items[] = AttachmentItem::toAttachmentItem($attachment);
                }
                break;
            case EventType::checkIn():
                $items[] = CheckInItem::toEnvelopeItem($event);
                break;
            case EventType::logs():
                $items[] = LogsItem::toEnvelopeItem($event);
                break;
            case EventType::metrics():
                $items[] = MetricsItem::toEnvelopeItem($event);
                break;
            case EventType::spans():
                $items[] = SpansItem::toEnvelopeItem($event);
                break;
            case EventType::profileChunk():
                $items[] = ProfileChunkItem::toEnvelopeItem($event);
                break;
            case EventType::clientReport():
                $items[] = ClientReportItem::toEnvelopeItem($event);
                break;
        }

        if ($envelopeHeader === null) {
            return \sprintf("{}\n%s", implode("\n", array_filter($items)));
        }

        return \sprintf("%s\n%s", JSON::encode($envelopeHeader), implode("\n", array_filter($items)));
    }
}
