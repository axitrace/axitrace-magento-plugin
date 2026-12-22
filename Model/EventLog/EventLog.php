<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\EventLog;

use Magento\Framework\Model\AbstractModel;

/**
 * AxiTrace event-log entity backing the `axitrace_event_log` table.
 *
 * One row per purchase, credit memo or cancellation that has to reach AxiTrace.
 * Lifecycle:
 *   - Model\Capture\Outbox inserts the row with status=pending after the order,
 *     credit memo or cancellation is committed.
 *   - The cron job `axitrace_deliver` (Model\Delivery\OutboxProcessor) sends pending
 *     rows and failed rows whose next attempt is due, and marks them sent, failed or
 *     skipped.
 *
 * `state_at_send` says what the row reports: the order state ("processing",
 * "complete") for a purchase, KIND_CREDITMEMO_PREFIX + id, or KIND_CANCELLATION.
 *
 * @method int|null    getOrderId()
 * @method $this       setOrderId(int $orderId)
 * @method string|null getIncrementId()
 * @method $this       setIncrementId(string $incrementId)
 * @method string|null getStateAtSend()
 * @method $this       setStateAtSend(string $state)
 * @method string|null getEventIdHash()
 * @method $this       setEventIdHash(string $hash)
 * @method int|null    getPayloadSizeBytes()
 * @method $this       setPayloadSizeBytes(int $size)
 * @method string|null getStatus()
 * @method $this       setStatus(string $status)
 * @method int|null    getAttempts()
 * @method $this       setAttempts(int $attempts)
 * @method string|null getLastError()
 * @method $this       setLastError(?string $lastError)
 * @method string|null getSentAt()
 * @method $this       setSentAt(?string $sentAt)
 * @method string|null getCreatedAt()
 * @method string|null getUpdatedAt()
 */
class EventLog extends AbstractModel
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT    = 'sent';
    public const STATUS_FAILED  = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    public const TABLE = 'axitrace_event_log';

    public const KIND_CREDITMEMO_PREFIX = 'creditmemo:';
    public const KIND_CANCELLATION      = 'cancellation';

    protected $_eventPrefix = 'axitrace_event_log';

    public function isCancellation(): bool
    {
        return (string) $this->getData('state_at_send') === self::KIND_CANCELLATION;
    }

    /**
     * The credit memo this row reports, or null for a purchase or a cancellation.
     */
    public function creditmemoId(): ?int
    {
        $kind = (string) $this->getData('state_at_send');

        return str_starts_with($kind, self::KIND_CREDITMEMO_PREFIX)
            ? (int) substr($kind, strlen(self::KIND_CREDITMEMO_PREFIX))
            : null;
    }

    protected function _construct(): void
    {
        $this->_init(\AxiTrace\Tracking\Model\EventLog\ResourceModel\EventLog::class);
    }
}
