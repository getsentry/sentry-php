<?php

declare(strict_types=1);

namespace Sentry\Tracing;

use Sentry\Attributes\AttributeBag;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\Integration\EnvironmentIntegration;
use Sentry\Integration\RequestIntegration;

/**
 * This class holds the ended spans of one client and trace until they are sent.
 *
 * @internal
 */
final class SpanBuffer implements \Countable
{
    /**
     * Approximate JSON size of a serialized span without its name and attributes.
     */
    private const BASE_SPAN_SIZE = 240;

    /**
     * Fixed JSON overhead per serialized attribute (`"key":{"type":"...","value":},`).
     */
    private const ATTRIBUTE_OVERHEAD = 30;

    /**
     * @var ClientInterface
     */
    private $client;

    /**
     * @var StreamedSpan The segment that provides the dynamic sampling context
     */
    private $segment;

    /**
     * @var AttributeBag
     */
    private $clientAttributes;

    /**
     * @var StreamedSpan[]
     */
    private $spans = [];

    /**
     * @var int
     */
    private $estimatedSize = 0;

    public function __construct(ClientInterface $client, StreamedSpan $segment)
    {
        $this->client = $client;
        $this->segment = $segment;
        $this->clientAttributes = self::createClientAttributes($client);
    }

    public function getClient(): ClientInterface
    {
        return $this->client;
    }

    public function getSegment(): StreamedSpan
    {
        return $this->segment;
    }

    /**
     * Applies the attributes of the client that were not set explicitly.
     */
    public function applyClientAttributes(StreamedSpan $span): void
    {
        $attributes = $span->getAttributes();
        $attributes->addMissing($this->clientAttributes);

        if (!$span->isSegment()) {
            return;
        }

        $environmentIntegration = $this->client->getIntegration(EnvironmentIntegration::class);

        if ($environmentIntegration !== null) {
            $attributes->addMissing($environmentIntegration->getSegmentAttributes());
        }

        $requestIntegration = $this->client->getIntegration(RequestIntegration::class);

        if ($requestIntegration !== null) {
            $attributes->addMissing($requestIntegration->getSegmentAttributes($this->client->getOptions()));
        }
    }

    public function add(StreamedSpan $span): void
    {
        $this->spans[] = $span;
        $this->estimatedSize += self::estimateSpanSize($span);
    }

    public function count(): int
    {
        return \count($this->spans);
    }

    public function getEstimatedSize(): int
    {
        return $this->estimatedSize;
    }

    /**
     * Returns all spans and removes them, so that they cannot be sent twice.
     *
     * @return StreamedSpan[]
     */
    public function drain(): array
    {
        $spans = $this->spans;
        $this->spans = [];
        $this->estimatedSize = 0;

        return $spans;
    }

    /**
     * Estimates the JSON-serialized byte size of a span without encoding it.
     */
    public static function estimateSpanSize(StreamedSpan $span): int
    {
        $size = self::BASE_SPAN_SIZE + \strlen($span->getName());

        foreach ($span->getAttributes()->all() as $key => $attribute) {
            // Numeric string attribute keys become integers in PHP arrays
            // @mago-expect analysis:redundant-cast
            $size += \strlen((string) $key) + self::ATTRIBUTE_OVERHEAD;
            $value = $attribute->getValue();

            foreach (\is_array($value) ? $value : [$value] as $item) {
                $size += \strlen((string) $item) + 3;
            }
        }

        return $size;
    }

    /**
     * Gets the attributes that are the same for all spans of a client. They are
     * created once per buffer, because creating them for every span is slow.
     */
    private static function createClientAttributes(ClientInterface $client): AttributeBag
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

        $bag = AttributeBag::fromNonEmpty($attributes);
        $environmentIntegration = $client->getIntegration(EnvironmentIntegration::class);

        if ($environmentIntegration !== null) {
            $bag->addMissing($environmentIntegration->getSpanAttributes());
        }

        $requestIntegration = $client->getIntegration(RequestIntegration::class);

        if ($requestIntegration !== null) {
            $bag->addMissing($requestIntegration->getSpanAttributes($options));
        }

        return $bag;
    }
}
