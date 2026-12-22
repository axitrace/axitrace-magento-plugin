<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Csp;

use AxiTrace\Tracking\Model\Config\ModuleConfig;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Csp\Api\PolicyCollectorInterface;
use Magento\Csp\Model\Policy\FetchPolicy;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Allows the AxiTrace hosts in the storefront Content Security Policy.
 *
 * Magento 2.4.7 enforces CSP on the checkout pages, and every other page reports
 * violations. The SDK is loaded from the tracking domain (`script-src`) and sends
 * its events to the API base URL and the tracking domain (`connect-src`). Both
 * hosts are store configuration (a merchant may run AxiTrace on their own
 * subdomain), so a static `csp_whitelist.xml` cannot list them: without this
 * collector the browser blocks the SDK on checkout and no begin_checkout or
 * add_payment_info event is ever sent.
 *
 * The API host is a script source too: when the tracking domain is blocked, the
 * storefront loads the SDK from the API base URL next (transport chain cname ->
 * stat -> the shop-domain relay, which is the store's own origin, 'self').
 *
 * Nothing is added outside the storefront, or while the module is disabled for the
 * current store.
 */
class TrackingDomainPolicyCollector implements PolicyCollectorInterface
{
    private const DEFAULT_TRACKING_DOMAIN = 'stat.axitrace.com';

    public function __construct(
        private readonly ModuleConfig $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly State $appState,
        private readonly FailureGuard $guard,
    ) {
    }

    /**
     * @param list<\Magento\Csp\Api\Data\PolicyInterface> $defaultPolicies
     * @return list<\Magento\Csp\Api\Data\PolicyInterface>
     */
    public function collect(array $defaultPolicies = []): array
    {
        // Runs for every storefront response, outside any block: a failure here would
        // be a failed page.
        return $this->guard->run(
            'extending the Content Security Policy',
            fn (): array => $this->withAxiTraceHosts($defaultPolicies),
            $defaultPolicies
        );
    }

    /**
     * @param list<\Magento\Csp\Api\Data\PolicyInterface> $defaultPolicies
     * @return list<\Magento\Csp\Api\Data\PolicyInterface>
     */
    private function withAxiTraceHosts(array $defaultPolicies): array
    {
        if (!$this->isStorefront()) {
            return $defaultPolicies;
        }

        $storeId = (int) $this->storeManager->getStore()->getId();
        if (!$this->config->isEnabled($storeId)) {
            return $defaultPolicies;
        }

        $trackingHost = $this->host($this->config->getTrackingDomain($storeId)) ?? self::DEFAULT_TRACKING_DOMAIN;
        $apiHost = $this->host($this->config->getApiBaseUrl($storeId));

        $hosts = array_values(array_unique(array_filter([$trackingHost, $apiHost])));

        $defaultPolicies[] = new FetchPolicy('script-src', false, $hosts);
        $defaultPolicies[] = new FetchPolicy('connect-src', false, $hosts);

        return $defaultPolicies;
    }

    /**
     * The CSP host source of a configured domain or URL: its host
     * ("stat.example.com", "https://stat.example.com/"), with the port when the
     * value names one ("https://stat.example.com:8443" -> "stat.example.com:8443";
     * a host source without a port allows only the scheme's default port, so the
     * browser would block every request to that URL). Null when there is none.
     */
    private function host(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $parts = parse_url(str_contains($value, '://') ? $value : 'https://' . $value);
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;
        if (!is_string($host) || $host === '' || preg_match('/^[a-z0-9.-]+$/i', $host) !== 1) {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        return strtolower($host) . ($port !== null && $port > 0 ? ':' . $port : '');
    }

    private function isStorefront(): bool
    {
        try {
            return $this->appState->getAreaCode() === Area::AREA_FRONTEND;
        } catch (LocalizedException $notSet) {
            // No area code: a command line process, never a storefront page.
            return false;
        }
    }
}
