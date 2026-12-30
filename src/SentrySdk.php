<?php

declare(strict_types=1);

namespace Sentry;

use Sentry\ClientReport\ClientReportAggregator;
use Sentry\Logs\Logs;
use Sentry\Metrics\Metrics;
use Sentry\Profiling\Profiles;
use Sentry\State\GlobalScope;
use Sentry\State\IsolationScope;
use Sentry\State\RuntimeContext;
use Sentry\State\RuntimeContextManager;
use Sentry\State\RuntimeContextStorageInterface;

/**
 * This class is the main entry point for all the most common SDK features.
 *
 * @author Stefano Arlandini <sarlandini@alice.it>
 */
final class SentrySdk
{
    /**
     * @var GlobalScope|null The process-global scope
     */
    private static $globalScope;

    /**
     * @var RuntimeContextManager|null
     */
    private static $runtimeContextManager;

    /**
     * @var RuntimeContextStorageInterface|null
     */
    private static $runtimeContextStorage;

    /**
     * @var (callable(\Throwable): bool)|null
     */
    private static $cancellationDetector;

    private function __construct()
    {
    }

    /**
     * Initializes the SDK by binding the client to the global scope and resetting
     * the current local runtime state. Passing null binds a {@see NoOpClient}.
     */
    public static function init(?ClientInterface $client = null): void
    {
        if (self::$runtimeContextManager !== null) {
            self::$runtimeContextManager->discardActiveContext();
        }

        self::getGlobalScope()->setClient($client);

        self::$runtimeContextManager = null;
    }

    /**
     * Registers storage for isolating runtime contexts across overlapping logical executions.
     *
     * The registration persists across SDK initialization. Changing it discards the active
     * context for the current logical execution without flushing it, while the global fallback
     * context is kept. Concurrent runtimes should register storage before logical executions
     * begin and must not replace it while other logical executions are active.
     */
    public static function setRuntimeContextStorage(?RuntimeContextStorageInterface $runtimeContextStorage): void
    {
        if (self::$runtimeContextManager !== null) {
            self::$runtimeContextManager->discardActiveContext();
            self::$runtimeContextManager->setRuntimeContextStorage($runtimeContextStorage);
        }

        self::$runtimeContextStorage = $runtimeContextStorage;
    }

    /**
     * Registers a runtime callback that identifies cancellation of the current execution.
     * The SDK rethrows matching exceptions instead of treating them as callback or delivery failures.
     *
     * The detector must not suspend or throw and may see the same exception more than once.
     * Registration persists across SDK initialization. Pass null to remove the detector.
     *
     * @param (callable(\Throwable): bool)|null $detector
     */
    public static function setCancellationDetector(?callable $detector): void
    {
        self::$cancellationDetector = $detector;
    }

    /**
     * @internal
     */
    public static function isCancellation(\Throwable $exception): bool
    {
        return self::$cancellationDetector !== null && (self::$cancellationDetector)($exception);
    }

    public static function getGlobalScope(): GlobalScope
    {
        if (self::$globalScope === null) {
            self::$globalScope = new GlobalScope();
        }

        return self::$globalScope;
    }

    public static function getIsolationScope(): IsolationScope
    {
        return self::getCurrentRuntimeContext()->getIsolationScope();
    }

    /**
     * Returns the ID of the last error or message event captured in the current runtime context.
     */
    public static function getLastEventId(): ?EventId
    {
        return self::getCurrentRuntimeContext()->getLastEventId();
    }

    public static function getClient(?IsolationScope $isolationScope = null): ClientInterface
    {
        if ($isolationScope === null && self::$runtimeContextManager === null) {
            return self::getGlobalScope()->getClient();
        }

        $client = ($isolationScope ?? self::getIsolationScope())->getClient();

        if (!$client instanceof NoOpClient) {
            return $client;
        }

        return self::getGlobalScope()->getClient();
    }

    /**
     * Starts an isolated context for the current logical execution.
     *
     * A provided isolation scope is used as-is, allowing runtimes to prepare the
     * isolation scope of the new context. When no isolation scope is provided, the
     * SDK creates an empty one.
     *
     * If a context is already active, this method is a no-op and the provided
     * isolation scope is ignored.
     *
     * @param IsolationScope|null $isolationScope The isolation scope to use for the new context
     */
    public static function startContext(?IsolationScope $isolationScope = null): void
    {
        self::getRuntimeContextManager()->startContext($isolationScope);
    }

