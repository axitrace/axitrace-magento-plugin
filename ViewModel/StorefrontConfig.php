<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\ViewModel;

use AxiTrace\Tracking\Model\Config\ModuleConfig;
use AxiTrace\Tracking\Model\Relay\RelayBootstrap;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * View model exposing window.axitraceConfig payload to pixel.phtml.
 *
 * `eventBases` and `scriptSources` are the SDK 0.28 transport chain (cname -> stat
 * -> the shop-domain relay `/?<param>=<op>` when it is on, Model/Relay); the pixel
 * loads the SDK from the next source when one is blocked. When the chain cannot be
 * built the page tracks without it.
 */
class StorefrontConfig implements ArgumentInterface
{
    public function __construct(
        private readonly ModuleConfig $config,
        private readonly RequestInterface $request,
        private readonly StoreManagerInterface $storeManager,
        private readonly RelayBootstrap $relay,
        private readonly FailureGuard $guard,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->config->isEnabled($this->getStoreId());
    }

    /**
     * @return array<string, mixed>
     */
    public function getInlineConfig(): array
    {
        $storeId = $this->getStoreId();
        $trackingDomain = $this->resolveTrackingDomain($storeId);
        $transport = $this->guard->run(
            'building the transport chain',
            fn (): array => $this->relay->transportEntries($storeId),
            ['eventBases' => [], 'scriptSources' => []]
        );

        return [
            'publicKey'      => $this->config->getWorkspacePublicKey($storeId),
            'trackingDomain' => $trackingDomain,
            'sdkUrl'         => 'https://' . $trackingDomain . '/axitrack.js',
            'websiteId'      => $this->getWebsiteId(),
            'currency'       => $this->getCurrency(),
            'apiBaseUrl'     => $this->config->getApiBaseUrl($storeId),
            'pageType'       => $this->getPageType(),
            'eventBases'     => $transport['eventBases'],
            'scriptSources'  => $transport['scriptSources'],
            'toggles'        => [
                'purchase'         => $this->config->isEventEnabled('purchase', $storeId),
                'add_to_cart'      => $this->config->isEventEnabled('add_to_cart', $storeId),
                'view_content'     => $this->config->isEventEnabled('view_content', $storeId),
                'view_category'    => $this->config->isEventEnabled('view_category', $storeId),
                'page_view'        => $this->config->isEventEnabled('page_view', $storeId),
                'begin_checkout'   => $this->config->isEventEnabled('begin_checkout', $storeId),
                'add_payment_info' => $this->config->isEventEnabled('add_payment_info', $storeId),
            ],
        ];
    }

    private function resolveTrackingDomain(int $storeId): string
    {
        $domain = $this->config->getTrackingDomain($storeId);
        return $domain !== '' ? $domain : 'stat.axitrace.com';
    }

    public function getPageType(): string
    {
        $fullAction = (string) $this->request->getFullActionName();
        return match (true) {
            $fullAction === 'catalog_product_view'      => 'product',
            $fullAction === 'catalog_category_view'     => 'category',
            $fullAction === 'checkout_cart_index'       => 'cart',
            $fullAction === 'checkout_onepage_success'  => 'confirmation',
            // Not every checkout_* action: checkout_cart_configure edits a cart line.
            $fullAction === 'checkout_index_index'       => 'checkout',
            $fullAction === 'cms_index_index'            => 'home',
            $fullAction === 'cms_page_view'              => 'cms',
            default                                       => 'other',
        };
    }

    /**
     * Magento keeps one cart per website; the pixel keeps its cart memory the same way.
     */
    private function getWebsiteId(): int
    {
        return (int) $this->storeManager->getStore()->getWebsiteId();
    }

    private function getCurrency(): string
    {
        return (string) $this->storeManager->getStore()->getCurrentCurrencyCode();
    }

    private function getStoreId(): int
    {
        return (int) $this->storeManager->getStore()->getId();
    }
}
