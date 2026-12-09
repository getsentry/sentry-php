<?php

declare(strict_types=1);

namespace Sentry;

use Sentry\Exception\FatalErrorException;
use Sentry\Exception\SilencedErrorException;

/**
 * This class implements a simple error handler that catches all configured
 * error types and relays them to all configured listeners. Registering this
 * error handler more than once is not supported and will lead to nasty
 * problems. The code is based on the Symfony ErrorHandler component.
 *
 * @phpstan-import-type StacktraceFrame from FrameBuilder
 */
final class ErrorHandler
{
    /**
     * The default amount of bytes of memory to reserve for the fatal error handler.
     *
     * @internal
     */
    public const DEFAULT_RESERVED_MEMORY_SIZE = 16 * 1024; // 16 KiB

    /**
     * The regular expression used to match the message of an out of memory error.
     *
     * Regex inspired by https://github.com/php/php-src/blob/524b13460752fba908f88e3c4428b91fa66c083a/Zend/tests/new_oom.phpt#L15
     */
    private const OOM_MESSAGE_MATCHER = '/^Allowed memory size of (?<memory_limit>\d+) bytes exhausted[^\r\n]* \(tried to allocate \d+ bytes\)/';

    /**
     * The fatal error types that cannot be silenced using the @ operator in PHP 8+.
     */
    private const PHP8_UNSILENCEABLE_FATAL_ERRORS = \E_ERROR | \E_PARSE | \E_CORE_ERROR | \E_COMPILE_ERROR | \E_USER_ERROR | \E_RECOVERABLE_ERROR;

    /**
     * The fatal error levels handled by the shutdown fatal error handler.
     */
    private const FATAL_ERROR_LEVELS = \E_ERROR | \E_PARSE | \E_CORE_ERROR | \E_CORE_WARNING | \E_COMPILE_ERROR | \E_COMPILE_WARNING;

    /**
     * The number of innermost stack frames kept for the backtrace of a fatal
     * error. Together with the outermost ones this mirrors the limit Relay
     * enforces on stack traces.
     */
    private const FATAL_ERROR_BACKTRACE_INNERMOST_FRAMES = 200;

    /**
     * The number of outermost stack frames kept for the backtrace of a fatal error.
     */
    private const FATAL_ERROR_BACKTRACE_OUTERMOST_FRAMES = 50;

    /**
     * @var self|null The current registered handler (this class is a singleton)
     */
    private static $handlerInstance;

    /**
     * @var callable[] List of listeners that will act on each captured error
     *
     * @phpstan-var (callable(\ErrorException): void)[]
     */
    private $errorListeners = [];

    /**
     * @var callable[] List of listeners that will act of each captured fatal error
     *
     * @phpstan-var (callable(FatalErrorException): void)[]
     */
    private $fatalErrorListeners = [];

    /**
     * @var callable[] List of listeners that will act on each captured exception
     *
     * @phpstan-var (callable(\Throwable): void)[]
     */
    private $exceptionListeners = [];

    /**
     * @var \ReflectionProperty A reflection cached instance that points to the
     *                          trace property of the exception objects
     */
    private $exceptionReflection;

    /**
     * @var callable|null The previous error handler, if any
     */
    private $previousErrorHandler;

    /**
     * @var callable|null The previous exception handler, if any
     *
     * @phpstan-var (callable(\Throwable): void)|null
     */
    private $previousExceptionHandler;

    /**
     * @var bool Whether the error handler has been registered
     */
    private $isErrorHandlerRegistered = false;

    /**
     * @var bool Whether the exception handler has been registered
     */
    private $isExceptionHandlerRegistered = false;

    /**
     * @var bool Whether the fatal error handler has been registered
     */
    private $isFatalErrorHandlerRegistered = false;

    /**
     * @var int|null the amount of bytes of memory to increase the memory limit by when we are capturing a out of memory error, set to null to not increase the memory limit
     */
    private $memoryLimitIncreaseOnOutOfMemoryErrorValue = 5 * 1024 * 1024; // 5 MiB

