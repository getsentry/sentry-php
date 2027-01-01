<?php

declare(strict_types=1);

namespace Sentry\Monolog;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Psr\Log\LogLevel;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\State\EventRecorder;
use Sentry\State\IsolationScope;

use function Sentry\withIsolationScope;

/**
 * This Monolog handler captures log messages as Sentry issues.
 */
class LogToSentryIssueHandler extends AbstractProcessingHandler
{
    use CompatibilityProcessingHandlerTrait;
    use SentryContextFlagTrait;

    private const CONTEXT_EXCEPTION_KEY = 'exception';

    /**
     * @var bool
     */
    private $fillExtraContext;

    /**
     * @phpstan-param value-of<Level::VALUES>|value-of<Level::NAMES>|Level|LogLevel::* $level
     */
    public function __construct($level = Logger::DEBUG, bool $bubble = true, bool $fillExtraContext = false)
    {
        $this->fillExtraContext = $fillExtraContext;

        parent::__construct($level, $bubble);
    }

    /**
     * @param array<string, mixed>|LogRecord $record
     */
    public function handle($record): bool
    {
        /** @phpstan-ignore-next-line */
        if (!$this->isHandling($record) || self::isSentryIssueDisabled($record) || $this->hasThrowable($record)) {
            return false;
        }

        /** @phpstan-ignore-next-line */
        return parent::handle($record);
    }

    /**
     * @param array<string, mixed>|LogRecord $record
     */
    protected function doWrite($record): void
    {
        /** @var string $message */
        $message = $record['message'];

        /** @var int $level */
        $level = $record['level'];

        /** @var string $channel */
        $channel = $record['channel'];

        $event = Event::createEvent();
        $event->setLevel(self::getSeverityFromLevel($level));
        $event->setMessage($message);
        $event->setLogger(\sprintf('monolog.%s', $channel));

        $hint = new EventHint();

        withIsolationScope(function (IsolationScope $scope) use ($record, $event, $hint): void {
            $scope->setExtra('monolog.channel', $record['channel']);
            $scope->setExtra('monolog.level', $record['level_name']);

            if ($this->fillExtraContext) {
                $monologContextData = $this->getArrayFieldFromRecord($record, 'context');

                if ($monologContextData !== []) {
                    $scope->setExtra('monolog.context', $monologContextData);
                }

                $monologExtraData = $this->getArrayFieldFromRecord($record, 'extra');

                if ($monologExtraData !== []) {
                    $scope->setExtra('monolog.extra', $monologExtraData);
                }
            }

            EventRecorder::captureEvent($event, $hint, $scope);
        });
    }

    /**
     * @param array<string, mixed>|LogRecord $record
     */
    private function hasThrowable($record): bool
    {
        return ($this->getArrayFieldFromRecord($record, 'context')[self::CONTEXT_EXCEPTION_KEY] ?? null) instanceof \Throwable;
    }

    /**
     * @param array<string, mixed>|LogRecord $record
     *
     * @return array<string, mixed>
     */
    private function getArrayFieldFromRecord($record, string $field): array
    {
        if (isset($record[$field]) && \is_array($record[$field])) {
            return $record[$field];
        }

        return [];
    }
}
