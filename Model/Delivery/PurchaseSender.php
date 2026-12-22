<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Delivery;

use AxiTrace\Tracking\Exception\IngestionUnreachableException;
use AxiTrace\Tracking\Exception\SecretKeyRejectedException;
use AxiTrace\Tracking\Model\Config\ModuleConfig;
use AxiTrace\Tracking\Model\EventLog\EventLog;
use AxiTrace\Tracking\Model\HttpClient\IngestionApiClient;
use AxiTrace\Tracking\Model\Identity\OrderBrowserIdentityStore;
use AxiTrace\Tracking\Model\Normalizer\OrderEventNormalizer;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends one recorded purchase to AxiTrace. Runs only in the delivery cron.
 *
 * The order is loaded fresh; the shopper's browser identity and cookie consent come
 * from the order, where OrderPlacedObserver stored them at placement.
 *
 * Secret key: when the merchant configured the optional AxiTrace secret key, the
 * payload carries product unit costs and the request is authenticated with it. If
 * ingestion rejects the key (401), the purchase is sent again without the key and
 * without costs in the same run: a wrong key must cost the merchant profit data,
 * never the purchase itself. The rejection is logged critical by the client.
 * A key AxiTrace does not recognise at all is answered 2xx with the costs dropped;
 * both cases leave a note on the event log row, which the admin status indicator
 * (Stores > Configuration > AxiTrace) shows to the merchant.
 */
class PurchaseSender
{
    /** Event log note on a purchase sent with a key AxiTrace did not recognise. */
    public const NOTE_KEY_UNVERIFIED = 'Sent without product costs: AxiTrace did not recognise the configured secret key.';

    /** Event log note on a purchase resent without costs after a 401. */
    public const NOTE_KEY_REJECTED = 'Sent without product costs: AxiTrace rejected the configured secret key (it belongs to another workspace).';

    public function __construct(
        private readonly OrderRepositoryInterface $orderRepo,
        private readonly OrderEventNormalizer $normalizer,
        private readonly IngestionApiClient $client,
        private readonly ModuleConfig $config,
        private readonly OrderBrowserIdentityStore $identityStore,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws IngestionUnreachableException When AxiTrace did not accept the purchase.
     */
    public function deliver(EventLog $row): DeliveryOutcome
    {
        try {
            $order = $this->orderRepo->get((int) $row->getData('order_id'));
        } catch (NoSuchEntityException) {
            return DeliveryOutcome::skipped('The order does not exist any more.');
        }

        $storeId = (int) $order->getStoreId();
        if (!$this->config->isPurchaseTrackingEnabled($storeId)) {
            return DeliveryOutcome::skipped('Purchase tracking was switched off when the purchase was due to be sent.');
        }

        if ($this->config->getWorkspacePublicKey($storeId) === '') {
            $this->config->assertKeysReadable($storeId);

            return DeliveryOutcome::skipped('No workspace public key was configured when the purchase was due to be sent.');
        }

        $secretKey = $this->config->getSecretKey($storeId);
        $payload = $this->payload($order, $row, $secretKey !== '');
        $note = null;

        try {
            if (!$this->client->sendOrderEvent($payload, $secretKey, $storeId)) {
                $note = self::NOTE_KEY_UNVERIFIED;
            }
        } catch (SecretKeyRejectedException) {
            $payload = $this->payload($order, $row, false);
            $this->client->sendOrderEvent($payload, '', $storeId);
            $note = self::NOTE_KEY_REJECTED;
            $this->logger->warning(
                'AxiTrace: secret key rejected, purchase ' . (string) $row->getData('event_id_hash')
                . ' sent without product costs.'
            );
        }

        return DeliveryOutcome::sent(strlen($payload), $note);
    }

    private function payload(OrderInterface $order, EventLog $row, bool $includeCosts): string
    {
        try {
            return $this->encode($order, $row, $includeCosts);
        } catch (\Throwable $e) {
            if (!$includeCosts) {
                throw $e;
            }

            // The cost lookup loads products, where any extension of the shop can fail.
            // Costs are worth less than the purchase.
            $this->logger->critical(
                'AxiTrace: product costs of order ' . (string) $order->getIncrementId()
                . ' could not be read, the purchase is sent without them: ' . $e::class . ': ' . $e->getMessage(),
                ['exception' => $e]
            );

            return $this->encode($order, $row, false);
        }
    }

    private function encode(OrderInterface $order, EventLog $row, bool $includeCosts): string
    {
        $storeId = (int) $order->getStoreId();

        return (string) json_encode(
            $this->normalizer->normalize(
                $order,
                (string) $row->getData('event_id_hash'),
                $this->config->getWorkspacePublicKey($storeId),
                $this->identityStore->read($order),
                $this->identityStore->readConsent($order),
                $includeCosts,
                $this->recordedAt($row)
            ),
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /**
     * When the order became a purchase (UTC, "Y-m-d H:i:s"): a purchase delivered hours
     * later, after an outage, still belongs to the moment it happened.
     */
    private function recordedAt(EventLog $row): ?string
    {
        $createdAt = (string) $row->getData('created_at');

        return $createdAt !== '' ? $createdAt : null;
    }
}