    /**
     * @var Options|null The SDK options
     */
    private $options;

    /**
     * @var bool Whether the memory limit has been increased
     */
    private static $didIncreaseMemoryLimit = false;

    /**
     * @var string|null A portion of pre-allocated memory data that will be reclaimed in case a fatal error occurs to handle it
     */
    private static $reservedMemory;

    /**
     * @var positive-int The amount of memory to reserve for the fatal error handler
     */
    private static $reservedMemorySize = self::DEFAULT_RESERVED_MEMORY_SIZE;

    /**
     * @var bool Whether the fatal error handler should be disabled
     */
    private static $disableFatalErrorHandler = false;

    /**
     * @var array{type: int, message: string, file: string, line: int}|null The fatal error already handled via the exception handler
     */
    private static $handledFatalError;

    /**
     * @var string[] List of error levels and their description
     */
    private const ERROR_LEVELS_DESCRIPTION = [
        \E_DEPRECATED => 'Deprecated',
        \E_USER_DEPRECATED => 'User Deprecated',
        \E_NOTICE => 'Notice',
        \E_USER_NOTICE => 'User Notice',
        // This is \E_STRICT which has been deprecated in PHP 8.4 so we should not reference it directly to prevent deprecation notices
        2048 => 'Runtime Notice',
        \E_WARNING => 'Warning',
        \E_USER_WARNING => 'User Warning',
        \E_COMPILE_WARNING => 'Compile Warning',
        \E_CORE_WARNING => 'Core Warning',
        \E_USER_ERROR => 'User Error',
        \E_RECOVERABLE_ERROR => 'Catchable Fatal Error',
        \E_COMPILE_ERROR => 'Compile Error',
        \E_PARSE => 'Parse Error',
        \E_ERROR => 'Error',
        \E_CORE_ERROR => 'Core Error',
    ];

    /**
     * Constructor.
     *
     * @throws \ReflectionException If hooking into the \Exception class to
     *                              make the `trace` property accessible fails
     */
    private function __construct()
    {
        $this->exceptionReflection = new \ReflectionProperty(\Exception::class, 'trace');
        if (\PHP_VERSION_ID < 80100) {
            $this->exceptionReflection->setAccessible(true);
        }
    }

    /**
     * Registers the error handler once and returns its instance.
     */
    public static function registerOnceErrorHandler(?Options $options = null): self
    {
        if (self::$handlerInstance === null) {
            self::$handlerInstance = new self();
        }

        self::$handlerInstance->options = $options;

        if (self::$handlerInstance->isErrorHandlerRegistered) {
            return self::$handlerInstance;
        }

        $errorHandlerCallback = \Closure::fromCallable([self::$handlerInstance, 'handleError']);

        self::$handlerInstance->isErrorHandlerRegistered = true;
        self::$handlerInstance->previousErrorHandler = set_error_handler($errorHandlerCallback);

        if (self::$handlerInstance->previousErrorHandler === null) {
            restore_error_handler();

            // Specifying the error types caught by the error handler with the
            // first call to the set_error_handler method would cause the PHP
            // bug https://bugs.php.net/63206 if the handler is not the first
            // one in the chain of handlers
            set_error_handler($errorHandlerCallback, \E_ALL);
        }

        return self::$handlerInstance;
    }

    /**
     * Registers the fatal error handler and reserves a certain amount of memory
     * that will be reclaimed to handle the errors (to prevent out of memory
     * issues while handling them) and returns its instance.
     *
     * @param int $reservedMemorySize The amount of memory to reserve for the fatal
     *                                error handler expressed in bytes
     */
    public static function registerOnceFatalErrorHandler(int $reservedMemorySize = self::DEFAULT_RESERVED_MEMORY_SIZE): self
    {
        if ($reservedMemorySize <= 0) {
            throw new \InvalidArgumentException('The $reservedMemorySize argument must be greater than 0.');
        }

        if (self::$handlerInstance === null) {
            self::$handlerInstance = new self();
        }

        if (self::$handlerInstance->isFatalErrorHandlerRegistered) {
            return self::$handlerInstance;
        }

        self::$handlerInstance->isFatalErrorHandlerRegistered = true;
        self::$reservedMemorySize = $reservedMemorySize;
        self::$reservedMemory = str_repeat('x', $reservedMemorySize);

        register_shutdown_function(\Closure::fromCallable([self::$handlerInstance, 'handleFatalError']));

        return self::$handlerInstance;
    }

