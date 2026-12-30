<?php

declare(strict_types=1);

namespace Sentry\State;

use Sentry\Event;
use Sentry\EventHint;
use Sentry\EventType;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Tracing\DynamicSamplingContext;
use Sentry\Tracing\Span;
use Sentry\Tracing\StreamedSpan;

/**
 * The scope holds data that should implicitly be sent with Sentry events. It
 * can hold context data, extra parameters, level overrides, fingerprints etc.
 *
 * @internal
 */
final class MergedScope extends Scope
{
    /**
     * @var Span|null
     */
    private $span;

    /**
     * @var StreamedSpan|null
     */
    private $streamedSpan;

    public function __construct(ScopeData $scopeData, ?Span $span, ?StreamedSpan $streamedSpan = null)
    {
        $this->scopeData = $scopeData;
        $this->span = $span;
        $this->streamedSpan = $streamedSpan;
    }

    /**
     * Applies the current context and fingerprint to the event. If the event has
     * already some breadcrumbs on it, the ones from this scope won't get merged.
     *
     * @param Event $event The event object that will be enriched with scope data
     */
    public function applyToEvent(Event $event, ?EventHint $hint = null, ?Options $options = null): ?Event
    {
        $event->setFingerprint(array_merge($event->getFingerprint(), $this->scopeData->getFingerprint()));

        if (empty($event->getBreadcrumbs())) {
            $breadcrumbs = $this->scopeData->getBreadcrumbs();
            $maxBreadcrumbs = $options !== null ? $options->getMaxBreadcrumbs() : Options::DEFAULT_MAX_BREADCRUMBS;

            if (\count($breadcrumbs) > $maxBreadcrumbs) {
                $breadcrumbs = $maxBreadcrumbs > 0 ? \array_slice($breadcrumbs, -$maxBreadcrumbs) : [];
            }

            $event->setBreadcrumb($breadcrumbs);
        }

        if ($this->scopeData->getLevel() !== null) {
            $event->setLevel($this->scopeData->getLevel());
        }

        if (!empty($this->scopeData->getTags())) {
            $event->setTags(array_replace($this->scopeData->getTags(), $event->getTags()));
        }

        if (!empty($this->scopeData->getFlags())) {
            $event->setContext('flags', [
                'values' => array_map(static function (array $flag): array {
                    return [
                        'flag' => key($flag),
                        'result' => current($flag),
                    ];
                }, array_values($this->scopeData->getFlags())),
            ]);
        }

        if (!empty($this->scopeData->getExtra())) {
            $event->setExtra(array_replace($this->scopeData->getExtra(), $event->getExtra()));
        }

        $scopeUser = $this->scopeData->getUser();
        if ($scopeUser !== null) {
            $user = $event->getUser();

            if ($user === null) {
                $user = $scopeUser;
            } else {
                $user = (clone $scopeUser)->merge($user);
            }

            $event->setUser($user);
        }

        /**
         * Apply the trace context to errors if there is a Span on the Scope.
         * Else fallback to the external propagation context or to the
         * propagation context.
         * But do not override a trace context already present.
         */
        $isStreamMode = $options !== null && $options->getTraceLifecycle() === 'stream';
        $span = $isStreamMode ? $this->streamedSpan : $this->span;
        $externalPropagationContext = $span === null ? self::getExternalPropagationContext() : null;

        $traceContext = $span !== null
            ? $span->getTraceContext()
            : ($externalPropagationContext ?? $this->scopeData->getPropagationContext()->getTraceContext());

        if (!\array_key_exists('trace', $event->getContexts())) {
            $event->setContext('trace', $traceContext);
        }

        // Do not override a dynamic sampling context already present, a transaction or streamed span batch sets its own when it finishes
        if ($event->getSdkMetadata('dynamic_sampling_context') === null) {
            if ($options !== null && $span instanceof StreamedSpan) {
                $event->setSdkMetadata('dynamic_sampling_context', $span->getDynamicSamplingContext($options));
            } elseif ($span instanceof Span) {
                // Apply the dynamic sampling context to errors if there is a Transaction on the Scope
                $transaction = $span->getTransaction();
                if ($transaction !== null) {
                    $event->setSdkMetadata('dynamic_sampling_context', $transaction->getDynamicSamplingContext());
                }
            } elseif ($externalPropagationContext === null) {
                $propagationContext = $this->scopeData->getPropagationContext();
                $dynamicSamplingContext = $propagationContext->getDynamicSamplingContext();
                if ($dynamicSamplingContext === null && $options !== null) {
                    $dynamicSamplingContext = DynamicSamplingContext::fromOptionsAndPropagationContext($options, $propagationContext);
                }
                $event->setSdkMetadata('dynamic_sampling_context', $dynamicSamplingContext);
            }
        }

        // PHP stores a numeric context name like "404" as an integer array key. array_replace() keeps
        // such a key, whereas array_merge() would renumber it.
        foreach (array_replace($this->scopeData->getContexts(), $event->getContexts()) as $name => $data) {
            /** @mago-ignore analysis:redundant-cast */
            $event->setContext((string) $name, $data);
        }

        // We create a empty `EventHint` instance to allow processors to always receive a `EventHint` instance even if there wasn't one
        if ($hint === null) {
            $hint = new EventHint();
        }

        if ($event->getType() === EventType::event() || $event->getType() === EventType::transaction()) {
            if (empty($event->getAttachments())) {
                $event->setAttachments($this->scopeData->getAttachments());
            }
        }

        if ($event->getType()->requiresEventProcessors()) {
            foreach ($this->scopeData->getEventProcessors() as $processor) {
                try {
                    $event = $processor($event, $hint);
                } catch (\Throwable $exception) {
                    if (SentrySdk::isCancellation($exception)) {
                        throw $exception;
                    }

                    if ($options !== null) {
                        $options->getLoggerOrNullLogger()->error(\sprintf('The event processor failed with exception: "%s".', $exception->getMessage()));
                    }

                    return null;
                }

                if ($event === null) {
                    return null;
                }

                if (!$event instanceof Event) {
                    if ($options !== null) {
                        $options->getLoggerOrNullLogger()->debug(\sprintf('The event processor must return null or an instance of the %s class. The event will be discarded.', Event::class));
                    }

                    return null;
                }
            }
        }

        return $event;
    }
}
