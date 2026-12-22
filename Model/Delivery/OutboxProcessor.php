<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Delivery;

use AxiTrace\Tracking\Api\EventLogRepositoryInterface;
use AxiTrace\Tracking\Exception\IngestionUnreachableException;
use AxiTrace\Tracking\Model\EventLog\EventLog;
use AxiTrace\Tracking\Model\Refund\RefundSender;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends the recorded purchases, refunds and cancellations (cron `axitrace_deliver`,
 * every minute, and `bin/magento axitrace:retry-failed`).
 *
 * A run is bounded: MAX_ROWS rows, TIME_BUDGET_SECONDS, and it stops at the first sign
 * that AxiTrace is not answering, so an outage costs the shop's cron one request
 * timeout per minute. The rows stay in the table and are sent once AxiTrace answers.
 */
class OutboxProcessor
{
    private const MAX_ROWS            = 200;
    private const MAX_ROWS_BY_HAND    = 10000;
    private const TIME_BUDGET_SECONDS = 40;
    private const LOCK_NAME           = 'axitrace_outbox';

    public function __construct(
        private readonly EventLogRepositoryInterface $eventLogRepo,
        private readonly PurchaseSender $purchaseSender,
        private readonly RefundSender $refundSender,
        private readonly LockManagerInterface $lockManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param bool $everything Started by hand: also rows whose waiting time is not over,
     *                         and without a time limit.
     *
     * @return int|null How many rows were sent; null when another run is still going.
     */
    public function run(bool $everything = false): ?int
    {
        if (!$this->lockManager->lock(self::LOCK_NAME, 0)) {
            return null;
        }

        try {
            return $this->deliverRows($everything);
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
    }

    private function deliverRows(bool $everything): int
    {
        $startedAt = hrtime(true);
        $sent = 0;

        $limit = $everything ? self::MAX_ROWS_BY_HAND : self::MAX_ROWS;
        foreach ($this->eventLogRepo->findDeliverable($limit, $everything) as $row) {
            if (!$everything && (hrtime(true) - $startedAt) / 1e9 > self::TIME_BUDGET_SECONDS) {
                break;
            }

            try {
                $this->claim($row);
                $outcome = $this->deliver($row);
                $sent += $outcome->sent ? 1 : 0;
                $this->apply($row, $outcome);
            } catch (\Throwable $e) {
                $this->markFailed($row, $e);
                if ($e instanceof IngestionUnreachableException && $e->isOutage()) {
                    break;
                }
            }
        }

        return $sent;
    }

    /**
     * Counts the attempt before it is made. An error PHP cannot catch (out of memory while
     * another extension loads the order) ends the process here: without this the same row
     * would be first again every minute, and nothing behind it would ever be sent.
     */
    private function claim(EventLog $row): void
    {
        $row->setData('status', EventLog::STATUS_FAILED);
        $row->setData('attempts', (int) $row->getData('attempts') + 1);
        $row->setData('last_error', 'Sending started and did not finish.');
        $this->eventLogRepo->save($row);
    }

    private function deliver(EventLog $row): DeliveryOutcome
    {
        return $row->creditmemoId() !== null || $row->isCancellation()
            ? $this->refundSender->deliver($row)
            : $this->purchaseSender->deliver($row);
    }

    private function apply(EventLog $row, DeliveryOutcome $outcome): void
    {
        if ($outcome->waiting) {
            $row->setData('status', EventLog::STATUS_PENDING);
            $row->setData('attempts', max(0, (int) $row->getData('attempts') - 1));
            $row->setData('last_error', null);
            $this->eventLogRepo->save($row);

            return;
        }

        $row->setData('status', $outcome->sent ? EventLog::STATUS_SENT : EventLog::STATUS_SKIPPED);
        $row->setData('last_error', $outcome->note);
        if ($outcome->sent) {
            $row->setData('payload_size_bytes', $outcome->payloadBytes);
            $row->setData('sent_at', gmdate('Y-m-d H:i:s'));
        }

        $this->eventLogRepo->save($row);
    }

    private function markFailed(EventLog $row, \Throwable $failure): void
    {
        $attempts = (int) $row->getData('attempts');
        $this->logger->critical(
            'AxiTrace: sending ' . (string) $row->getData('state_at_send') . ' of order '
            . (string) $row->getData('increment_id') . ' failed (attempt ' . $attempts . '): ' . $failure::class . ': ' . $failure->getMessage(),
            ['exception' => $failure]
        );

        $row->setData('status', EventLog::STATUS_FAILED);
        $row->setData('last_error', mb_substr($failure->getMessage(), 0, 500));

        try {
            $this->eventLogRepo->save($row);
        } catch (\Throwable $e) {
            $this->logger->critical(
                'AxiTrace: the failure could not be stored in ' . EventLog::TABLE . ': ' . $e::class . ': ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }
}