    /**
     * Registers the exception handler, effectively replacing the current one
     * and returns its instance. The previous one will be saved anyway and
     * called when appropriate.
     */
    public static function registerOnceExceptionHandler(): self
    {
        if (self::$handlerInstance === null) {
            self::$handlerInstance = new self();
        }

        if (self::$handlerInstance->isExceptionHandlerRegistered) {
            return self::$handlerInstance;
        }

        self::$handlerInstance->isExceptionHandlerRegistered = true;
        self::$handlerInstance->previousExceptionHandler = set_exception_handler(\Closure::fromCallable([self::$handlerInstance, 'handleException']));

        return self::$handlerInstance;
    }

    /**
     * Adds a listener to the current error handler that will be called every
     * time an error is captured.
     *
     * @param callable $listener A callable that will act as a listener
     *                           and that must accept a single argument
     *                           of type \ErrorException
     *
     * @phpstan-param callable(\ErrorException): void $listener
     */
    public function addErrorHandlerListener(callable $listener): void
    {
        $this->errorListeners[] = $listener;
    }

    /**
     * Adds a listener to the current error handler that will be called every
     * time a fatal error handler is captured.
     *
     * @param callable $listener A callable that will act as a listener
     *                           and that must accept a single argument
     *                           of type \Sentry\Exception\FatalErrorException
     *
     * @phpstan-param callable(FatalErrorException): void $listener
     */
    public function addFatalErrorHandlerListener(callable $listener): void
    {
        $this->fatalErrorListeners[] = $listener;
    }

    /**
     * Adds a listener to the current error handler that will be called every
     * time an exception is captured.
     *
     * @param callable $listener A callable that will act as a listener
     *                           and that must accept a single argument
     *                           of type \Throwable
     *
     * @phpstan-param callable(\Throwable): void $listener
     */
    public function addExceptionHandlerListener(callable $listener): void
    {
        $this->exceptionListeners[] = $listener;
    }

    /**
     * Sets the amount of memory to increase the memory limit by when we are capturing a out of memory error.
     *
     * @param int|null $valueInBytes the number of bytes to increase the memory limit by, or null to not increase the memory limit
     */
    public function setMemoryLimitIncreaseOnOutOfMemoryErrorInBytes(?int $valueInBytes): void
    {
        if ($valueInBytes !== null && $valueInBytes <= 0) {
            throw new \InvalidArgumentException('The $valueInBytes argument must be greater than 0 or null.');
        }

        $this->memoryLimitIncreaseOnOutOfMemoryErrorValue = $valueInBytes;
    }

    /**
     * @internal
     */
    public static function resetFatalErrorHandlerState(): void
    {
        self::$disableFatalErrorHandler = false;
        self::$handledFatalError = null;
        self::$didIncreaseMemoryLimit = false;

        if (self::$handlerInstance !== null
            && self::$handlerInstance->isFatalErrorHandlerRegistered
            && self::$reservedMemory === null
        ) {
            self::$reservedMemory = str_repeat('x', self::$reservedMemorySize);
        }
    }

