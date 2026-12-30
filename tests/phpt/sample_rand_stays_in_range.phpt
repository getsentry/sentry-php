--TEST--
Test that the sample rand stays in its range when the drawn random number is at one of its limits
--FILE--
<?php

declare(strict_types=1);

namespace Sentry\Util {
    // Takes the place of the global function for the calls made from this namespace
    function random_int(int $min, int $max): int
    {
        return $GLOBALS['drawHighest'] ? $max : $min;
    }
}

namespace Sentry\Tests {
    use Sentry\Tracing\PropagationContext;
    use Sentry\Tracing\TransactionContext;
    use Sentry\Tracing\TransactionMetadata;

    use function Sentry\init;
    use function Sentry\startTransaction;

    $vendor = __DIR__;

    while (!file_exists($vendor . '/vendor')) {
        $vendor = \dirname($vendor);
    }

    require $vendor . '/vendor/autoload.php';

    $sentryTrace = '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8';

    $drawHighest = true;

    // [0, 1)
    var_dump((new TransactionMetadata())->getSampleRand());
    var_dump(PropagationContext::fromDefaults()->getSampleRand());
    var_dump(PropagationContext::fromHeaders($sentryTrace . '-1', '')->getSampleRand());
    // [0, rate)
    var_dump(PropagationContext::fromHeaders($sentryTrace . '-1', 'sentry-sample_rate=0.4')->getSampleRand());
    // [rate, 1)
    var_dump(PropagationContext::fromHeaders($sentryTrace . '-0', 'sentry-sample_rate=0.4')->getSampleRand());

    init(['traces_sample_rate' => 1.0]);
    var_dump(startTransaction(new TransactionContext())->getSampled());

    $drawHighest = false;

    // 0.0157 * 1e6 is a little less than 15700
    var_dump(PropagationContext::fromHeaders($sentryTrace . '-0', 'sentry-sample_rate=0.0157')->getSampleRand());
}
?>
--EXPECT--
float(0.999999)
float(0.999999)
float(0.999999)
float(0.399999)
float(0.999999)
bool(true)
float(0.0157)
