<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Consent;

use AxiTrace\Tracking\Model\Identity\BrowserIdentityCapture;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Reads the shopper's Cookie Restriction Mode decision from the current request, by
 * the rules of CookieRestrictionConsentResolver. The shopper's own request is any that
 * BrowserIdentityCapture accepts: the standard checkout places its orders through the
 * REST area, not the `frontend` area.
 */
class RequestConsentReader
{
    public function __construct(
        private readonly CookieRestrictionConsentResolver $resolver,
        private readonly BrowserIdentityCapture $browser,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly CookieManagerInterface $cookieManager,
        private readonly StoreManagerInterface $storeManager,
    ) {
    }

    /**
     * @return string|null 'granted', 'denied', or null when the request states nothing.
     */
    public function read(int $storeId): ?string
    {
        return $this->resolver->resolve(
            $this->scopeConfig->isSetFlag(
                CookieRestrictionConsentResolver::XML_PATH_COOKIE_RESTRICTION,
                ScopeInterface::SCOPE_STORE,
                $storeId
            ),
            $this->cookieManager->getCookie(CookieRestrictionConsentResolver::COOKIE_NAME),
            $this->browser->isShopperBrowserRequest(),
            (int) $this->storeManager->getStore($storeId)->getWebsiteId(),
        );
    }
}