    /**
     * Handles errors by capturing them through the client according to the
     * configured bit field.
     *
     * @param int                       $level      The level of the error raised, represented by
     *                                              one of the E_* constants
     * @param string                    $message    The error message
     * @param string                    $file       The filename the error was raised in
     * @param int                       $line       The line number the error was raised at
     * @param array<string, mixed>|null $errcontext The error context (deprecated since PHP 7.2)
     *
     * @return bool If the function returns `false` then the PHP native error
     *              handler will be called
     *
     * @throws \Throwable
     */
    private function handleError(int $level, string $message, string $file, int $line, ?array $errcontext = []): bool
    {
        $isSilencedError = error_reporting() === 0;

        if (\PHP_MAJOR_VERSION >= 8) {
            // Starting from PHP8, when a silenced error occurs the `error_reporting()`
            // function will return a bitmask of fatal errors that are unsilenceable.
            // If by subtracting from this value those errors the result is 0, we can
            // conclude that the error was silenced.
            $isSilencedError = 0 === (error_reporting() & ~self::PHP8_UNSILENCEABLE_FATAL_ERRORS);

            // However, starting from PHP8 some fatal errors are unsilenceable,
            // so we have to check for them to avoid reporting any of them as
            // silenced instead
            if ($level === (self::PHP8_UNSILENCEABLE_FATAL_ERRORS & $level)) {
                $isSilencedError = false;
            }
        }

        if ($this->shouldHandleError($level, $isSilencedError)) {
            if ($isSilencedError) {
                $errorAsException = new SilencedErrorException(self::ERROR_LEVELS_DESCRIPTION[$level] . ': ' . $message, 0, $level, $file, $line);
            } else {
                $errorAsException = new \ErrorException(self::ERROR_LEVELS_DESCRIPTION[$level] . ': ' . $message, 0, $level, $file, $line);
            }

            /** @var list<StacktraceFrame> $trace */
            $trace = $errorAsException->getTrace();
            $backtrace = $this->cleanBacktraceFromErrorHandlerFrames($trace, $errorAsException->getFile(), $errorAsException->getLine());

            $this->exceptionReflection->setValue($errorAsException, $backtrace);

            $this->invokeListeners($this->errorListeners, $errorAsException, true);
        }

        if ($this->previousErrorHandler !== null) {
            return false !== ($this->previousErrorHandler)($level, $message, $file, $line, $errcontext);
        }

        return false;
    }

    private function shouldHandleError(int $level, bool $silenced): bool
    {
        // If we were not given any options, we should handle all errors
        if ($this->options === null) {
            return true;
        }

        if ($silenced) {
            return $this->options->shouldCaptureSilencedErrors();
        }

        return ($this->options->getErrorTypes() & $level) !== 0;
    }

    /**
     * Tries to handle a fatal error if any and relay them to the listeners.
     * It only tries to do this if we still have some reserved memory at
     * disposal. This method is used as callback of a shutdown function.
     */
    private function handleFatalError(): void
    {
        if (self::$disableFatalErrorHandler) {
            return;
        }

        // Free the reserved memory that allows us to potentially handle OOM errors
        self::$reservedMemory = null;

        $error = error_get_last();

        if (!empty($error) && ($error['type'] & self::FATAL_ERROR_LEVELS) !== 0) {
            if (self::isHandledFatalError($error)) {
                return;
            }

            $matches = [];

            // If we did not do so already and we are allowed to increase the memory limit, we do so when we detect an OOM error
            if (self::$didIncreaseMemoryLimit === false
                && $this->memoryLimitIncreaseOnOutOfMemoryErrorValue !== null
                && preg_match(self::OOM_MESSAGE_MATCHER, $error['message'], $matches) === 1
            ) {
                $currentMemoryLimit = (int) $matches['memory_limit'];
                $newMemoryLimit = $currentMemoryLimit + $this->memoryLimitIncreaseOnOutOfMemoryErrorValue;

                // It can happen that the memory limit + increase is still lower than
                // the memory that is currently being used. This produces warnings
                // that may end up in Sentry. To prevent this, we can check the real
                // usage before.
                if ($newMemoryLimit > memory_get_usage(true)) {
                    $this->setMemoryLimitWithoutHandlingWarnings($newMemoryLimit);
                }

                self::$didIncreaseMemoryLimit = true;
            }

            $errorAsException = new FatalErrorException(self::ERROR_LEVELS_DESCRIPTION[$error['type']] . ': ' . $error['message'], 0, $error['type'], $error['file'], $error['line']);

            $this->exceptionReflection->setValue($errorAsException, $this->getFatalErrorBacktrace($error));

            $this->invokeListeners($this->fatalErrorListeners, $errorAsException);
        }
    }

