<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Relay;

use AxiTrace\Tracking\Model\Config\ModuleConfig;
use AxiTrace\Tracking\Model\Relay\Core\RelayCredentials;
use AxiTrace\Tracking\Model\Relay\Core\RelayCredentialsProvisioner;
use AxiTrace\Tracking\Model\Relay\Core\TransportEntries;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Owns the relay credentials and the SDK init config of the shop-domain relay.
 *
 * - `provision()`: the setup data patch (install and every upgrade that has not
 *   run it) and every store domain claim make sure credentials exist. Fresh ones
 *   are marked claim-pending, so the next cron run sends the key to AxiTrace and
 *   the next proof activates it.
 * - `transportEntries()`: `eventBases` and `scriptSources` the storefront renders,
 *   cname (a tracking domain other than the API host) -> stat (the API base URL)
 *   -> the relay origin entry of the store view's home URL when the relay is on.
 */
class RelayBootstrap
{
    public function __construct(
        private readonly RelayCredentialsProvisioner $provisioner,
        private readonly RelayCredentialStore $credentials,
        private readonly ModuleConfig $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Generates missing credentials. A failure leaves the relay off (no relay entry
     * on the page) and is logged as critical, never hidden.
     */
    public function provision(): ?RelayCredentials
    {
        try {
            [$credentials] = $this->provisioner->ensure();

            return $credentials;
        } catch (\Throwable $e) {
            $this->logger->critical(
                'AxiTrace relay: the relay credentials could not be generated, the shop-domain relay stays off: '
                . get_class($e) . ': ' . $e->getMessage()
            );

            return null;
        }
    }

    /**
     * The credentials when the relay may be offered on this store view: tracking
     * on, a public key, a secret key and stored credentials.
     */
    public function activeCredentials(int $storeId): ?RelayCredentials
    {
        if (!$this->config->isEnabled($storeId)
            || trim($this->config->getWorkspacePublicKey($storeId)) === ''
            || $this->config->getDomainProofSecretKey($storeId) === ''
        ) {
            return null;
        }

        return $this->credentials->load();
    }

    /**
     * SDK 0.28 init fields for the store view. Page-level data only (no visitor
     * state), so a full-page cache may serve it to anyone.
     *
     * @return array{eventBases: list<array<string, mixed>>, scriptSources: list<array<string, mixed>>}
     */
    public function transportEntries(int $storeId): array
    {
        $statBase = $this->config->getApiBaseUrl($storeId);
        $credentials = $this->activeCredentials($storeId);

        return TransportEntries::build(
            $this->cnameBase($storeId, $statBase),
            $statBase,
            $credentials === null ? '' : $this->storeBase($storeId),
            $credentials?->param,
            MagentoRelayAdapter::isLibraryBundled()
        );
    }

    /**
     * The tracking domain as an origin, or '' when none is set or it is the API host.
     */
    private function cnameBase(int $storeId, string $statBase): string
    {
        $domain = strtolower(trim($this->config->getTrackingDomain($storeId)));
        if ($domain === '' || preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $domain) !== 1) {
            return '';
        }
        $statHost = strtolower((string) parse_url($statBase, PHP_URL_HOST));
        $port = parse_url($statBase, PHP_URL_PORT);

        return $domain === $statHost . (is_int($port) ? ':' . $port : '') ? '' : 'https://' . $domain;
    }

    /**
     * The store view's home URL without a trailing slash, or '' when unknown.
     */
    private function storeBase(int $storeId): string
    {
        try {
            return rtrim((string) $this->storeManager->getStore($storeId)->getBaseUrl(UrlInterface::URL_TYPE_LINK), '/');
        } catch (\Throwable $e) {
            $this->logger->critical('AxiTrace relay: the store view base URL could not be read: ' . get_class($e) . ': ' . $e->getMessage());

            return '';
        }
    }
}
