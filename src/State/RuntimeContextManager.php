<?php

declare(strict_types=1);

namespace Sentry\State;

use Psr\Log\LoggerInterface;
use Sentry\ClientInterface;
use Sentry\ClientReport\ClientReportAggregator;
use Sentry\ErrorHandler;
use Sentry\Profiling\Profiles;
use Sentry\SentrySdk;
use Sentry\Tracing\PropagationContext;
use Sentry\Util\Random;

/**
 * Manages runtime-local SDK state across different execution models.
 *
 * The manager keeps a lazily initialized global context as fallback. Explicit
 * contexts use process-local storage by default, or the configured storage for
 * runtimes with overlapping logical executions.
 *
 * @internal
 */
final class RuntimeContextManager
{
    /**
     * @var RuntimeContext|null
     */
    private $globalContext;

    /**
     * @var RuntimeContext|null
     */
    private $runtimeContext;

    /**
     * @var RuntimeContextStorageInterface|null
     */
    private $runtimeContextStorage;

    public function __construct(?RuntimeContextStorageInterface $runtimeContextStorage = null)
    {
        $this->runtimeContextStorage = $runtimeContextStorage;
    }

    /**
     * Replaces the storage used for explicit contexts. The global fallback context is kept.
     *
     * Callers must discard the active context before replacing the storage.
     */
    public function setRuntimeContextStorage(?RuntimeContextStorageInterface $runtimeContextStorage): void
    {
        $this->runtimeContextStorage = $runtimeContextStorage;
    }

    public function getCurrentContext(): RuntimeContext
    {
        return $this->getActiveContext() ?? $this->getGlobalContext();
    }

    /**
     * Starts an isolated context for the current logical execution.
     *
     * A provided isolation scope is used as-is. It is ignored when a context is already active.
     *
     * @param IsolationScope|null $isolationScope The isolation scope to use for the new context
     *
     * @return bool Whether a new context was started
     */
    public function startContext(?IsolationScope $isolationScope = null): bool
    {
        if ($this->getActiveContext() !== null) {
            // Nested start calls for the same logical execution should be a no-op.
            return false;
        }

        ErrorHandler::resetFatalErrorHandlerState();

        $this->setActiveContext(new RuntimeContext($this->generateRuntimeContextId(), $isolationScope));

        return true;
    }

    /**
     * Ends and flushes the active context for the current logical execution.
     *
     * When no context is active this is a no-op.
     *
     * @param int|null $timeout The maximum number of seconds to wait while flushing the client transport
     */
    public function endContext(?int $timeout = null): void
    {
        $runtimeContext = $this->removeActiveContext();

        if ($runtimeContext === null) {
            return;
        }

        Profiles::getInstance()->continuousProfiler()->stopForRuntimeContext($runtimeContext->getId());
        Profiles::getInstance()->continuousProfiler()->capturePendingChunks();

        $client = SentrySdk::getClient($runtimeContext->getIsolationScope());
        $logger = $client->getOptions()->getLoggerOrNullLogger();

        $this->flushRuntimeContextResources($runtimeContext, $client, $timeout, $logger);
    }

    /**
     * Discards the active context for the current logical execution without flushing it.
     */
    public function discardActiveContext(): void
    {
        $runtimeContext = $this->removeActiveContext();

        if ($runtimeContext === null) {
            return;
        }

        // The root spans of a discarded context are not finished anymore, so they must not keep the profiler running
        Profiles::getInstance()->continuousProfiler()->stopForRuntimeContext($runtimeContext->getId());
    }

    private function flushRuntimeContextResources(RuntimeContext $runtimeContext, ClientInterface $client, ?int $timeout, LoggerInterface $logger): void
    {
        // captureEvent can throw before transport send (for example from scope event processors
        // or before_send callbacks), so we isolate failures and continue flushing other resources.
        try {
            $runtimeContext->getLogsAggregator()->flush(null, $runtimeContext->getIsolationScope());
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $logger->error('Failed to flush logs while ending a runtime context.', [
                'exception' => $exception,
                'runtime_context_id' => $runtimeContext->getId(),
            ]);
        }

        // Keep metrics flush independent from logs flush so one bad callback does not block the rest.
        try {
            $runtimeContext->getMetricsAggregator()->flush(null, $runtimeContext->getIsolationScope());
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $logger->error('Failed to flush trace metrics while ending a runtime context.', [
                'exception' => $exception,
                'runtime_context_id' => $runtimeContext->getId(),
            ]);
        }

        try {
            $runtimeContext->getSpansAggregator()->flush($runtimeContext->getIsolationScope());
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $logger->error('Failed to flush spans while ending a runtime context.', [
                'exception' => $exception,
                'runtime_context_id' => $runtimeContext->getId(),
            ]);
        }

        // The client reports are flushed after logs, metrics and spans, they include what those flushes discarded.
        try {
            ClientReportAggregator::getInstance()->flush($client);
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $logger->error('Failed to flush client reports while ending a runtime context.', [
                'exception' => $exception,
                'runtime_context_id' => $runtimeContext->getId(),
            ]);
        }

        // Custom transports may throw from close(); endContext must stay best-effort and non-fatal.
        try {
            $client->flush($timeout);
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $logger->error('Failed to flush the client transport while ending a runtime context.', [
                'exception' => $exception,
                'runtime_context_id' => $runtimeContext->getId(),
            ]);
        }
    }

    private function getActiveContext(): ?RuntimeContext
    {
        if ($this->runtimeContextStorage !== null) {
            return $this->runtimeContextStorage->get();
        }

        return $this->runtimeContext;
    }

    private function setActiveContext(RuntimeContext $runtimeContext): void
    {
        if ($this->runtimeContextStorage !== null) {
            $this->runtimeContextStorage->set($runtimeContext);

            return;
        }

        $this->runtimeContext = $runtimeContext;
    }

    private function removeActiveContext(): ?RuntimeContext
    {
        if ($this->runtimeContextStorage !== null) {
            return $this->runtimeContextStorage->remove();
        }

        $runtimeContext = $this->runtimeContext;
        $this->runtimeContext = null;

        return $runtimeContext;
    }

    private function generateRuntimeContextId(): string
    {
        return \sprintf('%s-%d', str_replace('.', '', uniqid('', true)), Random::int(0, mt_getrandmax()));
    }

    private function getGlobalContext(): RuntimeContext
    {
        if ($this->globalContext === null) {
            // Lazy fallback keeps baseline behavior when users do not opt into explicit context lifecycle.
            $this->globalContext = new RuntimeContext('global');

            $propagationContext = PropagationContext::fromEnvironmentVariables();
            if ($propagationContext !== null) {
                $this->globalContext->getIsolationScope()->setPropagationContext($propagationContext);
            }
        }

        return $this->globalContext;
    }
}
