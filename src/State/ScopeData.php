<?php

declare(strict_types=1);

namespace Sentry\State;

use Sentry\Attachment\Attachment;
use Sentry\Breadcrumb;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\Tracing\PropagationContext;
use Sentry\UserDataBag;
use Sentry\Util\DebugType;

/**
 * Represents the internal state of a scope and stores all data that is shared between all types of scope.
 *
 * This class can be cloned safely.
 *
 * @internal
 */
class ScopeData
{
    /**
     * @var PropagationContext
     */
    private $propagationContext;

    /**
     * @var ClientInterface The client bound to this scope
     */
    private $client;

    /**
     * @var Breadcrumb[] The list of breadcrumbs recorded in this scope
     */
    private $breadcrumbs = [];

    /**
     * @var UserDataBag|null The user data associated to this scope
     */
    private $user;

    /**
     * @var (callable(): (UserDataBag|null))|null The callable that resolves the user each time it is read
     */
    private $userResolver;

    /**
     * @var array<string, array<string, mixed>> The list of contexts associated to this scope
     */
    private $contexts = [];

    /**
     * @var array<string, string> The list of tags associated to this scope
     */
    private $tags = [];

    /**
     * @var array<int, array<string, bool>> The list of flags associated to this scope
     */
    private $flags = [];

    /**
     * @var array<string, mixed> A set of extra data associated to this scope
     */
    private $extra = [];

    /**
     * @var string[] List of fingerprints used to group events together in
     *               Sentry
     */
    private $fingerprint = [];

    /**
     * @var Severity|null The severity to associate to the events captured in
     *                    this scope
     */
    private $level;

    /**
     * @var callable[] List of event processors
     *
     * @phpstan-var array<callable(Event, EventHint): ?Event>
     */
    private $eventProcessors = [];

    /**
     * @var Attachment[]
     */
    private $attachments = [];

    public function __construct(?PropagationContext $propagationContext = null)
    {
        $this->propagationContext = $propagationContext ?? PropagationContext::fromDefaults();
    }

    public function getPropagationContext(): PropagationContext
    {
        return $this->propagationContext;
    }

    public function setPropagationContext(PropagationContext $propagationContext): void
    {
        $this->propagationContext = $propagationContext;
    }

    public function getClient(): ClientInterface
    {
        return $this->client;
    }

    public function setClient(ClientInterface $client): void
    {
        $this->client = $client;
    }

    /**
     * @return Breadcrumb[]
     */
    public function getBreadcrumbs(): array
    {
        return $this->breadcrumbs;
    }

    public function addBreadcrumb(Breadcrumb $breadcrumb, int $maxBreadcrumbs = 100): void
    {
        if ($maxBreadcrumbs <= 0) {
            $this->breadcrumbs = [];

            return;
        }

        $this->breadcrumbs[] = $breadcrumb;
        if (\count($this->breadcrumbs) > $maxBreadcrumbs) {
            $this->breadcrumbs = \array_slice($this->breadcrumbs, -$maxBreadcrumbs);
        }
    }

    public function clearBreadcrumbs(): void
    {
        $this->breadcrumbs = [];
    }

    public function getUser(): ?UserDataBag
    {
        if ($this->userResolver === null) {
            return $this->user;
        }

        $userResolver = $this->userResolver;
        // unset the callback to prevent recursion in case getUser is called in the callback
        $this->userResolver = null;

        try {
            $resolvedUser = $userResolver();
        } catch (\Throwable $exception) {
            if (SentrySdk::isCancellation($exception)) {
                throw $exception;
            }

            $resolvedUser = null;
        } finally {
            $this->userResolver = $userResolver;
        }

        if ($resolvedUser === null) {
            return $this->user;
        }

        if ($this->user === null) {
            return clone $resolvedUser;
        }

        $user = clone $this->user;
        $user->setId($user->getId() ?? $resolvedUser->getId());
        $user->setEmail($user->getEmail() ?? $resolvedUser->getEmail());
        $user->setUsername($user->getUsername() ?? $resolvedUser->getUsername());
        $user->setIpAddress($user->getIpAddress() ?? $resolvedUser->getIpAddress());

        return (clone $resolvedUser)->merge($user);
    }

