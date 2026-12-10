# Upgrade 4.x to 5.0

This guide provides details on how to upgrade from SDK version 4.x to 5.0.

<details>
<summary>Upgrading with an AI coding agent? Use this prompt.</summary>

```text
Upgrade this project from version 4 to version 5 of the Sentry PHP SDK (sentry/sentry).

Before you change anything, check composer.json. If the project requires sentry/sentry-laravel or
sentry/sentry-symfony, stop and tell me: those packages decide which version of sentry/sentry is
installed, so they have to be upgraded instead.

Otherwise:

1. Run `composer require "sentry/sentry:^5.0@RC"`.
2. Read vendor/sentry/sentry/UPGRADE-5.0.md completely. It is the source of truth for every breaking
   change. Version 5 is newer than what you know about this SDK, so do not rely on your memory of its
   API. When the guide does not cover something, read the code in vendor/sentry/sentry/src instead of
   guessing.
3. Search the whole project for usages of the SDK, not only the place where \Sentry\init() is called:
   everything from the Sentry\ namespace, the \Sentry\...() helper functions, the options passed to
   init() (they may live in config files or environment-specific overrides), the Monolog handler
   setup, custom integrations, event processors, and classes that implement or extend SDK types.
4. Apply the changes from the guide to every usage you found.
5. Run the static analysis and the tests of the project, if it has them, and fix what the upgrade
   broke.

Some changes do not cause an error, so nothing will point you to them. Check each of these explicitly:

- Removed options and changed option values (such as max_request_body_size 'none' -> 'never', or
  Spotlight URLs with a path no longer having /stream appended) are ignored or behave differently
  without raising an error. Compare every option passed to init() with the guide.
- The send_default_pii option is gone, and the defaults of the data_collection option collect more
  data than before, whichever value send_default_pii had. What gets collected is a privacy decision
  that is mine to make: apply the restrictive configuration from the guide, which is the closest to
  the old behavior, and list what I could enable on top of it. This only applies if the project
  does not set the data_collection option yet. If it already does, send_default_pii was already
  ignored and the existing data_collection configuration keeps applying, so only remove
  send_default_pii.
- The client is never null anymore. Remove the null checks, and tell me where one of them was used
  to detect that the SDK is not initialized.
- Sentry\Metrics\Metrics and \Sentry\metrics() still exist, but they are a different API now. Code
  that calls them still has to be migrated.
- Scope data that is set before startContext() or withContext() is no longer inherited by the
  context. If this project runs long-lived workers (FrankenPHP, RoadRunner, Swoole, queue workers),
  move the data that should apply to every request or job to the global scope.
- Event processors no longer run for check-ins, logs and metrics. If one of them filters or scrubs
  that data, move the logic to before_send_check_in, before_send_log or before_send_metric.
- Sentry\Monolog\LogsHandler and Sentry\Monolog\LogToSentryIssueHandler skip records that contain a
  Throwable in context['exception']. When replacing the removed Sentry\Monolog\Handler, pair them
  with Sentry\Monolog\ExceptionToSentryIssueHandler so logged exceptions are not silently dropped.
- Do not pass SentrySdk::getIsolationScope() into long-lived factories or middleware such as
  GuzzleTracingMiddleware::trace(), as that pins a single scope across requests; omit the argument
  so the active isolation scope is resolved per request.

When you are done, give me a summary of what you changed and a separate list of what I have to
decide or check myself. Include the changes that affect what shows up in Sentry: transactions with
HTTP status codes 301, 305-399, or 401-404 are no longer sent, error events can get a different
transaction name, and logs carry a span_id instead of the sentry.trace.parent_span_id attribute.
```

</details>

## Breaking Changes

### Deprecated Monolog Handler Removed

The deprecated `Sentry\Monolog\Handler` class has been removed.

Use `Sentry\Monolog\LogsHandler` to capture Monolog records as Sentry logs. Because `LogsHandler` intentionally skips records containing a `\Throwable` in `context['exception']`, pair it with `Sentry\Monolog\ExceptionToSentryIssueHandler` if you also want logged exceptions captured as Sentry issues:

