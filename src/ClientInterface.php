<?php

declare(strict_types=1);

namespace Sentry;

use Sentry\Integration\IntegrationInterface;
use Sentry\State\IsolationScope;
use Sentry\Transport\Result;

interface ClientInterface
{
    /**
     * Returns the options of the client.
     */
    public function getOptions(): Options;

    /**
     * Returns an URL for security policy reporting that's generated from the configured DSN.
     */
    public function getCspReportUrl(): ?string;

    /**
     * Logs a message.
     *
     * @param string              $message The message (primary description) for the event
     * @param Severity|null       $level   The level of the message to be sent
     * @param IsolationScope|null $scope   An optional scope keeping the state; defaults to the current isolation scope when null
     * @param EventHint|null      $hint    Object that can contain additional information about the event
     */
    public function captureMessage(string $message, ?Severity $level = null, ?IsolationScope $scope = null, ?EventHint $hint = null): ?EventId;

    /**
     * Logs an exception.
     *
     * @param \Throwable          $exception The exception object
     * @param IsolationScope|null $scope     An optional scope keeping the state; defaults to the current isolation scope when null
     * @param EventHint|null      $hint      Object that can contain additional information about the event
     */
    public function captureException(\Throwable $exception, ?IsolationScope $scope = null, ?EventHint $hint = null): ?EventId;

    /**
     * Logs the most recent error (obtained with {@link error_get_last}).
     *
     * @param IsolationScope|null $scope An optional scope keeping the state; defaults to the current isolation scope when null
     * @param EventHint|null      $hint  Object that can contain additional information about the event
     */
    public function captureLastError(?IsolationScope $scope = null, ?EventHint $hint = null): ?EventId;

    /**
     * Captures a new event using the provided data.
     *
     * @param Event               $event The event being captured
     * @param EventHint|null      $hint  May contain additional information about the event
     * @param IsolationScope|null $scope An optional scope keeping the state; defaults to the current isolation scope when null
     */
    public function captureEvent(Event $event, ?EventHint $hint = null, ?IsolationScope $scope = null): ?EventId;

    /**
     * Returns the integration instance if it is installed on the client.
     *
     * @param string $className The FQCN of the integration
     *
     * @phpstan-template T of IntegrationInterface
     *
     * @phpstan-param class-string<T> $className
     *
     * @phpstan-return T|null
     */
    public function getIntegration(string $className): ?IntegrationInterface;

    /**
     * Flushes the queue of events pending to be sent. If a timeout is provided
     * and the queue takes longer to drain, the promise resolves with `false`.
     *
     * @param int|null $timeout Maximum time in seconds the client should wait
     */
    public function flush(?int $timeout = null): Result;

    /**
     * Returns the stacktrace builder of the client.
     */
    public function getStacktraceBuilder(): StacktraceBuilder;
}
