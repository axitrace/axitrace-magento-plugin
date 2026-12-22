<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Capture;

use AxiTrace\Tracking\Model\EventId\UuidV5Generator;
use AxiTrace\Tracking\Model\EventLog\EventLog;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;

/**
 * Records what has to be sent to AxiTrace in `axitrace_event_log`; the cron job
 * `axitrace_deliver` sends it. The shopper's request writes one row and never talks
 * to AxiTrace.
 *
 * Every write is one INSERT IGNORE ... SELECT from the shop's own committed rows:
 * the UNIQUE key on event_id_hash makes a repeat a no-op, and an order that was
 * rolled back or does not exist produces nothing. Each method returns whether the
 * shop's row was there.
 */
class Outbox
{
    /** Order states in which an order counts as a purchase. */
    public const PURCHASE_STATES = [Order::STATE_PROCESSING, Order::STATE_COMPLETE];

    private const LOCK_WAIT_SECONDS = 2;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly UuidV5Generator $uuidGenerator,
    ) {
    }

    public function recordPurchase(int $orderId, string $incrementId): bool
    {
        $select = $this->orderSelect($orderId, new \Zend_Db_Expr('o.state'), $this->uuidGenerator->forOrder($incrementId))
            ->where('o.state IN (?)', self::PURCHASE_STATES);

        return $this->insert($select);
    }

    public function recordCancellation(int $orderId): bool
    {
        $select = $this->orderSelect(
            $orderId,
            $this->literal(EventLog::KIND_CANCELLATION),
            $this->uuidGenerator->forCancellation($orderId)
        )->where('o.total_canceled > 0');

        return $this->insert($select);
    }

    public function recordCreditmemo(int $creditmemoId): bool
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['c' => $this->resource->getTableName('sales_creditmemo')], [])
            ->join(['o' => $this->resource->getTableName('sales_order')], 'o.entity_id = c.order_id', [])
            ->columns($this->columns(
                $this->literal(EventLog::KIND_CREDITMEMO_PREFIX . $creditmemoId),
                $this->uuidGenerator->forCreditmemo($creditmemoId)
            ))
            ->where('c.entity_id = ?', $creditmemoId)
            ->where('c.state IS NULL OR c.state != ?', Creditmemo::STATE_CANCELED);

        return $this->insert($select);
    }

    private function orderSelect(int $orderId, \Zend_Db_Expr $kind, string $eventId): Select
    {
        return $this->resource->getConnection()->select()
            ->from(['o' => $this->resource->getTableName('sales_order')], [])
            ->columns($this->columns($kind, $eventId))
            ->where('o.entity_id = ?', $orderId);
    }

    /**
     * @return array<string, \Zend_Db_Expr>
     */
    private function columns(\Zend_Db_Expr $kind, string $eventId): array
    {
        return [
            'order_id'      => new \Zend_Db_Expr('o.entity_id'),
            'increment_id'  => new \Zend_Db_Expr('o.increment_id'),
            'state_at_send' => $kind,
            'event_id_hash' => $this->literal($eventId),
            'status'        => $this->literal(EventLog::STATUS_PENDING),
        ];
    }

    private function literal(string $value): \Zend_Db_Expr
    {
        return new \Zend_Db_Expr($this->resource->getConnection()->quote($value));
    }

    private function insert(Select $select): bool
    {
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow($select);
        if ($row === false) {
            return false;
        }

        // Runs in the shopper's request: when another process holds the order's row, give
        // up after seconds, not after the database's 50. The reconciler records it later.
        $lockWait = (int) $connection->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        $connection->query('SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_WAIT_SECONDS);
        try {
            $inserted = $connection->query($connection->insertFromSelect(
                $select,
                $this->resource->getTableName(EventLog::TABLE),
                ['order_id', 'increment_id', 'state_at_send', 'event_id_hash', 'status'],
                AdapterInterface::INSERT_IGNORE
            ))->rowCount();
        } finally {
            $connection->query('SET SESSION innodb_lock_wait_timeout = ' . $lockWait);
        }

        if ($inserted === 0) {
            $this->assertSameOrder($row);
        }

        return true;
    }

    /**
     * Magento keeps order numbers unique per store only, and the event id is made of the
     * order number: a second order with the same number cannot be reported.
     *
     * @param array<string, mixed> $row
     */
    private function assertSameOrder(array $row): void
    {
        $connection = $this->resource->getConnection();
        $recorded = $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName(EventLog::TABLE), ['order_id'])
                ->where('event_id_hash = ?', $row['event_id_hash'])
        );
        if ($recorded !== false && (int) $recorded !== (int) $row['order_id']) {
            throw new \RuntimeException(
                'Orders ' . $recorded . ' and ' . $row['order_id'] . ' (entity ids) have the same number '
                . $row['increment_id'] . '. AxiTrace reports the first one only.'
            );
        }
    }
}
