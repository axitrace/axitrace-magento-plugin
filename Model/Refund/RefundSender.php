<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Refund;

use AxiTrace\Tracking\Api\EventLogRepositoryInterface;
use AxiTrace\Tracking\Exception\IngestionUnreachableException;
use AxiTrace\Tracking\Model\Config\ModuleConfig;
use AxiTrace\Tracking\Model\Delivery\DeliveryOutcome;
use AxiTrace\Tracking\Model\EventId\UuidV5Generator;
use AxiTrace\Tracking\Model\EventLog\EventLog;
use AxiTrace\Tracking\Model\HttpClient\IngestionApiClient;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Sends one recorded credit memo or order cancellation to AxiTrace `POST /v1/refund`.
 * Runs only in the delivery cron, never while the merchant saves the refund.
 *
 * Sent only when every condition holds, otherwise the row is skipped with the reason:
 *   - the module is enabled for the order's store;
 *   - the optional AxiTrace secret key is configured (the endpoint accepts nothing
 *     else, and without it the merchant has not opted into profit tracking);
 *   - this module reported the order as a purchase. A cancelled order that never
 *     reached "processing" was never reported, so there is nothing to reverse. While
 *     the purchase itself is still being retried, the refund waits for it.
 *
 * Every refund names its workspace (`workspace_public_key`), so a secret key of
 * another workspace is refused (401, logged critical) instead of booking the refund
 * into that other workspace. AxiTrace deduplicates on `refundId`.
 */
class RefundSender
{
    /** Long enough for OutboxReconciler to record a purchase that was missed. */
    private const WAIT_FOR_PURCHASE_SECONDS = 1800;

    public function __construct(
        private readonly ModuleConfig $config,
        private readonly RefundPayloadBuilder $payloadBuilder,
        private readonly IngestionApiClient $client,
        private readonly EventLogRepositoryInterface $eventLogRepo,
        private readonly UuidV5Generator $uuidGenerator,
        private readonly OrderRepositoryInterface $orderRepo,
        private readonly CreditmemoRepositoryInterface $creditmemoRepo,
        private readonly DateTime $dateTime,
    ) {
    }

    /**
     * @throws IngestionUnreachableException When AxiTrace did not accept the refund.
     */
    public function deliver(EventLog $row): DeliveryOutcome
    {
        try {
            $order = $this->orderRepo->get((int) $row->getData('order_id'));
            $creditmemoId = $row->creditmemoId();
            $creditmemo = $creditmemoId === null ? null : $this->creditmemoRepo->get($creditmemoId);
        } catch (NoSuchEntityException) {
            return DeliveryOutcome::skipped('The order or credit memo does not exist any more.');
        }

        $storeId = (int) $order->getStoreId();
        if (!$this->config->isEnabled($storeId)) {
            return DeliveryOutcome::skipped('Tracking was switched off when the refund was due to be sent.');
        }

        $secretKey = $this->config->getSecretKey($storeId);
        if ($secretKey === '') {
            $this->config->assertKeysReadable($storeId);

            return DeliveryOutcome::skipped('Refunds are sent only with the AxiTrace secret key.');
        }

        $purchase = $this->purchaseRow($order);
        if ($purchase === null && $this->isRecent($row)) {
            return DeliveryOutcome::waiting();
        }
        if ($purchase === null || (string) $purchase->getData('status') === EventLog::STATUS_SKIPPED) {
            return DeliveryOutcome::skipped('The order was never reported as a purchase.');
        }
        if ((string) $purchase->getData('status') !== EventLog::STATUS_SENT) {
            return DeliveryOutcome::waiting();
        }

        $recordedAt = (string) $row->getData('created_at');
        $payload = $creditmemo === null
            ? $this->payloadBuilder->fromCancellation($order, $recordedAt)
            : $this->payloadBuilder->fromCreditmemo($creditmemo, $order, $recordedAt);
        if ($payload === null) {
            return DeliveryOutcome::skipped('The refund has no amount.');
        }

        // Names the workspace the refund is for. The endpoint authenticates by the
        // secret key alone, so without it a refund sent with another workspace's
        // key would be booked into THAT workspace; with it AxiTrace answers 401.
        $workspacePublicKey = $this->config->getWorkspacePublicKey($storeId);
        if ($workspacePublicKey !== '') {
            $payload['workspace_public_key'] = $workspacePublicKey;
        }

        $json = (string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->client->sendRefund($json, $secretKey, $storeId);

        return DeliveryOutcome::sent(strlen($json));
    }

    private function isRecent(EventLog $row): bool
    {
        $recordedAt = strtotime((string) $row->getData('created_at') . ' UTC');

        return $recordedAt !== false
            && (int) $this->dateTime->gmtTimestamp() - $recordedAt < self::WAIT_FOR_PURCHASE_SECONDS;
    }

    private function purchaseRow(OrderInterface $order): ?EventLog
    {
        $incrementId = (string) $order->getIncrementId();

        $row = $incrementId === ''
            ? null
            : $this->eventLogRepo->findByEventIdHash($this->uuidGenerator->forOrder($incrementId));

        // Another order with the same number (Magento keeps numbers unique per store only)
        // is not the purchase this refund belongs to.
        return $row !== null && (int) $row->getData('order_id') === (int) $order->getEntityId() ? $row : null;
    }
}
