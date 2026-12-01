<?php

declare(strict_types=1);

namespace Sentry\Profiling;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sentry\ClientReport\ClientReportAggregator;
use Sentry\ClientReport\Reason;
use Sentry\Context\OsContext;
use Sentry\Context\RuntimeContext;
use Sentry\Event;
use Sentry\EventId;
use Sentry\Options;
use Sentry\Transport\DataCategory;
use Sentry\Util\SentryUid;

/**
 * Type definition of the Sentry profile format.
 * All fields are none otpional.
 *
 * @see https://develop.sentry.dev/sdk/sample-format/
 *
 * @phpstan-import-type ExcimerLogStackEntry from ExcimerLogConverter
 *
 * @phpstan-type SentryProfileFrame array{
 *     abs_path: string,
 *     filename: string,
 *     function: string,
 *     module: string|null,
 *     lineno: int|null,
 * }
 * @phpstan-type SentryProfile array{
 *    device: array{
 *        architecture: string,
 *    },
 *    event_id: string,
 *    os: array{
 *       name: string,
 *       version: string,
 *       build_number: string,
 *    },
 *    platform: 'php',
 *    release: string,
 *    environment: string,
 *    runtime: array{
 *        name: string,
 *        version: string,
 *    },
 *    timestamp: string,
 *    transaction: array{
 *        id: string,
 *        name: string,
 *        trace_id: string,
 *        active_thread_id: string,
 *    },
 *    version: string,
 *    profile: array{
 *        frames: array<int, SentryProfileFrame>,
 *        samples: array<int, array{
 *            elapsed_since_start_ns: int,
 *            stack_id: int,
 *            thread_id: string,
 *        }>,
 *        stacks: array<int, array<int, int>>,
 *    },
 * }
 */
final class Profile
{
    /**
     * @var string The version of the profile format
     */
    private const VERSION = '1';

    /**
     * @var string The thread ID
     */
    private const THREAD_ID = '0';

    /**
     * @var int The minimum number of samples required for a profile
     */
    private const MIN_SAMPLE_COUNT = 2;

    /**
     * @var int The maximum duration of a profile in seconds
     */
    private const MAX_PROFILE_DURATION = 30;

    /**
     * @var float The start time of the profile as a Unix timestamp with microseconds
     */
    private $startTimeStamp;

    /**
     * @var \ExcimerLog|array<int, ExcimerLogStackEntry>|null The data of the profile
     */
    private $excimerLog;

    /**
     * @var EventId|null The event ID of the profile
     */
    private $eventId;

    /**
     * @var Options|null
     */
    private $options;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(?Options $options = null)
    {
        $this->options = $options;
        $this->logger = $options !== null ? $options->getLoggerOrNullLogger() : new NullLogger();
    }

    public function setStartTimeStamp(float $startTimeStamp): void
    {
        $this->startTimeStamp = $startTimeStamp;
    }

    /**
     * Entry timestamps are offsets in seconds from the profile's start timestamp.
     *
     * @param \ExcimerLog|array<int, ExcimerLogStackEntry> $excimerLog
     */
    public function setExcimerLog($excimerLog): void
    {
        $this->excimerLog = $excimerLog;
    }

    /**
     * @internal
     */
    public function setEventId(EventId $eventId): void
    {
        $this->eventId = $eventId;
    }

    /**
     * @return SentryProfile|null
     *
     * @internal
     */
    public function getFormattedData(Event $event): ?array
    {
        $excimerLog = $this->excimerLog;
        if ($excimerLog === null || ($sampleCount = $this->getSampleCount($excimerLog)) < self::MIN_SAMPLE_COUNT) {
            $this->logger->warning('The profile does not contain enough samples, the profile will be discarded.');

            ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::insufficientData(), 1);

            return null;
        }

        $osContext = $event->getOsContext();
        if (!$this->validateOsContext($osContext)) {
            $this->logger->warning('The OS context is not missing or invalid, the profile will be discarded.');

            ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::insufficientData(), 1);