    /**
     * Handles the given exception by passing it to all the listeners,
     * then forwarding it to another handler.
     *
     * @param \Throwable $exception The exception to handle
     *
     * @throws \Throwable
     */
    private function handleException(\Throwable $exception): void
    {
        $lastEventIdBeforeListeners = SentrySdk::getCurrentRuntimeContext()->getLastEventId();

        $this->invokeListeners($this->exceptionListeners, $exception);

        if (!empty($this->exceptionListeners)) {
            $lastError = error_get_last();
            $lastEventId = SentrySdk::getCurrentRuntimeContext()->getLastEventId();

            // The listeners may not capture the exception, for example when it matches
            // the "ignore_exceptions" option, so the fatal error counts as handled only
            // if they captured an event.
            $listenersCapturedEvent = $lastEventId !== null && $lastEventId !== $lastEventIdBeforeListeners;

            if ($listenersCapturedEvent && $lastError !== null && ($lastError['type'] & self::FATAL_ERROR_LEVELS) !== 0) {
                // Another shutdown handler (for example Symfony's ErrorHandler) may
                // have converted the fatal error in error_get_last() into an exception
                // and invoked this exception handler. Record it so handleFatalError()
                // does not capture the same fatal error a second time during shutdown.
                self::$handledFatalError = [
                    'type' => $lastError['type'],
                    'message' => $lastError['message'],
                    'file' => $lastError['file'],
                    'line' => $lastError['line'],
                ];
            }
        }

        $previousExceptionHandlerException = $exception;

        // Unset the previous exception handler to prevent infinite loop in case
        // we need to handle an exception thrown from it
        $previousExceptionHandler = $this->previousExceptionHandler;
        $this->previousExceptionHandler = null;

        try {
            if ($previousExceptionHandler !== null) {
                $previousExceptionHandler($exception);

                return;
            }
        } catch (\Throwable $previousExceptionHandlerException) {
            // This `catch` statement is here to forcefully override the
            // $previousExceptionHandlerException variable with the exception
            // we just caught
        }

        // If the instance of the exception we're handling is the same as the one
        // caught from the previous exception handler then we give it back to the
        // native PHP handler to prevent an infinite loop
        if ($exception === $previousExceptionHandlerException) {
            // Disable the fatal error handler or the error will be reported twice
            self::$disableFatalErrorHandler = true;

            throw $exception;
        }

        $this->handleException($previousExceptionHandlerException);
    }

