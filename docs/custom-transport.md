# Custom Transport

The Sentry PHP SDK delivers captured events through a transport implementing
`Sentry\Transport\TransportInterface`. By default, `Sentry\ClientBuilder`
creates `Sentry\Transport\HttpTransport`, which serializes events into Sentry
envelopes, sends them through an HTTP client, and handles rate limiting, client
reports, and Spotlight delivery.

Use a custom transport when you need to change how events leave your
application, for example to send them through a message queue, write them to a
local file, or route them through an existing delivery service.

If you only need to customize the HTTP client used by the default transport,
implement `Sentry\HttpClient\HttpClientInterface` and pass it through the
`http_client` option instead. This keeps envelope serialization, rate limiting,
client reports, and Spotlight handling inside the SDK.

## Implement the transport

A transport must implement two methods:

- `send(Event $event): Result` is called for every event the SDK captures.
  Return a `Sentry\Transport\Result` describing the outcome. Include the event
  in the result when it was accepted so that `Sentry\captureException()` and
  `Sentry\captureMessage()` can return its event ID.
- `close(?int $timeout = null): Result` is called when the application flushes
  or shuts down the client, for example through `Sentry\SentrySdk::flush()`. Use
  it to flush queued events and release resources. The optional `$timeout` is
  the maximum number of seconds to wait, or `null` when no timeout was
  specified.

```php
<?php

declare(strict_types=1);

use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

final class CustomTransport implements TransportInterface
{
    /**
     * @var Event[]
     */
    private $queue = [];

    public function send(Event $event): Result
    {
        // Serialize and deliver the event using your own implementation.
        // Returning the event lets the SDK return the event ID to callers.
        $this->queue[] = $event;

        return new Result(ResultStatus::success(), $event);
    }

    public function close(?int $timeout = null): Result
    {
        // Flush queued events and release resources. Respect the timeout if one
        // is provided.
        $this->queue = [];

        return new Result(ResultStatus::success());
    }
}
```

Use the `Sentry\Transport\ResultStatus` factory methods to report the outcome
of a delivery attempt, such as `success()`, `skipped()`, `failed()`,
`invalid()`, `rateLimit()`, `contentTooLarge()`, or `unknown()`. Return a
result without the event when the event was dropped, for example:

```php
return new Result(ResultStatus::skipped());
```

Exceptions thrown by `send()` are caught by the client and logged. Exceptions
thrown by `close()` are caught and logged by `Sentry\SentrySdk::flush()`.
Prefer returning a failed `Result` for expected delivery failures.

## Configure the transport

Pass an instance of your transport through the `transport` option:

```php
$transport = new CustomTransport();

\Sentry\init([
    'dsn' => '___PUBLIC_DSN___',
    'transport' => $transport,
]);
```

You can also configure it through `Sentry\ClientBuilder`:

```php
$transport = new CustomTransport();

$client = \Sentry\ClientBuilder::create([
    'dsn' => '___PUBLIC_DSN___',
])
    ->setTransport($transport)
    ->getClient();

\Sentry\SentrySdk::init($client);
```

When a custom transport is configured, it replaces the default `HttpTransport`.
The `http_client` option and HTTP transport options such as `http_timeout`,
`http_proxy`, `http_compression`, and `http_ssl_verify_peer` no longer control
how events are sent. If your transport needs the DSN or other client settings,
pass a `Sentry\Options` instance to its constructor.

The `spotlight` option is handled by the default `HttpTransport`. A custom
transport that should also deliver events to Spotlight must implement that
delivery itself.