    /**
     * @param callable(): (UserDataBag|null) $userResolver
     */
    public function setUserResolver(callable $userResolver): void
    {
        $this->userResolver = $userResolver;
    }

    /**
     * @param array<string, mixed>|UserDataBag $user
     */
    public function setUser($user): void
    {
        if (!\is_array($user) && !$user instanceof UserDataBag) {
            throw new \TypeError(\sprintf('The $user argument must be either an array or an instance of the "%s" class. Got: "%s".', UserDataBag::class, DebugType::getDebugType($user)));
        }

        if (\is_array($user)) {
            $user = UserDataBag::createFromArray($user);
        }

        if ($this->user === null) {
            $this->user = $user;
        } else {
            $this->user = $this->user->merge($user);
        }
    }

    public function removeUser(): void
    {
        $this->user = null;
        $this->userResolver = null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getContexts(): array
    {
        return $this->contexts;
    }

    /**
     * @param array<string, mixed> $value
     */
    public function setContext(string $name, array $value): void
    {
        $this->contexts[$name] = $value;
    }

    public function removeContext(string $key): void
    {
        unset($this->contexts[$key]);
    }

    /**
     * @return array<string, string>
     */
    public function getTags(): array
    {
        return $this->tags;
    }

    /**
     * @param array<string, string> $tags
     */
    public function setTags(array $tags): void
    {
        $this->tags = $tags;
    }

    public function setTag(string $key, string $value): void
    {
        $this->tags[$key] = $value;
    }

    public function removeTag(string $key): void
    {
        unset($this->tags[$key]);
    }

    /**
     * @return array<int, array<string, bool>>
     */
    public function getFlags(): array
    {
        return $this->flags;
    }

    public function addFeatureFlag(string $key, bool $result): self
    {
        // If the flag was already set, remove it first
        // This basically mimics an LRU cache so that the most recently added flags are kept
        foreach ($this->flags as $flagIndex => $flag) {
            if (isset($flag[$key])) {
                unset($this->flags[$flagIndex]);
            }
        }

        // Keep only the most recent MAX_FLAGS flags
        if (\count($this->flags) >= Scope::MAX_FLAGS) {
            array_shift($this->flags);
        }

        $this->flags[] = [$key => $result];

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getExtra(): array
    {
        return $this->extra;
    }

    /**
     * @param array<string, mixed> $extra
     */
    public function setExtras(array $extra): void
    {
        $this->extra = $extra;
    }

    /**
     * @param mixed $value
     */
    public function setExtra(string $key, $value): void
    {
        $this->extra[$key] = $value;
    }

    /**
     * @return string[]
     */
    public function getFingerprint(): array
    {
        return $this->fingerprint;
    }

    /**
     * @param string[] $fingerprint
     */
    public function setFingerprint(array $fingerprint): void
    {
        $this->fingerprint = $fingerprint;
    }

    public function getLevel(): ?Severity
    {
        return $this->level;
    }

    public function setLevel(?Severity $level): void
    {
        $this->level = $level;
    }

    /**
     * @return array<callable(Event, EventHint): ?Event>
     */
    public function getEventProcessors(): array
    {
        return $this->eventProcessors;
    }

    /**
     * @param callable(Event, EventHint): ?Event $eventProcessor
     */
    public function addEventProcessor(callable $eventProcessor): void
    {
        $this->eventProcessors[] = $eventProcessor;
    }

    /**
     * @return Attachment[]
     */
    public function getAttachments(): array
    {
        return $this->attachments;
    }

    /**
     * @param Attachment[] $attachments
     */
    public function setAttachments(array $attachments): void
    {
        $this->attachments = $attachments;
    }

    public function addAttachment(Attachment $attachment): void
    {
        $this->attachments[] = $attachment;
    }

    public function clear(): void
    {
        $this->user = null;
        $this->userResolver = null;
        $this->level = null;
        $this->fingerprint = [];
        $this->breadcrumbs = [];
        $this->tags = [];
        $this->flags = [];
        $this->extra = [];
        $this->contexts = [];
        $this->attachments = [];
    }

    public function __clone()
    {
        if ($this->user !== null) {
            $this->user = clone $this->user;
        }
        $this->propagationContext = clone $this->propagationContext;
    }

    /**
     * Merges data of one ScopeData object into the other one. Data stored in $other will have precedence over
     * $this. It is generally assumed $this refers to the global scope while $other is the isolation scope.
     */
    public function merge(self $other): self
    {
        $merged = clone $other;
        $merged->tags = array_replace($this->tags, $other->tags);
        $merged->extra = array_replace($this->extra, $other->extra);
        $merged->contexts = array_replace($this->contexts, $other->contexts);

        if ($this->user !== null && $other->user !== null) {
            $merged->user = (clone $this->user)->merge($other->user);
        } elseif ($this->user !== null) {
            $merged->user = clone $this->user;
        }

        $merged->userResolver = $other->userResolver ?? $this->userResolver;

        $merged->level = $other->level ?? $this->level;
        $merged->fingerprint = array_merge($this->fingerprint, $other->fingerprint);
        $merged->breadcrumbs = self::mergeBreadcrumbs($this->breadcrumbs, $other->breadcrumbs);
        $merged->flags = self::mergeFlags($this->flags, $other->flags);
        $merged->attachments = array_merge($this->attachments, $other->attachments);
        $merged->eventProcessors = array_merge($this->eventProcessors, $other->eventProcessors);

        return $merged;
    }

    /**
     * @param Breadcrumb[] $globalBreadcrumbs
     * @param Breadcrumb[] $isolationBreadcrumbs
     *
     * @return Breadcrumb[]
     */
    private static function mergeBreadcrumbs(array $globalBreadcrumbs, array $isolationBreadcrumbs): array
    {
        if (empty($globalBreadcrumbs)) {
            return $isolationBreadcrumbs;
        }

        if (empty($isolationBreadcrumbs)) {
            return $globalBreadcrumbs;
        }

        // if the last global is before the first isolation, it means that no global breadcrumb was created after
        // the first isolation was written, so we can just merge them normally
        if ($globalBreadcrumbs[\count($globalBreadcrumbs) - 1]->getTimestamp() <= $isolationBreadcrumbs[0]->getTimestamp()) {
            return array_merge($globalBreadcrumbs, $isolationBreadcrumbs);
        }

        $globalCount = \count($globalBreadcrumbs);
        $isolationCount = \count($isolationBreadcrumbs);
        $globalIndex = 0;
        $isolationIndex = 0;
        $merged = [];

        // we iterate over both lists as long as both have elements. Once we reached the end of one list,
        // we can stop iterating and merge the remaining list fully
        while ($globalIndex < $globalCount && $isolationIndex < $isolationCount) {
            if ($globalBreadcrumbs[$globalIndex]->getTimestamp() <= $isolationBreadcrumbs[$isolationIndex]->getTimestamp()) {
                $merged[] = $globalBreadcrumbs[$globalIndex++];
            } else {
                $merged[] = $isolationBreadcrumbs[$isolationIndex++];
            }
        }

        return array_merge(
            $merged,
            \array_slice($globalBreadcrumbs, $globalIndex),
            \array_slice($isolationBreadcrumbs, $isolationIndex)
        );
    }

    /**
     * @param array<int, array<string, bool>> $globalFlags
     * @param array<int, array<string, bool>> $isolationFlags
     *
     * @return array<int, array<string, bool>>
     */
    private static function mergeFlags(array $globalFlags, array $isolationFlags): array
    {
        $flagsByKey = [];

        foreach (array_merge($globalFlags, $isolationFlags) as $flag) {
            $flagKey = key($flag);

            if ($flagKey === null) {
                continue;
            }

            unset($flagsByKey[$flagKey]);
            $flagsByKey[$flagKey] = current($flag);
        }

        $flagsByKey = \array_slice($flagsByKey, -Scope::MAX_FLAGS, Scope::MAX_FLAGS, true);

        $flags = [];

        foreach ($flagsByKey as $flagKey => $flagResult) {
            $flags[] = [$flagKey => $flagResult];
        }

        return $flags;
    }
}
