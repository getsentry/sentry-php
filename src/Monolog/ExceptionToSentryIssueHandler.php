<?php

declare(strict_types=1);

namespace Sentry\Monolog;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Psr\Log\LogLevel;
use Sentry\State\EventRecorder;
use Sentry\State\IsolationScope;

use function Sentry\withIsolationScope;

/**
 * This Monolog handler will collect monolog events and send them to sentry.
 */
class ExceptionToSentryIssueHandler extends AbstractProcessingHandler
{
    use CompatibilityProcessingHandlerTrait;
    use SentryContextFlagTrait;

    /**
     * @phpstan-param value-of<Level::VALUES>|value-of<Level::NAMES>|Level|LogLevel::* $level
     */
    public function __construct($level = Logger::DEBUG, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
    }

    /**
     * @param array<string, mixed>|LogRecord $record
     */
    public function handle($record): bool
    {
        /** @phpstan-ignore-next-line */
        if (!$this->isHandling($record) || self::isSentryIssueDisabled($record) || $this->getExceptionFromRecord($record) === null) {
            return false;
        }

        /** @phpstan-ignore argument.type */
        return parent::handle($record);
    }

    /**
     * @param array<string, mixed>|LogRecord $record
     */
    protected function doWrite($record): void
    {
        // A processor may have removed the exception from the context
        $exception = $this->getExceptionFromRecord($record);
        if ($exception === null) {
            return;
        }

        withIsolationScope(function (IsolationScope $scope) use ($record, $exception): void {
            $scope->setExtra('monolog.channel', $record['channel']);
            $scope->setExtra('monolog.level', $record['level_name']);
            $scope->setExtra('monolog.message', $record['message']);

            $monologContextData = $this->getMonologContextData($this->getContextFromRecord($record));

            if ($monologContextData !== []) {
                $scope->setExtra('monolog.context', $monologContextData);
            }

            $monologExtraData = $this->getExtraFromRecord($record);

            if ($monologExtraData !== []) {
                $scope->setExtra('monolog.extra', $monologExtraData);
            }

            EventRecorder::captureException($exception, null, $scope);
        });
    }

    /**
     * @param array<string, mixed>|LogRecord $record
     */
    private function getExceptionFromRecord($record): ?\Throwable
    {
        $exception = $this->getContextFromRecord($record)['exception'] ?? null;

        if ($exception instanceof \Throwable) {
            return $exception;
        }

        return null;
    }

    /**
     * @param array<string, mixed>|LogRecord $record
     *
     * @return array<string, mixed>
     */
    private function getContextFromRecord($record): array
    {
        return $this->getArrayFieldFromRecord($record, 'context');
    }

    /**
     * @param array<string, mixed>|LogRecord $record
     *
     * @return array<string, mixed>
     */
    private function getExtraFromRecord($record): array
    {
        return $this->getArrayFieldFromRecord($record, 'extra');
    }

    /**
     * @param array<string, mixed>|LogRecord $record
     *
     * @return array<string, mixed>
     */
    private function getArrayFieldFromRecord($record, string $field): array
    {
        if (isset($record[$field]) && \is_array($record[$field])) {
            /** @var array<string, mixed> $value */
            $value = $record[$field];

            return $value;
        }

        return [];
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function getMonologContextData(array $context): array
    {
        unset($context['exception']);

        return $context;
    }
}
