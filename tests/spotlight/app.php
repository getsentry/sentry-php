<?php

/**
 * Test app for the Spotlight job in .github/workflows/ci.yml.
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

$rate = (float) getenv('TEST_SAMPLE_RATE');
$options = ['sample_rate' => $rate, 'traces_sample_rate' => $rate];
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
    Sentry\captureException(new RuntimeException("test-error $round"));
    Sentry\logger()->info('test-log');
    Sentry\metrics()->count('test-metric', 1);
    $transaction->finish();
    Sentry\flush();
}
