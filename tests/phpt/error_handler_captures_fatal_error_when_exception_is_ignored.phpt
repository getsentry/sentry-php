--TEST--
Test that a fatal error converted to an ignored exception by a previous shutdown handler is still captured as a fatal error
--INI--
display_errors=0
--FILE--
<?php

declare(strict_types=1);

namespace Sentry\Tests;

use Sentry\ClientBuilder;
use Sentry\ErrorHandler;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

$vendor = __DIR__;

while (!file_exists($vendor . '/vendor')) {
    $vendor = \dirname($vendor);
}

require $vendor . '/vendor/autoload.php';

error_reporting(\E_ALL & ~\E_DEPRECATED & ~\E_USER_DEPRECATED);

final class SimulatedFrameworkFatalError extends \Error
{
}

// Simulate a framework error handler (such as Symfony's ErrorHandler) registered
// before Sentry initializes: it registers an exception handler and a shutdown
// handler that turns fatal errors into a framework-specific exception and invokes
// the active exception handler.
set_exception_handler(static function (\Throwable $exception): void {
    echo 'Previous exception handler called' . \PHP_EOL;
});

register_shutdown_function(static function (): void {
    $error = error_get_last();

    if ($error === null || ($error['type'] & (\E_ERROR | \E_PARSE | \E_CORE_ERROR | \E_COMPILE_ERROR)) === 0) {
        return;
    }

    $exceptionHandler = set_exception_handler(null);
    restore_exception_handler();

    if ($exceptionHandler !== null) {
        $exceptionHandler(new SimulatedFrameworkFatalError($error['message']));
    }
});

$transport = new class implements TransportInterface {
    public function send(Event $event): Result
    {
        $exceptions = $event->getExceptions();
        $type = $exceptions !== [] ? $exceptions[0]->getType() : 'unknown';

        echo 'Transport called: ' . $type . \PHP_EOL;

        return new Result(ResultStatus::success(), $event);
    }

    public function close(?int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }
};

$client = ClientBuilder::create([
    'dsn' => 'http://public@example.com/sentry/1',
    'ignore_exceptions' => [SimulatedFrameworkFatalError::class],
])
    ->setTransport($transport)
    ->getClient();

SentrySdk::init($client);

$errorHandler = ErrorHandler::registerOnceFatalErrorHandler();
$errorHandler->addFatalErrorHandlerListener(static function (): void {
    echo 'Fatal error listener called' . \PHP_EOL;
});

$errorHandler = ErrorHandler::registerOnceExceptionHandler();
$errorHandler->addExceptionHandlerListener(static function (): void {
    echo 'Exception listener called' . \PHP_EOL;
});

final class TestClass implements \JsonSerializable
{
}
?>
--EXPECT--
Exception listener called
Previous exception handler called
Transport called: Sentry\Exception\FatalErrorException
Fatal error listener called
