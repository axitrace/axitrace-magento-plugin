<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\EventLog\ResourceModel;

use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * Resource model for `axitrace_event_log`.
 *
 * The `event_id_hash` column has a UNIQUE constraint at the DB level — duplicate
 * inserts (e.g. from an observer double-fire) are ignored by Model\Capture\Outbox.
 */
class EventLog extends AbstractDb
{
    protected function _construct(): void
    {
        $this->_init(\AxiTrace\Tracking\Model\EventLog\EventLog::TABLE, 'entity_id');
    }

    /**
     * The database sets `updated_at`, and the waiting time between two attempts counts
     * from it. A row read from a collection carries the old value: written back, it would
     * stop the clock, and every attempt would be used up within hours.
     */
    protected function _beforeSave(AbstractModel $object)
    {
        $object->unsetData('updated_at');

        return parent::_beforeSave($object);
    }
}