```php
\Sentry\init([
    'dsn' => '__YOUR_DSN__',
]);

$logger->pushHandler(new \Sentry\Monolog\LogsHandler());
$logger->pushHandler(new \Sentry\Monolog\ExceptionToSentryIssueHandler());
```

To continue sending Monolog log messages to Sentry issues instead of Sentry logs, use `Sentry\Monolog\LogToSentryIssueHandler` alongside `Sentry\Monolog\ExceptionToSentryIssueHandler` (like `LogsHandler`, `LogToSentryIssueHandler` skips records with a `\Throwable` in `context['exception']`).

### Monolog Handlers No Longer Accept A Hub

The constructors of `Sentry\Monolog\BreadcrumbHandler`, `Sentry\Monolog\LogToSentryIssueHandler` and `Sentry\Monolog\ExceptionToSentryIssueHandler` no longer take a `HubInterface` as their first argument. The remaining arguments moved up by one position:

```php
// Before (4.x)
$logger->pushHandler(new \Sentry\Monolog\BreadcrumbHandler(\Sentry\SentrySdk::getCurrentHub()));
$logger->pushHandler(new \Sentry\Monolog\LogToSentryIssueHandler(\Sentry\SentrySdk::getCurrentHub(), \Monolog\Level::Error));

// After (5.0)
$logger->pushHandler(new \Sentry\Monolog\BreadcrumbHandler());
$logger->pushHandler(new \Sentry\Monolog\LogToSentryIssueHandler(\Monolog\Level::Error));
```

### Minimum Monolog Version Raised To 1.11

Using the Monolog handlers (including `Sentry\Monolog\LogsHandler`, which now extends `Monolog\Handler\AbstractProcessingHandler`) requires `monolog/monolog` `^1.11|^2.0|^3.0` instead of `^1.6|^2.0|^3.0`.

### Hub APIs Removed

The Hub API has been removed. This includes:

- **Removed classes and interfaces:**
  - `Sentry\State\Hub`
  - `Sentry\State\HubAdapter`
  - `Sentry\State\HubInterface`

- **Removed methods:**
  - `SentrySdk::getCurrentHub()`
  - `SentrySdk::setCurrentHub()`

The SDK now exposes runtime state directly through `SentrySdk`, global helpers, and `Scope`:

```php
// Before (4.x)
\Sentry\SentrySdk::getCurrentHub()->configureScope(static function (\Sentry\State\Scope $scope): void {
    $scope->setTag('feature', 'checkout');
});

// After (5.0)
\Sentry\configureIsolationScope(static function (\Sentry\State\IsolationScope $scope): void {
    $scope->setTag('feature', 'checkout');
});
```

Use `SentrySdk::getClient()` or `\Sentry\getClient()` for the active client, `SentrySdk::getGlobalScope()` or `\Sentry\getGlobalScope()` for process-global data, and `SentrySdk::getIsolationScope()` or `\Sentry\getIsolationScope()` for the current runtime isolation scope. Use the capture helpers such as `captureMessage()`, `captureException()`, and `captureEvent()` to send events.

Use `configureIsolationScope()` to mutate the current isolation scope, `withIsolationScope()` to run code with a temporary forked scope, and `startTransaction()` to start manual tracing instrumentation.

`SentrySdk::init()` no longer returns a Hub instance. It now returns `void`, resets the active runtime context, and binds the provided client (or a `NoOpClient` when omitted) to the global scope. Other data on `GlobalScope` (such as tags or event processors) is preserved across `init()` calls; call `SentrySdk::getGlobalScope()->clear()` in tests if you need a clean global scope.

The other Hub methods have the following replacements:

- **`getClient()`** - Use `SentrySdk::getClient()` instead. It never returns `null`, a `Sentry\NoOpClient` with the default options is returned when the SDK has not been initialized, so the client no longer has to be checked before it is used
  ```php
  // Before (4.x)
  $client = \Sentry\SentrySdk::getCurrentHub()->getClient();

  if ($client !== null && $client->getOptions()->getRelease() !== null) {
      header('X-Release: ' . $client->getOptions()->getRelease());
  }

  // After (5.0)
  $release = \Sentry\SentrySdk::getClient()->getOptions()->getRelease();

  if ($release !== null) {
      header('X-Release: ' . $release);
  }
  ```

