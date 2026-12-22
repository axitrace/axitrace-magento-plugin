<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Capture;

use AxiTrace\Tracking\Model\Config\ModuleConfig;
use AxiTrace\Tracking\Model\Consent\RequestConsentReader;
use AxiTrace\Tracking\Model\Identity\BrowserIdentityCapture;
use AxiTrace\Tracking\Model\Identity\OrderBrowserIdentityStore;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Sales\Api\Data\CreditmemoInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;

/**
 * What the module does with an order or credit memo while the shop saves it: puts the
 * shopper's identity and consent on the order being placed, and queues the rows of the
 * outbox for after the commit. No network call, no database write of its own.
 */
class OrderCapture
{
    public function __construct(
        private readonly ModuleConfig $config,
        private readonly BrowserIdentityCapture $identityCapture,
        private readonly RequestConsentReader $consentReader,
        private readonly OrderBrowserIdentityStore $identityStore,
        private readonly Outbox $outbox,
        private readonly AfterCommitRunner $afterCommit,
        private readonly FailureGuard $guard,
    ) {
    }

    /**
     * The order is being placed: `Order::place()` runs in the shopper's own request on
     * the storefront, and the order is saved right after it.
     */
    public function placed(OrderInterface $order): void
    {
        $storeId = (int) $order->getStoreId();
        if (!$this->config->isEnabled($storeId) || $this->identityStore->read($order) !== null) {
            return;
        }

        // Separately: a consent that cannot be read must not cost the identity, and the
        // other way round.
        $identity = $this->guard->run('browser identity capture', fn () => $this->identityCapture->capture());
        $consent = $this->guard->run('cookie consent capture', fn () => $this->consentReader->read($storeId));

        $this->identityStore->write($order, $identity, $consent);
    }

    /**
     * An order counts as a purchase when it first reaches "processing" or "complete".
     * "complete" can come directly after "new": an invoice created together with the
     * shipment, or a paid order with nothing to ship.
     */
    public function saved(OrderInterface $order): void
    {
        if (!in_array((string) $order->getState(), Outbox::PURCHASE_STATES, true)) {
            return;
        }

        $previousState = method_exists($order, 'getOrigData') ? (string) $order->getOrigData('state') : '';
        if ($previousState === Order::STATE_HOLDED) {
            // Released from hold: what counts is the state it was put on hold in.
            $previousState = (string) $order->getOrigData('hold_before_state');
        }
        if (in_array($previousState, Outbox::PURCHASE_STATES, true)) {
            return;
        }

        $storeId = (int) $order->getStoreId();
        $orderId = (int) $order->getEntityId();
        $incrementId = (string) $order->getIncrementId();
        if ($orderId === 0 || $incrementId === ''
            || !$this->config->isPurchaseTrackingEnabled($storeId)
            || $this->config->getWorkspacePublicKey($storeId) === ''
        ) {
            return;
        }

        $this->afterCommit->add(
            'the purchase of order ' . $incrementId,
            fn (): bool => $this->outbox->recordPurchase($orderId, $incrementId)
        );
    }

    public function cancelled(OrderInterface $order): void
    {
        $orderId = (int) $order->getEntityId();
        if ($orderId === 0 || !$this->reportsRefunds((int) $order->getStoreId())) {
            return;
        }

        $this->afterCommit->add(
            'the cancellation of order ' . (string) $order->getIncrementId(),
            fn (): bool => $this->outbox->recordCancellation($orderId)
        );
    }

    public function refunded(CreditmemoInterface $creditmemo): void
    {
        $creditmemoId = (int) $creditmemo->getEntityId();
        if ($creditmemoId === 0
            || (int) $creditmemo->getState() === Creditmemo::STATE_CANCELED
            || !$this->reportsRefunds((int) $creditmemo->getStoreId())
        ) {
            return;
        }

        $this->afterCommit->add(
            'credit memo ' . $creditmemoId,
            fn (): bool => $this->outbox->recordCreditmemo($creditmemoId)
        );
    }

    /**
     * The shop's transaction is over.
     */
    public function committed(): void
    {
        $this->afterCommit->flush();
    }

    private function reportsRefunds(int $storeId): bool
    {
        return $this->config->isEnabled($storeId) && $this->config->getDomainProofSecretKey($storeId) !== '';
    }
}
