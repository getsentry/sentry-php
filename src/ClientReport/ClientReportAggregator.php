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
     * @var self
     */
    private static $instance;

    /**
     * Nested array for local aggregation. The first key is the category and the second one is the reason.
     *
     * ```
     * [
     *  'example-category' => [
     *      'example-reason' => 10
     *   ]
     * ]
     *```
     *
     * @var array<string, array<string, int>>
     */
    private $reports = [];

    public function add(DataCategory $category, Reason $reason, int $quantity): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        $category = $category->getValue();
        $reason = $reason->getValue();
        if ($quantity <= 0) {
            $client = SentrySdk::getClient();
            $logger = $client->getOptions()->getLoggerOrNullLogger();
            $logger->debug('Dropping Client report with category={category} and reason={reason} because quantity is zero or negative ({quantity})', [
                'category' => $category,
                'reason' => $reason,
                'quantity' => $quantity,
            ]);

            return;
        }
        $this->reports[$category][$reason] = ($this->reports[$category][$reason] ?? 0) + $quantity;
    }

    /**
     * Records a discarded event in all the data categories it accounts for, e.g. a
     * transaction also discards its spans and its profile.
     */
    public function addEvent(Event $event, Reason $reason): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        switch ($event->getType()) {
            case EventType::event():
                $this->add(DataCategory::error(), $reason, 1);
                $this->addAttachments($event, $reason);
                break;
            case EventType::transaction():
                $this->add(DataCategory::transaction(), $reason, 1);
                // Relay extracts an additional span from the transaction itself
                $this->add(DataCategory::span(), $reason, \count($event->getSpans()) + 1);

                if ($event->getSdkMetadata('profile') !== null) {
                    $this->add(DataCategory::profile(), $reason, 1);
                }

                $this->addAttachments($event, $reason);
                break;
            case EventType::checkIn():
                $this->add(DataCategory::checkIn(), $reason, 1);
                break;
            case EventType::logs():
                $this->add(DataCategory::logItem(), $reason, \count($event->getLogs()));
                break;
            case EventType::metrics():
                $this->add(DataCategory::metric(), $reason, \count($event->getMetrics()));
                break;
            case EventType::profileChunk():
                $this->add(DataCategory::profileChunk(), $reason, 1);
                break;
        }
    }

    public function flush(?ClientInterface $client = null): void
    {
        if (empty($this->reports)) {
            return;
        }

        $pendingReports = $this->reports;
        $this->reports = [];

        $reports = [];
        foreach ($pendingReports as $category => $reasons) {
            foreach ($reasons as $reason => $quantity) {
                $reports[] = new DiscardedEvent($category, $reason, $quantity);
            }
        }
        $event = Event::createClientReport();
        $event->setClientReports($reports);

        $client = $client ?? SentrySdk::getClient();

        // Restore the pending reports if sending fails so they can be merged with any
        // newly recorded discards and retried on the next flush.
        try {
            $capturedEventId = $client->captureEvent($event);
        } catch (\Throwable $exception) {
            $this->restoreReports($pendingReports);

            throw $exception;
        }

        if ($capturedEventId === null) {
            $this->restoreReports($pendingReports);
        }
    }

    /**
     * @param array<string, array<string, int>> $pendingReports
     */
    private function restoreReports(array $pendingReports): void
    {
        if (empty($this->reports)) {
            $this->reports = $pendingReports;

            return;
        }

        foreach ($pendingReports as $category => $reasons) {
            foreach ($reasons as $reason => $quantity) {
                $this->reports[$category][$reason] = ($this->reports[$category][$reason] ?? 0) + $quantity;
            }
        }
    }

    private function isEnabled(): bool
    {
        return SentrySdk::getClient()->getOptions()->shouldSendClientReports();
    }

    private function addAttachments(Event $event, Reason $reason): void
    {
        $bytes = 0;

        foreach ($event->getAttachments() as $attachment) {
            $bytes += $attachment->getSize() ?? 0;
        }

        if ($bytes > 0) {
            $this->add(DataCategory::attachment(), $reason, $bytes);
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
