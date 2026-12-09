# Sentry PHP SDK: setup checklist

This is Sentry's official setup guidance, shipped in the `sentry/sentry` package and maintained by Sentry with the SDK. It matches the agent setup guide at https://docs.sentry.io/ai/agent-setup/get-started.md.

If the app uses Laravel or Symfony, use `sentry/sentry-laravel` or `sentry/sentry-symfony` and not this package directly.

## Required

- **Errors.** This is Sentry's core product. Set it up unless the user asked you not to. It needs a DSN: if the user hasn't given you one and you can't get one yourself, ask for it. Read it from an environment variable (`SENTRY_DSN`) and don't commit it. Before you finish, send a test error and check that it arrives.

## Recommended

Turn these on unless the user asked you not to. Sentry links errors, traces and logs, so an error shows the request that caused it and the logs around it. Traces and logs count against the project's quota, and logs can hold user data, so tell the user what you turned on.

- **Tracing.** Shows which request caused an error and where the time went. Set `traces_sample_rate` by environment: `1.0` locally, so you can see a trace when you verify, and a low rate in production (`0.1` is a common start) unless the project already has one. Don't default it to `0`: a rate of `0` sends no traces at all. This package doesn't start a transaction by itself, so also start one for each request, as in the example below.
- **Logs.** There is no option to turn on: logs reach Sentry when something sends them. If the app logs with Monolog, push a `Sentry\Monolog\LogsHandler` onto its logger. If the app logs a lot, or its info logs can hold user data, send only warnings and errors with `new LogsHandler(LogLevel::warn())`. Without Monolog, call `\Sentry\logger()->info(...)` directly. Logs are sent in batches, so call `\Sentry\logger()->flush()` at the end of the request or script. To change or drop a log before it is sent, set `before_send_log` in `\Sentry\init`: it gets each log and returns it, or `null` to drop it. The app's logs then show up next to the errors they belong to.
- **Environment and release.** Set `environment` so production issues are separate from local ones. The SDK reads the release from `SENTRY_RELEASE` and doesn't read it from git, so set that variable at deploy time or pass the app's version as `release`, so you can see which deploy caused an issue.

To tell production from local runs, use a check the app already has, such as its debug flag or its environment setting. Don't add a new variable that nothing sets.

```php
use Sentry\Logs\LogLevel;
use Sentry\Monolog\LogsHandler;
use Sentry\SentrySdk;
use Sentry\Tracing\TransactionContext;

$isProduction = $config['env'] === 'production';

\Sentry\init([
    'dsn' => getenv('SENTRY_DSN') ?: null,
    'environment' => $isProduction ? 'production' : 'development',
    'traces_sample_rate' => $isProduction ? 0.1 : 1.0,
]);

$logger->pushHandler(new LogsHandler(LogLevel::info()));

$transaction = \Sentry\startTransaction(
    TransactionContext::make()->setName($_SERVER['REQUEST_METHOD'] . ' ' . $route)->setOp('http.server')
);
SentrySdk::getCurrentHub()->setSpan($transaction);

// ... handle the request ...

$transaction->finish();
\Sentry\logger()->flush();
```

Sentry scrubs common sensitive fields, such as passwords and tokens, on the server. That applies to logs too.

## Situational

Do the Required and Recommended items first. Then look at the ones below. Set them up only when the project matches.

- **Crons**, if the app has scheduled jobs. Sentry alerts when a job fails or doesn't run. Wrap the job in `\Sentry\withMonitor('job-slug', function () { ... }, new \Sentry\MonitorConfig(\Sentry\MonitorSchedule::crontab('0 * * * *')))`, with the job's own schedule.
- **Profiling**, if the user cares about the performance of specific code paths and the Excimer extension is installed. Set `profiles_sample_rate`.
- **Metrics**, if the user wants to track counts or values over time (signups, queue depth). Call `\Sentry\traceMetrics()->count(...)`, `gauge(...)` or `distribution(...)` where they happen, and `\Sentry\traceMetrics()->flush()` at the end of the request or script.

## Before you finish

Tell the user what you set up, the trace sample rate you chose for each environment, which logs you send, and which situational items you included and why.

Then pass `'agent_setup_complete' => true` to `\Sentry\init`. It tells the SDK the setup has been checked, so it stops pointing coding agents to this file.
