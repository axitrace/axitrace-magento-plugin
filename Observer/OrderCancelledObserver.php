<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Observer;

use AxiTrace\Tracking\Model\Capture\OrderCapture;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * order_cancel_after: queues the cancellation of an order.
 *
 * MUST NOT throw: an exception here would break the shop's own save. OrderCapture comes
 * as a generated proxy (etc/di.xml), so nothing of it is built outside the guard.
 */
class OrderCancelledObserver implements ObserverInterface
{
    public function __construct(
        private readonly OrderCapture $capture,
        private readonly FailureGuard $guard,
    ) {
    }

    public function execute(Observer $observer): void
    {
        $this->guard->run('cancellation capture', function () use ($observer): void {
            $order = $observer->getEvent()->getData('order');
            if ($order instanceof OrderInterface) {
                $this->capture->cancelled($order);
            }
        });
    }
}
