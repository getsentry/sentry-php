--TEST--
Test that cancellation thrown from an error listener propagates out of handleError
--FILE--
<?php

declare(strict_types=1);

namespace Sentry\Tests;

use Sentry\ErrorHandler;
use Sentry\SentrySdk;

$vendor = __DIR__;

while (!file_exists($vendor . '/vendor')) {
    $vendor = \dirname($vendor);
}

require $vendor . '/vendor/autoload.php';

$cancellation = new \RuntimeException('Request canceled');
$throwCancellation = false;

SentrySdk::setCancellationDetector(static function (\Throwable $exception) use ($cancellation): bool {
    return $exception === $cancellation;
});

set_error_handler(static function (): bool {
    echo 'Previous error handler called' . PHP_EOL;

    return true;
});

$errorHandler = ErrorHandler::registerOnceErrorHandler();
$errorHandler->addErrorHandlerListener(static function () use (&$throwCancellation, $cancellation): void {
    echo 'First listener called' . PHP_EOL;

    if ($throwCancellation) {
        throw $cancellation;
    }

    throw new \RuntimeException('Ordinary listener failure');
});
$errorHandler->addErrorHandlerListener(static function (): void {
    echo 'Second listener called' . PHP_EOL;
});

trigger_error('Ordinary failure warning', E_USER_WARNING);
echo 'Continued after ordinary failure' . PHP_EOL;

$throwCancellation = true;

try {
    trigger_error('Canceled warning', E_USER_WARNING);
    echo 'Continued after cancellation (should not happen)' . PHP_EOL;
} catch (\Throwable $exception) {
    var_dump($exception === $cancellation);
}
?>
--EXPECT--
First listener called
Second listener called
Previous error handler called
Continued after ordinary failure
First listener called
bool(true)