- **`bindClient()`** - Use `SentrySdk::getGlobalScope()->setClient()` instead

- **`getIntegration()`** - Use `SentrySdk::getClient()->getIntegration()` instead

- **`getLastEventId()`** - Use `SentrySdk::getLastEventId()` or `\Sentry\getLastEventId()` instead. It now only tracks error and message events (`EventType::event()`) and is no longer overwritten by transactions, check-ins, other event types, or dropped events

- **`pushScope()`** and **`popScope()`** - Use `SentrySdk::pushIsolationScope()` / `\Sentry\pushIsolationScope()` and `SentrySdk::popIsolationScope()` / `\Sentry\popIsolationScope()` instead

- **`getSpan()`**, **`setSpan()`** and **`getTransaction()`** - Use the methods of the same name on `SentrySdk::getIsolationScope()` instead

The following APIs took a Hub and changed their signature:

- `startContext()` and `SentrySdk::startContext()` - Accept an `IsolationScope` instead of a `HubInterface`
- `getTraceparent()`, `getBaggage()`, `PropagationContext::toBaggage()` and `GuzzleTracingMiddleware::trace()` - Accept an optional `IsolationScope` instead of a `HubInterface` (omit the argument in `GuzzleTracingMiddleware::trace()` so the active isolation scope is resolved per request instead of pinning a single scope)
- `DynamicSamplingContext::fromTransaction()` - Takes a `ClientInterface` instead of a `HubInterface`
- `AbstractErrorListenerIntegration::captureException()` - No longer takes a `HubInterface`, only the exception

### Scope Split Into Global And Isolation Scope

`Sentry\State\Scope` is now an abstract class and can no longer be instantiated. Its data is held by two scopes instead:

- `Sentry\State\GlobalScope` - Holds data for the whole process and is applied to every event. Use `SentrySdk::getGlobalScope()` or `\Sentry\getGlobalScope()` to access it
- `Sentry\State\IsolationScope` - Holds data for the current runtime context, for example a single request. Use `SentrySdk::getIsolationScope()`, `\Sentry\getIsolationScope()` or `\Sentry\configureIsolationScope()` to access it

The following changed along with it:

- **`new Scope()`** - Use `new IsolationScope()` instead

- **`configureScope()`** - Renamed to `configureIsolationScope()` to make clear that it operates on the isolation scope

- **Scope type declarations** - `configureIsolationScope()`, `withIsolationScope()` and `trace()` pass an `IsolationScope` to their callback. The methods that modify a scope, such as `setTag()` or `setUser()`, are no longer declared on `Scope`, declare the `IsolationScope` type instead

- **`Scope::addGlobalEventProcessor()`** - Add the event processor to the global scope instead
  ```php
  // Before (4.x)
  \Sentry\State\Scope::addGlobalEventProcessor($eventProcessor);

  // After (5.0)
  \Sentry\SentrySdk::getGlobalScope()->addEventProcessor($eventProcessor);
  ```

- **`Scope::applyToEvent()`** - Has been removed, the client applies the global and the isolation scope to the events it captures

- **Breadcrumbs** - `addBreadcrumb()`, `clearBreadcrumbs()` and `getBreadcrumbs()` are only available on `IsolationScope`, not `GlobalScope`. `IsolationScope::addBreadcrumb()` now applies the client's `before_breadcrumb` callback and `max_breadcrumbs` option

- **`DynamicSamplingContext::fromOptions()`** - Takes an `IsolationScope` instead of a `Scope`

- **`ClientInterface`** - `captureMessage()`, `captureException()`, `captureLastError()` and `captureEvent()` take an `IsolationScope` instead of a `Scope`. Passing `null` or omitting `$scope` now applies the current isolation scope (merged with the global scope) instead of skipping scopes and event processors. Custom implementations of the interface have to change their method signatures accordingly

- **Event processors** - They are only called for error events and transactions, no longer for check-ins, logs and metrics

- **Runtime contexts** - A context started with `startContext()` or `withContext()` starts with an empty isolation scope and no longer inherits the data that was set with `configureScope()` before the context was started. Set data that applies to every context on the global scope instead
  ```php
  // Before (4.x)
  \Sentry\configureScope(static function (\Sentry\State\Scope $scope): void {
      $scope->setTag('worker', 'queue-1');
  });

  // After (5.0)
  \Sentry\getGlobalScope()->setTag('worker', 'queue-1');
  ```

