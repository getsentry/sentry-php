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
    }

    public function count(): int
    {
        return \count($this->spans);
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

        return $spans;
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
