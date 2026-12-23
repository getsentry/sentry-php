<?php

/**
 * Test app for the Spotlight job in .github/workflows/ci.yml.
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

$rate = getenv('TEST_SAMPLE_RATE');
$options = $rate === false ? [] : ['sample_rate' => (float) $rate, 'traces_sample_rate' => (float) $rate];
$spotlight = getenv('TEST_SPOTLIGHT');

if ($spotlight !== false) {
    $options['spotlight'] = ['true' => true, 'false' => false][$spotlight] ?? $spotlight;
}

Sentry\init($options);

for ($round = 0; $round < (int) getenv('TEST_ROUNDS'); ++$round) {
    if ($round > 0) {
        sleep(1);
    }

    $transaction = Sentry\startTransaction(Sentry\Tracing\TransactionContext::make()->setName('test-span'));
    Sentry\SentrySdk::getIsolationScope()->setSpan($transaction);
    Sentry\captureException(new RuntimeException("test-error $round"));
    Sentry\logger()->info('test-log');
    Sentry\metrics()->count('test-metric', 1);
    $headers = ['sentry-trace: ' . Sentry\getTraceparent(), 'baggage: ' . Sentry\getBaggage()];
    file_get_contents(getenv('TEST_REQUEST_URL'), false, stream_context_create(['http' => ['header' => $headers]]));
    $transaction->finish();
    Sentry\flush();
}