### Metrics API Removed

The old Metrics API has been removed as it is no longer supported. The trace metrics API takes over its class and function names:

- **Renamed classes:**
  - `Sentry\Metrics\TraceMetrics` - Renamed to `Sentry\Metrics\Metrics`
    ```php
    // Before (4.x)
    \Sentry\Metrics\TraceMetrics::getInstance()->flush();

    // After (5.0)
    \Sentry\Metrics\Metrics::getInstance()->flush();
    ```

- **Removed classes:**
  - `Sentry\Metrics\Metrics` - The old class with the `increment()`, `distribution()`, `gauge()`, `set()` and `timing()` methods. The class of the same name in 5.0 is the former `TraceMetrics` and sends the metrics it records, use its `count()`, `distribution()` and `gauge()` methods instead
  - `Sentry\Metrics\MetricsUnit`

- **Removed methods:**
  - `Event::getMetricsSummary()` and `Event::setMetricsSummary()`
  - `Span::getMetricsSummary()` and `Span::setMetricsSummary()`

- **Changed functions:**
  - `metrics()` - Returns the new `Sentry\Metrics\Metrics` class instead of the removed one

- **Removed functions:**
  - `traceMetrics()` and `trace_metrics()` - Use `metrics()` instead
    ```php
    // Before (4.x)
    \Sentry\traceMetrics()->count('checkout.failed', 1);

    // After (5.0)
    \Sentry\metrics()->count('checkout.failed', 1);
    ```

- **Removed options:**
  - `attach_metric_code_locations` - No longer available in Options
  - `before_send_metrics` callback - No longer available in Options

### Deprecated Options Removed

The following deprecated options have been removed from the `Options` class. A removed option that is still passed to `init()` does not raise an error, it is ignored and only reported to the configured `logger` as a debug message:

- **`enable_tracing`** - Use `traces_sample_rate` or `traces_sampler` instead
  ```php
  // Before (4.x)
  $options->setEnableTracing(true);

  // After (5.0)
  $options->setTracesSampleRate(1.0);
  ```

- **`spotlight_url`** - Use the `spotlight` option instead
  ```php
  // Before (4.x)
  $options->setSpotlightUrl('http://localhost:8969');

  // After (5.0)
  $options->enableSpotlight('http://localhost:8969');
  // or just enable with default URL
  $options->enableSpotlight(true);
  ```

- **`strict_trace_propagation`** - Use the `strict_trace_continuation` option instead
  ```php
  // Before (4.x)
  $options->enableStrictTracePropagation(true);

  // After (5.0)
  $options->enableStrictTraceContinuation(true);
  ```

- **`enable_logs`** and **`enable_metrics`** - Logs and metrics are always captured when their APIs or integrations are used, so both options and their `Options` getters and setters have been removed. To stop sending them, return `null` from the `before_send_log` or `before_send_metric` callback
  ```php
  // Before (4.x)
  \Sentry\init([
      'enable_logs' => true,
      'enable_metrics' => false,
  ]);

  // After (5.0)
  \Sentry\init([
      'before_send_metric' => static function (\Sentry\Metrics\Types\Metric $metric): ?\Sentry\Metrics\Types\Metric {
          return null;
      },
  ]);
  ```

### User Segment Removed

The `segment` property has been removed from the `UserDataBag` class:

```php
// Before (4.x)
$user = new UserDataBag(
    id: '123',
    email: 'user@example.com',
    segment: 'premium' // This parameter is removed
);

// After (5.0)
// Use custom tags or context instead
$user = new UserDataBag(
    id: '123',
    email: 'user@example.com'
);
$scope->setTag('user_segment', 'premium');
// or
$scope->setContext('user', ['segment' => 'premium']);
```

`UserDataBag::getSegment()` and `UserDataBag::setSegment()` have been removed as well. A `segment` key passed to `UserDataBag::createFromArray()` or to `setUser()` is stored as user metadata instead.

### Logger Configured Exclusively Through `Options`

