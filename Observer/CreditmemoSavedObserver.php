<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Observer;

use AxiTrace\Tracking\Model\Capture\OrderCapture;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\CreditmemoInterface;

/**
 * sales_order_creditmemo_save_after: queues the refund.
 *
 * MUST NOT throw: an exception here would break the shop's own save. OrderCapture comes
 * as a generated proxy (etc/di.xml), so nothing of it is built outside the guard.
 */
class CreditmemoSavedObserver implements ObserverInterface
{
    public function __construct(
        private readonly OrderCapture $capture,
        private readonly FailureGuard $guard,
    ) {
    }

    public function execute(Observer $observer): void
    {
        $this->guard->run('refund capture', function () use ($observer): void {
            $creditmemo = $observer->getEvent()->getData('creditmemo');
            if ($creditmemo instanceof CreditmemoInterface) {
                $this->capture->refunded($creditmemo);
            }
        });
    }
}
