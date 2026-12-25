<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Block;

use AxiTrace\Tracking\Model\Safety\FailureGuard;
use AxiTrace\Tracking\ViewModel\CategoryContext;
use AxiTrace\Tracking\ViewModel\CheckoutContext;
use AxiTrace\Tracking\ViewModel\ProductContext;
use AxiTrace\Tracking\ViewModel\SearchContext;
use AxiTrace\Tracking\ViewModel\StorefrontConfig;
use Magento\Framework\View\Element\Template\Context;

/**
 * Storefront block behind `storefront/pixel.phtml`, on Luma and Hyva alike.
 *
 * The view models are generated proxies (etc/di.xml) and not layout arguments: Magento
 * builds layout arguments while it assembles the page, where an error of ours would be a
 * failed page. A page context that cannot be read costs that context only: the pixel
 * still loads and tracks the rest.
 */
class Pixel extends GuardedTemplate
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        FailureGuard $guard,
        private readonly StorefrontConfig $storefront,
        private readonly ProductContext $product,
        private readonly CategoryContext $category,
        private readonly CheckoutContext $checkout,
        private readonly SearchContext $search,
        array $data = [],
    ) {
        parent::__construct($context, $guard, $data);
    }

    /**
     * The JSON for window.axitraceConfig, or null when nothing is to be tracked here.
     */
    public function getConfigJson(): ?string
    {
        if (!$this->storefront->isEnabled()) {
            return null;
        }

        $config = $this->storefront->getInlineConfig();

        return (string) $config['publicKey'] === '' ? null : $this->inlineJson($config);
    }

    /**
     * The JSON for window.axitracePageContext: the product, category or cart of the page.
     */
    public function getContextJson(): string
    {
        $pageType = $this->storefront->getPageType();
        $payload = match ($pageType) {
            'product'  => $this->guard->run('reading the product', fn () => $this->product->getProductPayload()),
            'category' => $this->guard->run('reading the category', fn () => $this->category->getCategoryPayload()),
            'checkout' => $this->guard->run('reading the cart', fn () => $this->checkout->getCheckoutPayload()),
            default    => null,
        };

        return $this->inlineJson((object) ($payload ? [$pageType => $payload] : []));
    }

    /**
     * The JSON of the element `axitrace-search-context` on a search results page, or null.
     */
    public function getSearchContextJson(): ?string
    {
        $payload = $this->guard->run('reading the search', fn () => $this->search->getSearchPayload());

        return $payload === null ? null : $this->inlineJson($payload, JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
}
