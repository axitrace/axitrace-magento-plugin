<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Api;

use AxiTrace\Tracking\Model\EventLog\EventLog;

/**
 * Read/write access to `axitrace_event_log` rows, the outbox of the module.
 * New rows are written by Model\Capture\Outbox.
 */
interface EventLogRepositoryInterface
{
    /**
     * Persists a changed EventLog row.
     *
     * @throws \Magento\Framework\Exception\CouldNotSaveException On persistence failure.
     */
    public function save(EventLog $row): EventLog;

    /**
     * Loads a row by event_id_hash, or returns null if not found.
     */
    public function findByEventIdHash(string $eventIdHash): ?EventLog;

    /**
     * Returns the most recent successful send (status=sent) for the StatusIndicator UI.
     */
    public function findLastSuccess(): ?EventLog;

    /**
     * Rows to send now, purchases before refunds, oldest first: every pending row, and every failed row
     * whose waiting time is over (15 minutes after the first failure, doubled each time,
     * at most 6 hours). With $everything the waiting time does not count. Rows older than 7 days are not sent any more: ad platforms
     * refuse such old purchases.
     *
     * @return EventLog[]
     */
    public function findDeliverable(int $limit, bool $everything = false): array;

    /**
     * The oldest row of the last 7 days that was not sent for longer than $minutes,
     * for the StatusIndicator UI; null when nothing is stuck.
     */
    public function findOldestStuck(int $minutes): ?EventLog;
}