    /**
     * Set the memory_limit while having no real error handler so that a warning emitted
     * will not get reported.
     */
    private function setMemoryLimitWithoutHandlingWarnings(int $memoryLimit): void
    {
        set_error_handler(static function (): bool {
            return true;
        }, \E_WARNING);

        try {
            ini_set('memory_limit', (string) $memoryLimit);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Cleans and returns the backtrace without the first frames that belong to
     * this error handler.
     *
     * @param array<int, array<string, mixed>> $backtrace The backtrace to clear
     * @param string                           $file      The filename the backtrace was raised in
     * @param int                              $line      The line number the backtrace was raised at
     *
     * @phpstan-param list<StacktraceFrame> $backtrace
     *
     * @return array<int, mixed>
     */
    private function cleanBacktraceFromErrorHandlerFrames(array $backtrace, string $file, int $line): array
    {
        $cleanedBacktrace = $backtrace;
        $index = 0;

        while ($index < \count($backtrace)) {
            if (isset($backtrace[$index]['file'], $backtrace[$index]['line']) && $backtrace[$index]['line'] === $line && $backtrace[$index]['file'] === $file) {
                $cleanedBacktrace = \array_slice($cleanedBacktrace, 1 + $index);

                break;
            }

            ++$index;
        }

        return $cleanedBacktrace;
    }

    /**
     * Returns the backtrace of the given fatal error, truncated to its
     * innermost and outermost frames.
     *
     * @param array<string, mixed> $error The error as returned by {@see error_get_last()}
     *
     * @phpstan-param array{trace?: list<StacktraceFrame>, ...} $error
     *
     * @return array<int, mixed>
     */
    private function getFatalErrorBacktrace(array $error): array
    {
        // PHP 8.5+ provides the backtrace of fatal errors, enabled by default
        $backtrace = $error['trace'] ?? [];
        $count = \count($backtrace);

        // StacktraceBuilder::buildFromBacktrace() builds one frame per entry
        // plus a final one for the outermost location, so the limit applies
        // to the number of entries + 1
        if ($count + 1 <= self::FATAL_ERROR_BACKTRACE_INNERMOST_FRAMES + self::FATAL_ERROR_BACKTRACE_OUTERMOST_FRAMES) {
            return $backtrace;
        }

        // A backtrace entry holds a function and the location it got called
        // from, which lies inside its caller. That is why
        // StacktraceBuilder::buildFromBacktrace() builds each frame from two
        // neighbouring entries: the function of an entry and the location of
        // the entry before it.
        //
        // Just removing the entries in the middle would break that pairing for
        // the first outermost frame. It would get the location of the last
        // innermost entry, which lies inside a function that got removed. Its
        // actual location is held by the last omitted entry, so we move it to
        // the entry at the cut, which is only needed for its function.
        $entryAtCut = $backtrace[self::FATAL_ERROR_BACKTRACE_INNERMOST_FRAMES - 1];
        $lastOmittedEntry = $backtrace[$count - self::FATAL_ERROR_BACKTRACE_OUTERMOST_FRAMES];

        // Not every entry has a location, e.g. if called by an internal function
        unset($entryAtCut['file'], $entryAtCut['line']);

        if (isset($lastOmittedEntry['file'], $lastOmittedEntry['line'])) {
            $entryAtCut['file'] = $lastOmittedEntry['file'];
            $entryAtCut['line'] = $lastOmittedEntry['line'];
        }

        // The entry at the cut builds the last of the innermost frames. The
        // outermost side gets one entry less than it has frames, as the final
        // frame built for the outermost location counts towards the limit.
        return array_merge(
            \array_slice($backtrace, 0, self::FATAL_ERROR_BACKTRACE_INNERMOST_FRAMES - 1),
            [$entryAtCut],
            \array_slice($backtrace, 1 - self::FATAL_ERROR_BACKTRACE_OUTERMOST_FRAMES)
        );
    }

    /**
     * Checks whether the given fatal error from {@see error_get_last()} was already
     * captured via {@see handleException()}.
     *
     * @param array<string, mixed> $error The error as returned by {@see error_get_last()}
     *
     * @phpstan-param array{type: int, message: string, file: string, line: int, ...} $error
     */
    private static function isHandledFatalError(array $error): bool
    {
        return self::$handledFatalError !== null
            && $error['type'] === self::$handledFatalError['type']
            && $error['message'] === self::$handledFatalError['message']
            && $error['file'] === self::$handledFatalError['file']
            && $error['line'] === self::$handledFatalError['line'];
    }

    /**
     * Invokes all the listeners and pass the exception to all of them.
     *
     * @param callable[] $listeners The array of listeners to be called
     * @param \Throwable $throwable The exception to be passed onto listeners
     */
    private function invokeListeners(array $listeners, \Throwable $throwable, bool $propagateCancellation = false): void
    {
        foreach ($listeners as $listener) {
            try {
                $listener($throwable);
            } catch (\Throwable $exception) {
                if ($propagateCancellation && SentrySdk::isCancellation($exception)) {
                    throw $exception;
                }

                // Do nothing as this should be as transparent as possible
            }
        }
    }
}