`ClientBuilder::setLogger()` and `ClientBuilder::getLogger()` have been removed, and the `$logger` constructor parameter has been removed from `Sentry\Client` and `Sentry\Transport\HttpTransport`. Configure the SDK's PSR-3 logger through the `logger` option on `Sentry\Options` instead so that every part of the SDK uses the same logger:

```php
// Before (4.x)
$clientBuilder = \Sentry\ClientBuilder::create(['dsn' => '__YOUR_DSN__']);
$clientBuilder->setLogger($logger);
$client = $clientBuilder->getClient();

// After (5.0)
$clientBuilder = \Sentry\ClientBuilder::create([
    'dsn' => '__YOUR_DSN__',
    'logger' => $logger,
]);
$client = $clientBuilder->getClient();
```

### Deprecated Methods Removed

The following deprecated methods have been removed:

- **`Span::toW3CTraceparent()`** - Use `Span::toTraceparent()` instead
  ```php
  // Before (4.x)
  $traceparent = $span->toW3CTraceparent();

  // After (5.0)
  $traceparent = $span->toTraceparent();
  ```

- **`PropagationContext::toW3CTraceparent()`** - Use `PropagationContext::toTraceparent()` instead

- **`SpanStatus::resourceExchausted()`** (typo) - Use `SpanStatus::resourceExhausted()` instead
  - Note: This was a typo fix where the misspelled method `resourceExchausted` was removed

- **`getW3CTraceparent()`** function - Use `getTraceparent()` instead
  ```php
  // Before (4.x)
  $traceparent = \Sentry\getW3CTraceparent();

  // After (5.0)
  $traceparent = \Sentry\getTraceparent();
  ```

- **`withScope()`** function - Use `withIsolationScope()` instead
  ```php
  // Before (4.x)
  \Sentry\withScope(static function (\Sentry\State\Scope $scope): void {
      $scope->setTag('feature', 'checkout');
  });

  // After (5.0)
  \Sentry\withIsolationScope(static function (\Sentry\State\IsolationScope $scope): void {
      $scope->setTag('feature', 'checkout');
  });
  ```

- **`Unit::none()`** and **`Unit::custom()`** - Use one of the supported units, or omit the unit

- **`Frame::ANONYMOUS_CLASS_PREFIX`** constant - It has been removed without a replacement

- **`HttpCookieCollector::collectPsr7Request()`** and **`HttpCookieCollector::collectPsr7Response()`** - Use `HttpSpanDataCollector::collectCookieHeaders()` with the `Cookie` or `Set-Cookie` headers instead

- **`HttpCookieCollector::collectGroupedPairs()`** - Use `HttpSpanDataCollector::collectCookiePairs()` instead

- **`HttpCookieParser::parseCookieHeaders()`** and **`HttpCookieParser::parseSetCookieHeaders()`** - Use `HttpCookieParser::splitCookieHeaders()` and `HttpCookieParser::splitSetCookieHeaders()` instead

### Request Body Size Option Value Changed

The `max_request_body_size` option value `'none'` has been renamed to `'never'` for consistency:

```php
// Before (4.x)
$options->setMaxRequestBodySize('none');

// After (5.0)
$options->setMaxRequestBodySize('never');
```

The allowed values for this option are now: `'never'`, `'small'`, `'medium'`, `'always'`.

### `max_value_length` Defaults To `null`

The `max_value_length` option now defaults to `null` instead of `1024`, so serialized string values are no longer truncated by default. `Options::getMaxValueLength()` returns `?int` instead of `int`, and `Options::setMaxValueLength()` accepts `?int` (only positive integers or `null` are allowed).

To restore the 4.x truncation limit, configure the option explicitly:

```php
\Sentry\init([
    'dsn' => '__YOUR_DSN__',
    'max_value_length' => 1024,
]);
```

### `send_default_pii` Replaced By `data_collection`

The `send_default_pii` option and the legacy data collection mode it controlled have been removed, including `Options::shouldSendDefaultPii()` and `Options::setSendDefaultPii()`. The `data_collection` option now always decides which data the SDK collects automatically, and `Options::getDataCollection()` no longer returns `null`.

The `data_collection` defaults collect more data than `send_default_pii` did, with either value:

