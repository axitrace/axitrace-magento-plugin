<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Observer;

use AxiTrace\Tracking\Model\Capture\OrderCapture;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * sales_order_save_after: queues the purchase of an order that has just been paid.
 *
 * MUST NOT throw: an exception here would break the shop's own save. OrderCapture comes
 * as a generated proxy (etc/di.xml), so nothing of it is built outside the guard.
 */
class OrderSavedObserver implements ObserverInterface
{
    public function __construct(
        private readonly OrderCapture $capture,
        private readonly FailureGuard $guard,
    ) {
    }

    public function execute(Observer $observer): void
    {
        $this->guard->run('purchase capture', function () use ($observer): void {
            $order = $observer->getEvent()->getData('order');
            if ($order instanceof OrderInterface) {
                $this->capture->saved($order);
            }
        });
    }
}
