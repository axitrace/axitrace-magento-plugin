<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Identity;

use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;

/**
 * Keeps the shopper's browser identity on the order itself, in the
 * `sales_order.axitrace_browser_identity` column (JSON, see etc/db_schema.xml).
 *
 * The identity is captured while the order is placed, in the shopper's own request,
 * but the purchase is sent later: when the order reaches `processing` (often in an
 * admin invoice or a payment webhook) and from the delivery cron. The order row is the
 * one place every one of those contexts can read it back from.
 *
 * The shopper's cookie consent decision is kept in the same JSON under KEY_CONSENT:
 * it, too, can only be read in the shopper's own request.
 */
class OrderBrowserIdentityStore
{
    public const COLUMN = 'axitrace_browser_identity';

    private const KEY_CONSENT = 'consent';

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The identity stored on the order, or null when none was stored (an order placed
     * in the admin, through a server-to-server API, or before module 0.4.0).
     */
    public function read(OrderInterface $order): ?BrowserIdentity
    {
        $identity = BrowserIdentity::fromArray($this->stored($order));

        return $identity->isEmpty() ? null : $identity;
    }

    /**
     * 'granted' or 'denied', or null when the order says nothing about consent.
     */
    public function readConsent(OrderInterface $order): ?string
    {
        $consent = $this->stored($order)[self::KEY_CONSENT] ?? null;

        return is_string($consent) && $consent !== '' ? $consent : null;
    }

    /**
     * Puts the identity and the consent decision on the order; the caller's order save
     * persists them. Nothing is set when both are empty.
     */
    public function write(OrderInterface $order, ?BrowserIdentity $identity, ?string $consent = null): void
    {
        if (!method_exists($order, 'setData')) {
            return;
        }

        $data = $identity === null ? [] : $identity->toArray();
        if ($consent !== null && $consent !== '') {
            $data[self::KEY_CONSENT] = $consent;
        }
        if ($data === []) {
            return;
        }

        $order->setData(
            self::COLUMN,
            json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private function stored(OrderInterface $order): array
    {
        $raw = method_exists($order, 'getData') ? $order->getData(self::COLUMN) : null;
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->warning(
                'AxiTrace: unreadable browser identity on order ' . (string) $order->getIncrementId()
                . ', the purchase is sent without it: ' . $e::class . ': ' . $e->getMessage()
            );

            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
