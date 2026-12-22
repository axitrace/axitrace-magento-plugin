<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Panel;

use AxiTrace\Tracking\Exception\IngestionUnreachableException;
use AxiTrace\Tracking\Model\Config\ModuleConfig;
use AxiTrace\Tracking\Model\HttpClient\IngestionApiClient;
use Magento\Store\Model\StoreManagerInterface;

/**
 * What the "Test Connection" and "Auto-Detect Domain" buttons ask AxiTrace: is this
 * public key a workspace, which tracking domain does it have, and does the address
 * that receives the events answer.
 */
class ConnectionCheck
{
    public const DEFAULT_TRACKING_DOMAIN = 'stat.axitrace.com';

    private const KEY_REGEX = '/^pk_(live|test)_[A-Za-z0-9]{20,64}$/';

    public function __construct(
        private readonly ModuleConfig $config,
        private readonly IngestionApiClient $client,
        private readonly StoreManagerInterface $storeManager,
    ) {
    }

    /**
     * @param string $postedKey What the key field of the form holds. After a save it holds
     *                          only asterisks; the stored key of the scope is then used.
     * @param string $website   Configuration scope of the page, '' for the default scope.
     * @param string $store     Same, for a store view.
     *
     * @return array{success: bool, message: string, domain: string} `domain` is the
     *         workspace's own tracking domain, '' when it uses the AxiTrace one.
     */
    public function run(string $postedKey, string $website, string $store): array
    {
        $storeId = $this->storeId($website, $store);
        $key = trim($postedKey);
        if ($key === '' || preg_match('/^\*+$/', $key) === 1) {
            $key = $this->config->getWorkspacePublicKey($storeId);
        }
        if (preg_match(self::KEY_REGEX, $key) !== 1) {
            return $this->failure((string) __(
                'Invalid workspace public key. Expected format: pk_live_... or pk_test_... (20-64 chars).'
            ));
        }

        try {
            $workspace = $this->client->lookUpWorkspace($key);
            if (!$workspace['found']) {
                return $this->failure((string) __(
                    'AxiTrace has no workspace with this public key. Copy the public key from your AxiTrace workspace.'
                ));
            }
            $this->client->checkHealth($storeId);
        } catch (IngestionUnreachableException $e) {
            return $this->failure((string) __('Could not reach AxiTrace API: %1', $e->getMessage()));
        }

        return [
            'success' => true,
            'message' => $workspace['domain'] === ''
                ? (string) __(
                    'Connection verified. The workspace uses the AxiTrace tracking domain (%1).',
                    self::DEFAULT_TRACKING_DOMAIN
                )
                : (string) __('Connection verified. Tracking domain: %1', $workspace['domain']),
            'domain'  => $workspace['domain'],
        ];
    }

    private function storeId(string $website, string $store): ?int
    {
        if ($store !== '') {
            return (int) $this->storeManager->getStore($store)->getId();
        }
        if ($website !== '') {
            $default = $this->storeManager->getWebsite($website)->getDefaultStore();

            return $default === null ? null : (int) $default->getId();
        }

        return null;
    }

    /**
     * @return array{success: bool, message: string, domain: string}
     */
    private function failure(string $message): array
    {
        return ['success' => false, 'message' => $message, 'domain' => ''];
    }
}