    /**
     * Ends and flushes the active context for the current logical execution.
     *
     * When no context is active this is a no-op.
     *
     * @param int|null $timeout The maximum number of seconds to wait while flushing the client transport
     */
    public static function endContext(?int $timeout = null): void
    {
        self::getRuntimeContextManager()->endContext($timeout);
    }

    /**
     * Executes the given callback within an isolated context.
     *
     * If a context is already active for the current logical execution, this method
     * reuses it and only executes the callback.
     *
     * @param callable $callback The callback to execute
     *
     * @phpstan-template T
     *
     * @phpstan-param callable(): T $callback
     *
     * @return mixed
     *
     * @phpstan-return T
     */
    public static function withContext(callable $callback, ?int $timeout = null)
    {
        $runtimeContextManager = self::getRuntimeContextManager();
        $startedNewContext = $runtimeContextManager->startContext();

        try {
            return $callback();
        } finally {
            if ($startedNewContext) {
                $runtimeContextManager->endContext($timeout);
            }
        }
    }

    /**
     * Forks the current isolation scope until {@see popIsolationScope()} is called.
     *
     * @return IsolationScope The forked isolation scope
     */
    public static function pushIsolationScope(): IsolationScope
    {
        return self::getCurrentRuntimeContext()->pushIsolationScope();
    }

    /**
     * Restores the isolation scope that was active before the last {@see pushIsolationScope()} call.
     *
     * @return bool Whether there was a pushed isolation scope to pop
     */
    public static function popIsolationScope(): bool
    {
        return self::getCurrentRuntimeContext()->popIsolationScope();
    }

    /**
     * Gets the current runtime-local context.
     *
     * @internal
     */
    public static function getCurrentRuntimeContext(): RuntimeContext
    {
        return self::getRuntimeContextManager()->getCurrentContext();
    }

    /**
     * Flushes all buffered telemetry data.
     *
     * This is a convenience facade that forwards the flush operation to all
     * internally managed components. Each component is flushed independently so
     * a failure in one does not prevent the others from flushing.
     *
     * Calling this method is equivalent to invoking `flush()` on each component
     * individually. It does not change flushing behavior, improve performance,
     * or reduce the number of network requests.
     *
     * @param int|null $timeout The maximum number of seconds to wait while flushing the client transport
     */
    public static function flush(?int $timeout = null): void
    {
        $client = self::getClient();

        try {
            Logs::getInstance()->flush();
        } catch (\Throwable $exception) {
            $client->getOptions()->getLoggerOrNullLogger()->error('Failed to flush logs.', [
                'exception' => $exception,
            ]);
        }

        try {
            Metrics::getInstance()->flush();
        } catch (\Throwable $exception) {
            $client->getOptions()->getLoggerOrNullLogger()->error('Failed to flush metrics.', [
                'exception' => $exception,
            ]);
        }

        try {
            self::getCurrentRuntimeContext()->getSpansAggregator()->flush();
        } catch (\Throwable $exception) {
            $client->getOptions()->getLoggerOrNullLogger()->error('Failed to flush spans.', [
                'exception' => $exception,
            ]);
        }

        try {
            Profiles::getInstance()->flush();
        } catch (\Throwable $exception) {
            $client->getOptions()->getLoggerOrNullLogger()->error('Failed to flush profiles.', [
                'exception' => $exception,
            ]);
        }

        // The client reports are flushed last, they include what the flushes above discarded
        try {
            ClientReportAggregator::getInstance()->flush($client);
        } catch (\Throwable $exception) {
            $client->getOptions()->getLoggerOrNullLogger()->error('Failed to flush client reports.', [
                'exception' => $exception,
            ]);
        }

        try {
            $client->flush($timeout);
        } catch (\Throwable $exception) {
            $client->getOptions()->getLoggerOrNullLogger()->error('Failed to flush the client transport.', [
                'exception' => $exception,
            ]);
        }
    }

    private static function getRuntimeContextManager(): RuntimeContextManager
    {
        if (self::$runtimeContextManager === null) {
            self::$runtimeContextManager = new RuntimeContextManager(self::$runtimeContextStorage);
        }

        return self::$runtimeContextManager;
    }
}