- The IP address of the user is collected from incoming requests.
- Cookies, HTTP headers, URL query parameters and function arguments in stack frames are collected, and values whose name matches the built-in list of sensitive terms are replaced with `[Filtered]`.
- HTTP headers, cookies and bodies of incoming and outgoing requests and responses are attached to spans, and the full URL of outgoing requests is collected.
- Database query data, queue data and generative AI inputs and outputs are collected by the integrations that support them.

To restrict the collection to roughly what `send_default_pii => false` collected before, opt out of these categories:

```php
\Sentry\init([
    'dsn' => '__YOUR_DSN__',
    'data_collection' => [
        'user_info' => false,
        'cookies' => ['mode' => 'off'],
        'http_bodies' => ['incomingRequest'],
        'gen_ai' => ['inputs' => false, 'outputs' => false],
        'database_query_data' => false,
        'queues' => false,
    ],
]);
```

The following behavior changed along with it:

- **`context_lines`** - The option, `Options::getContextLines()` and `Options::setContextLines()` have been removed. Use `frame_context_lines` of the `data_collection` option instead
  ```php
  // Before (4.x)
  \Sentry\init([
      'context_lines' => 3,
  ]);

  // After (5.0)
  \Sentry\init([
      'data_collection' => ['frame_context_lines' => 3],
  ]);
  ```

- **Request bodies** - Values in request bodies are filtered like other collected data, bodies that cannot be parsed are sent as `[Filtered]`, and uploaded files are no longer added to the request data. The `max_request_body_size` value `'always'` now collects bodies up to 100,000 bytes instead of bodies of any size

- **`RequestIntegration`** - The `pii_sanitize_headers` option and the default list of sanitized headers have been removed, the constructor only accepts the request fetcher. The `data_collection` option decides which header values are filtered: the `X-Forwarded-For` and `X-Real-IP` headers are no longer filtered by default, and the `Cookie` and `Set-Cookie` headers are no longer part of the collected headers. To filter additional headers, add terms to the deny list of the request headers, a header is filtered if its name contains one of the terms
  ```php
  // Before (4.x)
  \Sentry\init([
      'integrations' => [
          new \Sentry\Integration\RequestIntegration(null, ['pii_sanitize_headers' => ['x-tenant-id']]),
      ],
  ]);

  // After (5.0)
  \Sentry\init([
      'data_collection' => [
          'http_headers' => [
              'request' => ['mode' => 'denyList', 'terms' => ['x-tenant-id']],
          ],
      ],
  ]);
  ```

The helpers in the `Sentry\DataCollection` namespace changed as well:

- `DataCollectionPolicy` has been removed. The collectors (`HttpBodyCollector`, `HttpCookieCollector`, `HttpHeaderCollector`, `HttpSpanDataCollector`, `HttpUrlCollector` and `DatabaseDataCollector`) take the `Options` as their first argument instead
- `HttpUrlCollector::collect()`, `HttpCookieCollector::collect()` and `HttpCookieCollector::collectPairs()` no longer take a `HttpMessageType` argument
- `DataCollectionPolicy::MAX_HTTP_BODY_LENGTH` has moved to `HttpBodyCollector::MAX_HTTP_BODY_LENGTH`
- `HttpHeaderCollector::DEFAULT_PII_SANITIZE_HEADERS` has been removed
- `Psr7BodyReader::read()` no longer accepts the `$truncate` argument or a limit of `-1`

### Redirect And Client Error Transactions Are No Longer Sent By Default

The `trace_ignore_status_codes` option now defaults to `[301, [305, 399], [401, 404]]`. Transactions whose `http.response.status_code` data matches `301`, `305`–`399`, or `401`–`404` are discarded instead of being sent to Sentry.

To keep tracing all requests regardless of their status code, set the option to an empty list:

```php
\Sentry\init([
    'dsn' => '__YOUR_DSN__',
    'trace_ignore_status_codes' => [],
]);
```

### Spotlight URL Is Used As Given

The SDK no longer appends `/stream` to a Spotlight URL that has a path. The suffix is only added to a URL without a path, such as `http://localhost:8969`, and a URL with a path, a query string or a fragment is used as it is:

```php
// Sends to http://localhost:8969/stream, as in 4.x
\Sentry\init(['spotlight' => 'http://localhost:8969']);

// Before (4.x): sends to http://localhost:8969/custom/stream
// After (5.0): sends to http://localhost:8969/custom
\Sentry\init(['spotlight' => 'http://localhost:8969/custom']);
```

