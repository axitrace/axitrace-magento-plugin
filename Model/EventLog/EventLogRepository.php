<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\EventLog;

use AxiTrace\Tracking\Api\EventLogRepositoryInterface;
use AxiTrace\Tracking\Model\EventLog\ResourceModel\Collection as EventLogCollection;
use AxiTrace\Tracking\Model\EventLog\ResourceModel\CollectionFactory;
use AxiTrace\Tracking\Model\EventLog\ResourceModel\EventLog as EventLogResource;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Phrase;

/**
 * Default implementation of {@see EventLogRepositoryInterface}.
 *
 * Holds the queries of the delivery cron and of the admin status indicator.
 */
class EventLogRepository implements EventLogRepositoryInterface
{
    private const FIRST_WAIT_MINUTES = 15;
    private const MAX_WAIT_MINUTES   = 360;
    private const MAX_AGE_DAYS       = 7;

    public function __construct(
        private readonly EventLogFactory $factory,
        private readonly EventLogResource $resource,
        private readonly CollectionFactory $collectionFactory,
    ) {
    }

    public function save(EventLog $row): EventLog
    {
        try {
            $this->resource->save($row);
            return $row;
        } catch (\Exception $e) {
            throw new CouldNotSaveException(new Phrase('Failed to save AxiTrace event log row.'), $e);
        }
    }

    public function findByEventIdHash(string $eventIdHash): ?EventLog
    {
        $row = $this->factory->create();
        $this->resource->load($row, $eventIdHash, 'event_id_hash');

        return $row->getId() !== null ? $row : null;
    }

    public function findLastSuccess(): ?EventLog
    {
        /** @var EventLogCollection $collection */
        $collection = $this->collectionFactory->create();
        $collection
            ->addFieldToFilter('status', EventLog::STATUS_SENT)
            ->setOrder('entity_id', 'DESC')
            ->setPageSize(1);

        $first = $collection->getFirstItem();
        return $first->getId() !== null ? $first : null;
    }

    /**
     * @return EventLog[]
     */
    public function findDeliverable(int $limit, bool $everything = false): array
    {
        $due = $everything
            ? ''
            : ' AND updated_at <= DATE_SUB(NOW(), INTERVAL LEAST(' . self::MAX_WAIT_MINUTES . ', '
                . self::FIRST_WAIT_MINUTES . ' * POW(2, GREATEST(attempts, 1) - 1)) MINUTE)';

        /** @var EventLogCollection $collection */
        $collection = $this->collectionFactory->create();
        $collection->getSelect()
            ->where(
                "status = '" . EventLog::STATUS_PENDING . "' OR (status = '" . EventLog::STATUS_FAILED . "'"
                . $due . ')'
            )
            ->where('created_at >= DATE_SUB(NOW(), INTERVAL ' . self::MAX_AGE_DAYS . ' DAY)');
        // Purchases first: a refund waits for its purchase and must not hold others back.
        $collection->getSelect()->order(new \Zend_Db_Expr(
            "state_at_send = '" . EventLog::KIND_CANCELLATION . "' OR state_at_send LIKE '"
            . EventLog::KIND_CREDITMEMO_PREFIX . "%'"
        ));
        $collection->setOrder('entity_id', 'ASC')->setPageSize($limit);

        return array_values($collection->getItems());
    }

    public function findOldestStuck(int $minutes): ?EventLog
    {
        /** @var EventLogCollection $collection */
        $collection = $this->collectionFactory->create();
        $collection->getSelect()
            ->where('status IN (?)', [EventLog::STATUS_PENDING, EventLog::STATUS_FAILED])
            ->where('created_at >= DATE_SUB(NOW(), INTERVAL ' . self::MAX_AGE_DAYS . ' DAY)')
            ->where('created_at <= DATE_SUB(NOW(), INTERVAL ' . $minutes . ' MINUTE)');
        $collection->setOrder('entity_id', 'ASC')->setPageSize(1);

        $first = $collection->getFirstItem();

        return $first->getId() !== null ? $first : null;
    }
}
