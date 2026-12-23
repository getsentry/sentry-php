<?php

declare(strict_types=1);

namespace Sentry\Monolog;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\LogRecord;
use Psr\Log\LogLevel as PsrLogLevel;
use Sentry\Logs\LogLevel;
use Sentry\Logs\Logs;

class LogsHandler extends AbstractProcessingHandler
{
    use CompatibilityLogLevelTrait;
    use CompatibilityProcessingHandlerTrait;

    /**
     * Whether to include the channel name as an attribute in the Sentry logs.
     *
     * @var bool
     */
    private $includeChannel;

    /**
     * Creates a new Monolog handler that converts Monolog logs to Sentry logs.
     *
     * @param LogLevel|\Monolog\Level|int|string|null $logLevel       the minimum logging level at which this handler will be triggered and collects the logs
     * @param bool                                    $bubble         whether the messages that are handled can bubble up the stack or not
     * @param bool                                    $includeChannel whether to include the channel name as an attribute in the Sentry logs
     *
     * @phpstan-param LogLevel|\Monolog\Level|value-of<\Monolog\Level::VALUES>|value-of<\Monolog\Level::NAMES>|PsrLogLevel::*|null $logLevel
     */
    public function __construct($logLevel = null, bool $bubble = true, bool $includeChannel = false)
    {
        if ($logLevel instanceof LogLevel) {
            $logLevel = $logLevel->toPsrLevel();
        }

        $this->includeChannel = $includeChannel;

        parent::__construct($logLevel ?? PsrLogLevel::DEBUG, $bubble);
    }

    /**
     * @param array<string, mixed>|LogRecord $record
     */
    public function handle($record): bool
    {
        /** @mago-ignore analysis:possibly-invalid-argument */
        /** @phpstan-ignore argument.type */
        if (!$this->isHandling($record)) {
            return false;
        }

        // Do not collect logs for exceptions, they should be handled separately by `ExceptionToSentryIssueHandler` or `captureException`
        if (isset($record['context']['exception']) && $record['context']['exception'] instanceof \Throwable) {
            return false;
        }

        /** @mago-ignore analysis:possibly-invalid-argument */
        /** @phpstan-ignore argument.type */
        return parent::handle($record);
    }

    public function close(): void
    {
        Logs::getInstance()->flush();
    }

    /**
     * @param array<string, mixed>|LogRecord $record
     */
    protected function doWrite($record): void
    {
        /** @mago-ignore analysis:mixed-assignment */
        [$body, $templateAttributes] = self::replacePlaceholders($record['message'], $record['context']);

        /** @var int $level */
        $level = $record['level'];

        Logs::getInstance()->aggregator()->add(
            self::getSentryLogLevelFromMonologLevel($level),
            $body,
            [],
            array_merge($this->compileAttributes($record), $templateAttributes)
        );
    }

    /**
     * Replaces the PSR-3 placeholders of a message, such as `{name}`, with the values of the context.
     *
     * @param mixed $message
     * @param mixed $context
     *
     * @return array{0: mixed, 1: array<string, bool|float|int|string>} The message and, if a placeholder was replaced,
     *                                                                  the attributes for the template and its parameters
     */
    private static function replacePlaceholders($message, $context): array
    {
        if (!\is_string($message) || !\is_array($context) || strpos($message, '{') === false) {
            return [$message, []];
        }

        $replacements = [];
        $attributes = [];

        /** @mago-ignore analysis:mixed-assignment */
        foreach ($context as $name => $value) {
            $placeholder = '{' . $name . '}';

            if (strpos($message, $placeholder) === false) {
                continue;
            }

            if ($value instanceof \Throwable) {
                // As a string an exception is its whole stack trace, so only its class name and message are used
                $value = rtrim(\get_class($value) . ': ' . $value->getMessage(), ': ');
            } elseif ($value === null || (\is_object($value) && method_exists($value, '__toString'))) {
                $value = (string) $value;
            }

            if (!\is_scalar($value)) {
                continue;
            }

            $attributes["sentry.message.parameter.{$name}"] = $value;
            $replacements[$placeholder] = (string) $value;
        }

        if ($attributes !== []) {
            $attributes['sentry.message.template'] = $message;
        }

        // All placeholders are replaced in one pass, so that a value containing a placeholder is not replaced again
        return [strtr($message, $replacements), $attributes];
    }

    /**
     * @param array<string,mixed>|LogRecord $record
     *
     * @return array<string,mixed>
     */
    protected function compileAttributes($record): array
    {
        $attributes = array_merge($record['context'], $record['extra'], ['sentry.origin' => 'auto.log.monolog']);

        // Context and extra take precedence over the channel, matching the previous merge order
        if ($this->includeChannel && !\array_key_exists('channel', $attributes)) {
            $attributes['channel'] = $record['channel'];
        }

        return $attributes;
    }
}
