<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Config;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Read-only access to AxiTrace_Tracking system configuration.
 *
 * Centralises every getter so callers never reach into ScopeConfig directly with
 * raw path strings. The workspace public key is stored encrypted at rest and is
 * decrypted here on demand via Magento's EncryptorInterface.
 */
class ModuleConfig
{
    private const XML_PATH_ENABLED              = 'axitrace/general/enabled';
    private const XML_PATH_WORKSPACE_PUBLIC_KEY = 'axitrace/general/workspace_public_key';
    private const XML_PATH_SECRET_KEY           = 'axitrace/general/secret_key';
    private const XML_PATH_TRACKING_DOMAIN      = 'axitrace/general/tracking_domain';
    private const XML_PATH_API_BASE_URL         = 'axitrace/advanced/api_base_url';
    private const XML_PATH_EVENT_PREFIX         = 'axitrace/events/';

    private const DEFAULT_API_BASE_URL = 'https://stat.axitrace.com';

    /** @var array<string, true> */
    private array $undecryptable = [];

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * True when purchases of this store view are reported: tracking is on and the
     * merchant did not switch the purchase event off.
     */
    public function isPurchaseTrackingEnabled(?int $storeId = null): bool
    {
        return $this->isEnabled($storeId) && $this->isEventEnabled('purchase', $storeId);
    }

    /**
     * Returns the decrypted workspace public key, or '' if not configured or if the
     * stored value cannot be decrypted.
     */
    public function getWorkspacePublicKey(?int $storeId = null): string
    {
        $cipher = (string) $this->scopeConfig->getValue(
            self::XML_PATH_WORKSPACE_PUBLIC_KEY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        if ($cipher === '') {
            return '';
        }

        return $this->decrypt($cipher, 'workspace public key');
    }

    /**
     * Returns the decrypted workspace secret key, or '' if not configured.
     *
     * Optional. When set, purchase events carry product costs and refunds are sent;
     * both are accepted by AxiTrace only with `Authorization: Basic base64(<key>:)`.
     *
     * The key is a credential and never travels in clear text: when the API base
     * URL configured for this store view is not https, '' is returned (and a
     * warning logged), so the purchase goes without the Authorization header and
     * without `unitCost`, and no refund is sent - exactly a store without a key.
     */
    public function getSecretKey(?int $storeId = null): string
    {
        $cipher = (string) $this->scopeConfig->getValue(
            self::XML_PATH_SECRET_KEY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        if ($cipher === '') {
            return '';
        }

        $key = $this->decrypt($cipher, 'secret key');
        if ($key !== '' && !$this->isHttpsApiBaseUrl($storeId)) {
            $this->logger->warning(
                'AxiTrace: the secret key is not used because the API base URL is not https '
                . '(Stores > Configuration > AxiTrace > Advanced). Purchases are sent without '
                . 'product costs and refunds are not reported until the URL uses https.'
            );

            return '';
        }

        return $key;
    }

    /**
     * Returns the decrypted secret key for the store domain proof and claim, or ''.
     *
     * Unlike getSecretKey(), this does not depend on the API base URL: the key only
     * signs the domain proof (it never leaves the store in the proof) and goes as
     * HTTP Basic credentials to the fixed https claim URL on axitrace.com.
     */
    public function getDomainProofSecretKey(?int $storeId = null): string
    {
        $cipher = (string) $this->scopeConfig->getValue(
            self::XML_PATH_SECRET_KEY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $cipher === '' ? '' : $this->decrypt($cipher, 'secret key');
    }

    /**
     * True when the API base URL for the store view uses https, the only scheme the
     * secret key may travel over.
     */
    public function isHttpsApiBaseUrl(?int $storeId = null): bool
    {
        return strtolower((string) parse_url($this->getApiBaseUrl($storeId), PHP_URL_SCHEME)) === 'https';
    }

    public function getTrackingDomain(?int $storeId = null): string
    {
        $value = strtolower(trim((string) $this->scopeConfig->getValue(
            self::XML_PATH_TRACKING_DOMAIN,
            ScopeInterface::SCOPE_STORE,
            $storeId
        )));

        // A merchant may paste the address with its scheme or a path.
        $value = (string) preg_replace('~^[a-z][a-z0-9+.-]*://~', '', $value);
        $host = strtok($value, '/?#');

        return is_string($host) && preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $host) === 1 ? $host : '';
    }

    public function getApiBaseUrl(?int $storeId = null): string
    {
        $value = (string) $this->scopeConfig->getValue(
            self::XML_PATH_API_BASE_URL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $value !== '' ? rtrim($value, '/') : self::DEFAULT_API_BASE_URL;
    }

    /**
     * Returns true when the given per-event toggle is enabled.
     *
     * @param string $eventName One of: purchase, add_to_cart, view_content, view_category, page_view
     */
    public function isEventEnabled(string $eventName, ?int $storeId = null): bool
    {
        $path = self::XML_PATH_EVENT_PREFIX . $eventName . '_enabled';

        return $this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * True when a public key is saved but cannot be decrypted. Unlike "no key" this is an
     * accident (a deployment with a wrong crypt key), so what waits must not be given up.
     */
    public function isPublicKeyUnreadable(?int $storeId = null): bool
    {
        return $this->isUnreadable(self::XML_PATH_WORKSPACE_PUBLIC_KEY, 'workspace public key', $storeId);
    }

    public function hasUnreadableKey(?int $storeId = null): bool
    {
        return $this->isPublicKeyUnreadable($storeId)
            || $this->isUnreadable(self::XML_PATH_SECRET_KEY, 'secret key', $storeId);
    }

    /**
     * @throws \RuntimeException When a saved key cannot be decrypted: the event is tried again later.
     */
    public function assertKeysReadable(?int $storeId = null): void
    {
        if ($this->hasUnreadableKey($storeId)) {
            throw new \RuntimeException('A saved AxiTrace key cannot be decrypted. Enter it again and save.');
        }
    }

    private function isUnreadable(string $path, string $what, ?int $storeId): bool
    {
        $cipher = (string) $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);

        return $cipher !== '' && $this->decrypt($cipher, $what) === '';
    }

    /**
     * '' when the stored value cannot be decrypted, for example after the database was
     * copied to an installation with another crypt key. Logged once per request: these
     * getters run many times on every page.
     */
    private function decrypt(string $cipher, string $what): string
    {
        try {
            $key = trim((string) $this->encryptor->decrypt($cipher));
            if ($cipher !== '' && preg_match('/^[\x21-\x7E]+$/', $key) !== 1) {
                // A foreign cipher does not always fail, it can also decrypt to nothing or to noise.
                throw new \UnexpectedValueException('the decrypted value is not a key');
            }

            return $key;
        } catch (\Throwable $e) {
            if (!isset($this->undecryptable[$what])) {
                $this->undecryptable[$what] = true;
                $this->logger->critical(
                    'AxiTrace: the stored ' . $what . ' cannot be decrypted, enter it again in Stores > '
                    . 'Configuration > AxiTrace: ' . $e::class . ': ' . $e->getMessage(),
                    ['exception' => $e]
                );
            }

            return '';
        }
    }
}
