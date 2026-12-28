<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Sentry\Attributes\Attribute;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;

/**
 * Buffers ended spans per client and trace, since an envelope can only contain
 * the spans of a single trace.
 *
 * @internal
 */
final class SpansAggregator
{
    /**
     * The maximum number of spans in an envelope.
     */
    private const MAX_SPANS_PER_ENVELOPE = 1000;

    /**
     * @var array<string, array{client: ClientInterface, segment: StreamedSpan, attributes: array<string, Attribute>, spans: StreamedSpan[]}>
     */
    private $buffers = [];

    /**
     * Adds an ended span. The spans of its trace are sent when the span is a
     * segment or when the `span_flush_threshold` option is reached.
     */
    public function add(StreamedSpan $span, ClientInterface $client, ?IsolationScope $isolationScope = null): void
    {
        $segment = $span->getSegment();

        // Work on a copy, so that changes made after the span ended are not sent
        $span = clone $span;
        $this->applySegmentAttributes($span);
        // The user can be resolved by a callback that adds spans itself, so this must happen before the buffer is used
        $this->applyUserAttributes($span, $isolationScope);

        $key = spl_object_id($client) . ':' . (string) $span->getTraceId();

        if (!isset($this->buffers[$key])) {
            $this->buffers[$key] = [
                'client' => $client,
                'segment' => $segment,
                'attributes' => $this->getClientAttributes($client),
                'spans' => [],
            ];
        }

        $this->buffers[$key]['spans'][] = $span;
        $this->setMissingAttributes($span, $this->buffers[$key]['attributes']);

        if ($span->isSegment() || \count($this->buffers[$key]['spans']) >= $client->getOptions()->getSpanFlushThreshold()) {
            $buffer = $this->buffers[$key];
            unset($this->buffers[$key]);

            $this->capture($buffer['spans'], $buffer['segment'], $client, $isolationScope);
        }
    }

    public function flush(?IsolationScope $isolationScope = null): void
    {
        $buffers = $this->buffers;
        $this->buffers = [];

        foreach ($buffers as $buffer) {
            $this->capture($buffer['spans'], $buffer['segment'], $buffer['client'], $isolationScope);
        }
    }

    /**
     * Gets the attributes that are the same for all spans of a client. They are
     * created once per buffer, because creating them for every span is slow.
     *
     * @return array<string, Attribute>
     */
    private function getClientAttributes(ClientInterface $client): array
    {
        $options = $client->getOptions();
        $attributes = [
            'sentry.platform' => 'php',
            'sentry.release' => $options->getRelease(),
            'sentry.environment' => $options->getEnvironment() ?? Event::DEFAULT_ENVIRONMENT,
            'server.address' => $options->getServerName(),
        ];

        if ($client instanceof Client) {
            $attributes['sentry.sdk.name'] = $client->getSdkIdentifier();
            $attributes['sentry.sdk.version'] = $client->getSdkVersion();
        }

        $attributes = array_filter($attributes, static function (?string $value): bool {
            return $value !== null && $value !== '';
        });

        return array_map([Attribute::class, 'fromValue'], $attributes);
    }

    private function applySegmentAttributes(StreamedSpan $span): void
    {
        $segment = $span->getSegment();

        // The name of the segment can change until the span ends, so it is not set when the span starts
        $span->setAttribute('sentry.segment.id', (string) $segment->getSpanId());
        $span->setAttribute('sentry.segment.name', $segment->getName());

        if ($span->isSegment()) {
            $this->setMissingAttributes($span, ['sentry.segment.name.source' => (string) TransactionSource::custom()]);
        }
    }

    private function applyUserAttributes(StreamedSpan $span, ?IsolationScope $isolationScope): void
    {
        $user = SentrySdk::getGlobalScope()->getMergedUser($isolationScope ?? SentrySdk::getIsolationScope());

        if ($user !== null) {
            $this->setMissingAttributes($span, [
                'user.id' => (string) $user->getId(),
                'user.email' => $user->getEmail(),
                'user.name' => $user->getUsername(),
                'user.ip_address' => $user->getIpAddress(),
            ]);
        }
    }

    /**
     * Sets the attributes that were not set explicitly. Empty attributes must
     * not be sent, so they are ignored.
     *
     * @param array<string, Attribute|string|null> $attributes
     */
    private function setMissingAttributes(StreamedSpan $span, array $attributes): void
    {
        $spanAttributes = $span->getAttributes();

        foreach ($attributes as $key => $value) {
            if ($value !== null && $value !== '' && $spanAttributes->get($key) === null) {
                $spanAttributes->set($key, $value);
            }
        }
    }

    /**
     * @param StreamedSpan[] $spans
     */
    private function capture(array $spans, StreamedSpan $segment, ClientInterface $client, ?IsolationScope $isolationScope = null): void
    {
        $dynamicSamplingContext = $segment->getDynamicSamplingContext($client->getOptions());

        foreach (array_chunk($spans, self::MAX_SPANS_PER_ENVELOPE) as $chunk) {
            $event = Event::createSpans()->setStreamedSpans($chunk);

            if ($dynamicSamplingContext !== null) {
                $event->setSdkMetadata('dynamic_sampling_context', $dynamicSamplingContext);
            }

            $client->captureEvent($event, null, $isolationScope);
        }
    }
}