            return null;
        }

        $runtimeContext = $event->getRuntimeContext();
        if (!$this->validateRuntimeContext($runtimeContext)) {
            $this->logger->warning('The runtime context is not missing or invalid, the profile will be discarded.');

            ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::insufficientData(), 1);

            return null;
        }

        if (!$this->validateEvent($event)) {
            $this->logger->warning('The event is missing a transaction and/or trace ID, the profile will be discarded.');

            ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::insufficientData(), 1);

            return null;
        }

        $duration = $this->getLastSampleTimestamp($excimerLog, $sampleCount);
        if (!$this->validateMaxDuration($duration)) {
            $this->logger->warning(\sprintf('The profile is %ss which is longer than the allowed %ss, the profile will be discarded.', $duration, self::MAX_PROFILE_DURATION));

            ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::invalid(), 1);

            return null;
        }

        $startTime = \DateTime::createFromFormat('U.u', number_format($this->startTimeStamp, 4, '.', ''), new \DateTimeZone('UTC'));
        if ($startTime === false) {
            $this->logger->warning(\sprintf('The start time (%s) of the profile is not valid, the profile will be discarded.', $this->startTimeStamp));

            ClientReportAggregator::getInstance()->add(DataCategory::profile(), Reason::invalid(), 1);

            return null;
        }

        $profileData = ExcimerLogConverter::convert($excimerLog, $this->options);

        $frames = [];

        foreach ($profileData->getFrames() as $frame) {
            $frames[] = [
                'filename' => $frame->getFilename(),
                'abs_path' => $frame->getAbsPath(),
                'module' => $frame->getModule(),
                'function' => $frame->getFunction(),
                'lineno' => $frame->getLineno(),
            ];
        }

        $samples = [];

        foreach ($profileData->getSamples() as $sample) {
            $samples[] = [
                'stack_id' => $sample->getStackId(),
                'thread_id' => self::THREAD_ID,
                'elapsed_since_start_ns' => (int) round($sample->getTimestamp() * 1e+9),
            ];
        }

        return [
            'device' => [
                'architecture' => $osContext->getMachineType(),
            ],
            'event_id' => $this->eventId ? (string) $this->eventId : SentryUid::generate(),
            'os' => [
                'name' => $osContext->getName(),
                'version' => $osContext->getVersion(),
                'build_number' => $osContext->getBuild() ?? '',
            ],
            'platform' => 'php',
            'release' => $event->getRelease() ?? '',
            'environment' => $event->getEnvironment() ?? Event::DEFAULT_ENVIRONMENT,
            'runtime' => [
                'name' => $runtimeContext->getName(),
                'sapi' => $runtimeContext->getSAPI(),
                'version' => $runtimeContext->getVersion(),
            ],
            'timestamp' => $startTime->format(\DATE_RFC3339_EXTENDED),
            'transaction' => [
                'id' => (string) $event->getId(),
                'name' => $event->getTransaction(),
                'trace_id' => $event->getTraceId(),
                'active_thread_id' => self::THREAD_ID,
            ],
            'version' => self::VERSION,
            'profile' => [
                'frames' => $frames,
                'samples' => $samples,
                'stacks' => $profileData->getStacks(),
            ],
        ];
    }

    /**
     * @param \ExcimerLog|array<int, ExcimerLogStackEntry> $excimerLog
     */
    private function getSampleCount($excimerLog): int
    {
        if (\is_array($excimerLog)) {
            return \count($excimerLog);
        }

        return $excimerLog->count();
    }

    /**
     * Returns the offset in seconds of the last sample from the start of the profile.
     * Requires a log with at least one sample.
     *
     * @param \ExcimerLog|array<int, ExcimerLogStackEntry> $excimerLog
     */
    private function getLastSampleTimestamp($excimerLog, int $sampleCount): float
    {
        if (\is_array($excimerLog)) {
            if (\PHP_VERSION_ID >= 70300) {
                $lastKey = array_key_last($excimerLog);

                return $lastKey !== null ? $excimerLog[$lastKey]['timestamp'] : 0.0;
            }

            $lastSamples = \array_slice($excimerLog, -1);

            return isset($lastSamples[0]) ? $lastSamples[0]['timestamp'] : 0.0;
        }

        $lastEntry = $excimerLog->offsetGet($sampleCount - 1);

        return $lastEntry !== null ? $lastEntry->getTimestamp() : 0.0;
    }

    private function validateMaxDuration(float $duration): bool
    {
        if ($duration > self::MAX_PROFILE_DURATION) {
            return false;
        }

        return true;
    }

    /**
     * @phpstan-assert-if-true OsContext $osContext
     * @phpstan-assert-if-true !null $osContext->getVersion()
     * @phpstan-assert-if-true !null $osContext->getMachineType()
     */
    private function validateOsContext(?OsContext $osContext): bool
    {
        if ($osContext === null) {
            return false;
        }

        if ($osContext->getVersion() === null) {
            return false;
        }

        if ($osContext->getMachineType() === null) {
            return false;
        }

        return true;
    }

    /**
     * @phpstan-assert-if-true RuntimeContext $runtimeContext
     * @phpstan-assert-if-true !null $runtimeContext->getVersion()
     */
    private function validateRuntimeContext(?RuntimeContext $runtimeContext): bool
    {
        if ($runtimeContext === null) {
            return false;
        }

        if ($runtimeContext->getVersion() === null) {
            return false;
        }

        return true;
    }

    /**
     * @phpstan-assert-if-true !null $event->getTransaction()
     * @phpstan-assert-if-true !null $event->getTraceId()
     */
    private function validateEvent(Event $event): bool
    {
        if ($event->getTransaction() === null) {
            return false;
        }

        if ($event->getTraceId() === null) {
            return false;
        }

        return true;
    }
}
