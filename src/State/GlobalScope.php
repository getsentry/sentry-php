<?php

declare(strict_types=1);

namespace Sentry\State;

use Sentry\UserDataBag;

/**
 * The scope holds data that should implicitly be sent with Sentry events. It
 * can hold context data, extra parameters, level overrides, fingerprints etc.
 */
class GlobalScope extends MutableScope
{
    /**
     * @internal
     */
    public function merge(IsolationScope $scope): MergedScope
    {
        return new MergedScope($this->scopeData->merge($scope->scopeData), $scope->getSpan(), $scope->getStreamedSpan());
    }

    /**
     * Gets the user of the merged scopes. It is cheaper than merging the scopes
     * if this scope has no user, which is the common case.
     *
     * @internal
     */
    public function getMergedUser(IsolationScope $scope): ?UserDataBag
    {
        if (!$this->scopeData->hasUser()) {
            return $scope->scopeData->getUser();
        }

        return $this->merge($scope)->getUser();
    }
}
