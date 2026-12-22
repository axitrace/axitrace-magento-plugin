<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Capture;

use AxiTrace\Tracking\Model\Config\ModuleConfig;
use AxiTrace\Tracking\Model\EventLog\EventLog;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Finds paid orders, credit memos and cancellations that were never recorded and records them (cron
 * `axitrace_reconcile`, every 15 minutes): a capture that failed - the table was
 * missing until setup:upgrade, the database refused the write, the request died -
 * costs a delay, not the purchase or the refund.
 *
 * Only orders placed while tracking was on for their store count: the flag
 * FLAG_CODE keeps, per store, since when it is on without a break. Orders from before
 * the installation, or from a period when the merchant had tracking off, are never
 * reported.
 */
class OutboxReconciler
{
    public const FLAG_CODE = 'axitrace_tracking_since';

    private const MAX_ROWS = 200;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $storeManager,
        private readonly ModuleConfig $config,
        private readonly Outbox $outbox,
        private readonly FlagManager $flagManager,
        private readonly FailureGuard $guard,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return int How many missing events were recorded.
     */
    public function run(): int
    {
        $recovered = 0;
        foreach ($this->trackingSince() as $storeId => $since) {
            foreach ($this->missingPurchases($storeId, $since) as $orderId => $incrementId) {
                $recovered += $this->record(
                    'the purchase of order ' . $incrementId,
                    fn (): bool => $this->outbox->recordPurchase((int) $orderId, (string) $incrementId)
                );
            }
            if ($this->config->getSecretKey($storeId) === '' && !$this->config->hasUnreadableKey($storeId)) {
                continue;
            }
            foreach ($this->missingCreditmemos($storeId, $since) as $creditmemoId) {
                $recovered += $this->record(
                    'credit memo ' . $creditmemoId,
                    fn (): bool => $this->outbox->recordCreditmemo((int) $creditmemoId)
                );
            }
            foreach ($this->missingCancellations($storeId, $since) as $orderId) {
                $recovered += $this->record(
                    'the cancellation of order id ' . $orderId,
                    fn (): bool => $this->outbox->recordCancellation((int) $orderId)
                );
            }
        }

        if ($recovered > 0) {
            $this->logger->warning(
                'AxiTrace: ' . $recovered . ' paid or refunded order(s) had not been recorded when they were saved'
                . ' and are sent now.'
            );
        }

        return $recovered;
    }

    /**
     * Since when each store view reports purchases. Saved before anything else is done, so
     * an error on one order cannot move the date.
     *
     * @return array<int, string>
     */
    private function trackingSince(): array
    {
        $stored = $this->flagManager->getFlagData(self::FLAG_CODE);
        $stored = is_array($stored) ? $stored : [];
        $since = [];

        foreach ($this->storeManager->getStores(false) as $store) {
            $storeId = (int) $store->getId();
            if ($this->config->isPurchaseTrackingEnabled($storeId)
                && ($this->config->getWorkspacePublicKey($storeId) !== '' || $this->config->isPublicKeyUnreadable($storeId))
            ) {
                $since[$storeId] = is_string($stored[$storeId] ?? null) ? $stored[$storeId] : gmdate('Y-m-d H:i:s');
            }
        }
        if ($since !== $stored) {
            $this->flagManager->saveFlag(self::FLAG_CODE, $since);
        }

        return $since;
    }

    /**
     * @param callable(): bool $work
     */
    private function record(string $what, callable $work): int
    {
        return $this->guard->run('recording ' . $what, $work, false) ? 1 : 0;
    }

    /**
     * @return array<int|string, string> Increment id by order id.
     */
    private function missingPurchases(int $storeId, string $since): array
    {
        $select = $this->recent('sales_order', ['entity_id', 'increment_id'], $storeId, $since)
            ->where('d.state IN (?)', Outbox::PURCHASE_STATES);

        $connection = $this->resource->getConnection();
        $missing = $connection->fetchPairs($this->notRecorded($select, 'd.entity_id', $this->purchaseKinds()));
        if ($missing === []) {
            return [];
        }

        // A number another order already uses in the log cannot be reported a second time
        // (see Outbox); it was logged when that order was saved.
        $taken = $connection->fetchCol(
            $connection->select()
                ->from($this->resource->getTableName(EventLog::TABLE), ['increment_id'])
                ->where('increment_id IN (?)', array_values($missing))
                ->where('state_at_send IN (?)', Outbox::PURCHASE_STATES)
        );

        return array_diff($missing, $taken);
    }

    /**
     * @return list<string>
     */
    private function missingCreditmemos(int $storeId, string $since): array
    {
        $select = $this->recent('sales_creditmemo', ['entity_id'], $storeId, $since)
            ->where('d.state IS NULL OR d.state != ?', Creditmemo::STATE_CANCELED);
        $kind = "l.state_at_send = CONCAT('" . EventLog::KIND_CREDITMEMO_PREFIX . "', d.entity_id)";

        return $this->ofReportedOrders($this->notRecorded($select, 'd.order_id', $kind), 'd.order_id');
    }

    /**
     * @return list<string>
     */
    private function missingCancellations(int $storeId, string $since): array
    {
        $select = $this->recent('sales_order', ['entity_id'], $storeId, $since)->where('d.total_canceled > 0');
        $kind = "l.state_at_send = '" . EventLog::KIND_CANCELLATION . "'";

        return $this->ofReportedOrders($this->notRecorded($select, 'd.entity_id', $kind), 'd.entity_id');
    }

    /**
     * Documents of one store view saved in the last 3 days, but not in the last 5 minutes:
     * the request that saved them may still be recording them itself.
     *
     * @param list<string> $columns
     */
    private function recent(string $table, array $columns, int $storeId, string $since): Select
    {
        return $this->resource->getConnection()->select()
            ->from(['d' => $this->resource->getTableName($table)], $columns)
            ->where('d.store_id = ?', $storeId)
            ->where('d.created_at >= ?', $since)
            ->where('d.updated_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)')
            ->where('d.updated_at <= DATE_SUB(NOW(), INTERVAL 5 MINUTE)')
            ->order('d.entity_id DESC')
            ->limit(self::MAX_ROWS);
    }

    private function notRecorded(Select $select, string $orderColumn, string $kind): Select
    {
        return $select
            ->joinLeft(
                ['l' => $this->resource->getTableName(EventLog::TABLE)],
                'l.order_id = ' . $orderColumn . ' AND ' . $kind,
                []
            )
            ->where('l.entity_id IS NULL');
    }

    /**
     * Only of orders reported as a purchase: there is nothing to take back from the others.
     *
     * @return list<string>
     */
    private function ofReportedOrders(Select $select, string $orderColumn): array
    {
        $select->join(
            ['p' => $this->resource->getTableName(EventLog::TABLE)],
            'p.order_id = ' . $orderColumn . ' AND ' . str_replace('l.', 'p.', $this->purchaseKinds()),
            []
        );

        return $this->resource->getConnection()->fetchCol($select);
    }

    private function purchaseKinds(): string
    {
        return $this->resource->getConnection()->quoteInto('l.state_at_send IN (?)', Outbox::PURCHASE_STATES);
    }
}
