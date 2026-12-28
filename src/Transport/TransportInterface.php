<?php

declare(strict_types=1);

namespace Sentry\Transport;

use Sentry\Event;

/**
 * Contract for transports responsible for delivering captured events.
 *
 * A custom transport can be configured through the `transport` option or
 * {@see \Sentry\ClientBuilder::setTransport()}.
 */
interface TransportInterface
{
    /**
     * Sends the given event.
     *
     * Implementations should return a result describing the outcome of the
     * operation. Include the event in the result when it was accepted so that
     * callers can retrieve its event ID.
     */
    public function send(Event $event): Result;

    /**
     * Flushes buffered events and releases any resources held by the transport.
     *
     * @param int|null $timeout The maximum number of seconds to wait, or null for no timeout
     */
    public function close(?int $timeout = null): Result;
}