`Options::getSpotlightUrl()` returns the URL the envelopes are sent to, which includes the `/stream` suffix, for example `http://localhost:8969/stream` for the default URL.

### Logs Changes

- **Span of a log** - The span that was active when a log was recorded is sent as the `span_id` of the log instead of the `sentry.trace.parent_span_id` attribute. `before_send_log` callbacks that read the attribute have to use `Log::getSpanId()` instead, and searches or alerts in Sentry that filter on the attribute have to be changed

- **`Sentry\Monolog\LogsHandler`** - PSR-3 placeholders such as `{user}` are replaced with the matching values of the record context, so the body of the log changes from the template to the interpolated message. The template is sent as the `sentry.message.template` attribute and the values as `sentry.message.parameter.<name>` attributes

### Metrics Changes

- **Span of a metric** - A metric only gets a `span_id` when a span is active or the trace was continued from an incoming request. `Metric::getSpanId()` now returns `?SpanId`, so `before_send_metric` callbacks that call it have to handle `null`. In 4.x it returned a span ID that belonged to no span when no span was active

### Transaction Name Of Error Events

The `TransactionIntegration` sets the `transaction` of an error event to the name of the active transaction. In 4.x it only used the `PATH_INFO` server variable, which is missing for most front controllers behind URL rewriting. Without an active transaction, it uses `PATH_INFO` and falls back to the path of `REQUEST_URI`.

Events that had no `transaction` or the `PATH_INFO` value in 4.x can therefore have a different value in 5.0. To keep control over the value, pass it with the event hint:

```php
\Sentry\captureException($exception, \Sentry\EventHint::fromArray([
    'extra' => ['transaction' => 'GET /checkout'],
]));
```

### Failed `trace()` Callbacks Set A Span Status

When the callback passed to `\Sentry\trace()` throws, the span gets the status `internal_error`, unless a status was already set on it. In 4.x such a span was finished without a status.

### Client Reports Are Sent On Flush

`\Sentry\flush()`, `SentrySdk::flush()` and the end of a runtime context (`endContext()` and `withContext()`) send the pending client reports, when `send_client_reports` is enabled. Code that sent them with `ClientReportAggregator::getInstance()->flush()` right before one of these calls no longer has to do so.

### Duplicate Exceptions Are Discarded By Default

`Sentry\Integration\DedupeIntegration` is now enabled as a default integration. Capturing the same `\Throwable` instance more than once within the same runtime context discards subsequent captures instead of sending duplicate error events.

If you rely on capturing the same exception object multiple times within the same runtime context, remove `DedupeIntegration` through the `integrations` callback:

```php
\Sentry\init([
    'dsn' => '__YOUR_DSN__',
    'integrations' => static function (array $integrations): array {
        return array_values(array_filter($integrations, static function (\Sentry\Integration\IntegrationInterface $integration): bool {
            return !$integration instanceof \Sentry\Integration\DedupeIntegration;
        }));
    },
]);
```

### Dependencies Removed

The SDK no longer requires the `symfony/options-resolver` and `jean85/pretty-package-versions` packages. Packages that were only installed as their dependencies, for example `symfony/deprecation-contracts` or the Symfony PHP polyfills, are no longer installed with the SDK. If your code relies on them, require them in your own `composer.json`.

As the SDK no longer relies on the PHP 8.0 polyfill, the following classes do not implement the `\Stringable` interface on PHP 7.2 to 7.4. They can still be cast to a string, and nothing changes on PHP 8.0 and later:

- `Sentry\CheckInStatus`, `Sentry\Dsn`, `Sentry\EventId`, `Sentry\EventType`, `Sentry\MonitorScheduleUnit`, `Sentry\Severity` and `Sentry\Unit`
- `Sentry\Tracing\SpanId`, `Sentry\Tracing\SpanStatus`, `Sentry\Tracing\TraceId` and `Sentry\Tracing\TransactionSource`
- `Sentry\Transport\ResultStatus`

The `ModulesIntegration` reads the installed packages through `Composer\InstalledVersions` now, which requires Composer 2.
