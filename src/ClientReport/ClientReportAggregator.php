<?php

declare(strict_types=1);

namespace Sentry\ClientReport;

use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventType;
use Sentry\SentrySdk;
use Sentry\Transport\DataCategory;

class ClientReportAggregator
{
    /**
     * @var self|null
     */
    private static $instance;

    /**
     * Nested map for local aggregation keyed by client, then category, then reason.
     *
     * ```
     * [
     *  'example-category' => [
     *      'example-reason' => 10
     *   ]
     * ]
     *```
     *
     * @var \WeakMap<ClientInterface, array<string, array<string, int>>>|\SplObjectStorage<ClientInterface, array<string, array<string, int>>>
     */
    private $reports;

    public function __construct()
    {
        if (class_exists(\WeakMap::class)) {
            /** @var \WeakMap<ClientInterface, array<string, array<string, int>>> $reports */
            $reports = new \WeakMap();
            $this->reports = $reports;
        } else {
            /** @var \SplObjectStorage<ClientInterface, array<string, array<string, int>>> $reports */
            $reports = new \SplObjectStorage();
            $this->reports = $reports;
        }
    }

    public function add(DataCategory $category, Reason $reason, int $quantity, ?ClientInterface $client = null): void
    {
        $client = $client ?? SentrySdk::getClient();

        if (!$this->isEnabled($client)) {
            return;
        }

        $category = $category->getValue();
        $reason = $reason->getValue();
        if ($quantity <= 0) {
            $logger = $client->getOptions()->getLoggerOrNullLogger();
            $logger->debug('Dropping Client report with category={category} and reason={reason} because quantity is zero or negative ({quantity})', [
                'category' => $category,
                'reason' => $reason,
                'quantity' => $quantity,
            ]);

            return;
        }

        $clientReports = $this->reports[$client] ?? [];
        $clientReports[$category][$reason] = ($clientReports[$category][$reason] ?? 0) + $quantity;
        $this->reports[$client] = $clientReports;
    }

    /**
     * Records a discarded event in all the data categories it accounts for, e.g. a
     * transaction also discards its spans and its profile.
     */
    public function addEvent(Event $event, Reason $reason, ?ClientInterface $client = null): void
    {
        $client = $client ?? SentrySdk::getClient();

        if (!$this->isEnabled($client)) {
            return;
        }

        switch ($event->getType()) {
            case EventType::event():
                $this->add(DataCategory::error(), $reason, 1, $client);
                $this->addAttachments($event, $reason, $client);
                break;
            case EventType::transaction():
                $this->add(DataCategory::transaction(), $reason, 1, $client);
                // Relay extracts an additional span from the transaction itself
                $this->add(DataCategory::span(), $reason, \count($event->getSpans()) + 1, $client);

                if ($event->getSdkMetadata('profile') !== null) {
                    $this->add(DataCategory::profile(), $reason, 1, $client);
                }

                $this->addAttachments($event, $reason, $client);
                break;
            case EventType::checkIn():
                $this->add(DataCategory::checkIn(), $reason, 1, $client);
                break;
            case EventType::logs():
                $this->add(DataCategory::logItem(), $reason, \count($event->getLogs()), $client);
                break;
            case EventType::metrics():
                $this->add(DataCategory::metric(), $reason, \count($event->getMetrics()), $client);
                break;
            case EventType::spans():
                $this->add(DataCategory::span(), $reason, \count($event->getStreamedSpans()), $client);
                break;
            case EventType::profileChunk():
                $this->add(DataCategory::profileChunk(), $reason, 1, $client);
                break;
        }
    }

    public function flush(?ClientInterface $client = null): void
    {
        $client = $client ?? SentrySdk::getClient();
        $pendingReports = $this->reports[$client] ?? [];

        if (empty($pendingReports)) {
            return;
        }

        unset($this->reports[$client]);

        if (!$this->isEnabled($client)) {
            return;
        }

        $reports = [];
        foreach ($pendingReports as $category => $reasons) {
            foreach ($reasons as $reason => $quantity) {
                $reports[] = new DiscardedEvent($category, $reason, $quantity);
            }
        }
        $event = Event::createClientReport();
        $event->setClientReports($reports);

        // Restore the pending reports if sending fails so they can be merged with any
        // newly recorded discards and retried on the next flush.
        try {
            $capturedEventId = $client->captureEvent($event);
        } catch (\Throwable $exception) {
            $this->restoreReports($client, $pendingReports);

            throw $exception;
        }

        if ($capturedEventId === null) {
            $this->restoreReports($client, $pendingReports);
        }
    }

    /**
     * @param array<string, array<string, int>> $pendingReports
     */
    private function restoreReports(ClientInterface $client, array $pendingReports): void
    {
        $clientReports = $this->reports[$client] ?? [];

        if (empty($clientReports)) {
            $this->reports[$client] = $pendingReports;

            return;
        }

        foreach ($pendingReports as $category => $reasons) {
            foreach ($reasons as $reason => $quantity) {
                $clientReports[$category][$reason] = ($clientReports[$category][$reason] ?? 0) + $quantity;
            }
        }

        $this->reports[$client] = $clientReports;
    }

    private function isEnabled(ClientInterface $client): bool
    {
        return $client->getOptions()->shouldSendClientReports();
    }

    private function addAttachments(Event $event, Reason $reason, ClientInterface $client): void
    {
        $bytes = 0;

        foreach ($event->getAttachments() as $attachment) {
            $bytes += $attachment->getSize() ?? 0;
        }

        if ($bytes > 0) {
            $this->add(DataCategory::attachment(), $reason, $bytes, $client);
        }
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }
}
