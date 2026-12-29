<?php

declare(strict_types=1);

namespace Sentry\Integration;

use Sentry\Attributes\AttributeBag;
use Sentry\Context\OsContext;
use Sentry\Context\RuntimeContext;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\Util\PHPVersion;

/**
 * This integration fills the event data with runtime and server OS information.
 *
 * @author Stefano Arlandini <sarlandini@alice.it>
 */
final class EnvironmentIntegration implements IntegrationInterface
{
    /**
     * {@inheritdoc}
     */
    public function setupOnce(): void
    {
        SentrySdk::getGlobalScope()->addEventProcessor(static function (Event $event): Event {
            $integration = SentrySdk::getClient()->getIntegration(self::class);

            if ($integration !== null) {
                $event->setRuntimeContext($integration->updateRuntimeContext($event->getRuntimeContext()));
                $event->setOsContext($integration->updateServerOsContext($event->getOsContext()));
            }

            return $event;
        });
    }

    /**
     * Gets the attributes that are added to every streamed span.
     *
     * @internal
     */
    public function getSpanAttributes(): AttributeBag
    {
        return AttributeBag::fromNonEmpty([
            'process.runtime.name' => 'php',
            'process.runtime.version' => PHPVersion::parseVersion(),
            'runtime.sapi' => \PHP_SAPI,
            'os.name' => \function_exists('php_uname') ? php_uname('s') : null,
        ]);
    }

    /**
     * Gets the attributes that are only added to streamed service spans.
     *
     * @internal
     */
    public function getSegmentAttributes(): AttributeBag
    {
        if (!\function_exists('php_uname')) {
            return new AttributeBag();
        }

        return AttributeBag::fromNonEmpty([
            'os.version' => php_uname('r'),
            'os.build_id' => php_uname('v'),
            'os.kernel_version' => php_uname('a'),
        ]);
    }

    private function updateRuntimeContext(?RuntimeContext $runtimeContext): RuntimeContext
    {
        if ($runtimeContext === null) {
            $runtimeContext = new RuntimeContext('php');
        }

        if ($runtimeContext->getVersion() === null) {
            $runtimeContext->setVersion(PHPVersion::parseVersion());
        }

        if ($runtimeContext->getSAPI() === null) {
            $runtimeContext->setSAPI(\PHP_SAPI);
        }

        return $runtimeContext;
    }

    private function updateServerOsContext(?OsContext $osContext): ?OsContext
    {
        if (!\function_exists('php_uname')) {
            return $osContext;
        }

        if ($osContext === null) {
            $osContext = new OsContext(php_uname('s'));
        }

        if ($osContext->getVersion() === null) {
            $osContext->setVersion(php_uname('r'));
        }

        if ($osContext->getBuild() === null) {
            $osContext->setBuild(php_uname('v'));
        }

        if ($osContext->getKernelVersion() === null) {
            $osContext->setKernelVersion(php_uname('a'));
        }

        if ($osContext->getMachineType() === null) {
            $osContext->setMachineType(php_uname('m'));
        }

        return $osContext;
    }
}
