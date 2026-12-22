<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Relay;

use AxiTrace\Tracking\Model\Config\ModuleConfig;
use AxiTrace\Tracking\Model\HttpClient\SingleResponse;
use AxiTrace\Tracking\Model\Relay\Core\CookieKeeper;
use AxiTrace\Tracking\Model\Relay\Core\OutboundRequest;
use AxiTrace\Tracking\Model\Relay\Core\OutboundResponse;
use AxiTrace\Tracking\Model\Relay\Core\PlatformAdapter;
use AxiTrace\Tracking\Model\Relay\Core\RelayConfig;
use AxiTrace\Tracking\Model\Relay\Core\RelayCredentials;
use AxiTrace\Tracking\Model\Relay\Core\RelayParamPicker;
use AxiTrace\Tracking\Model\Relay\Core\RelayRequest;
use AxiTrace\Tracking\Model\Relay\Core\RelayResponse;
use AxiTrace\Tracking\Model\Relay\Core\RelayTransportException;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The shop-domain relay on Magento (ad-blocker plan T19, decision D9).
 *
 * A request to a store view's home URL that carries the installation's relay query
 * parameter (`/?<param>=c|s|l|k`) is matched by Controller\Relay\Router before the
 * standard router and answered by the shared relay core (Model/Relay/Core) through
 * Controller\Relay\Endpoint. Every other request is left untouched; a normal page
 * request never reads the stored credentials (no query key from the pool).
 *
 * The relay is on for a store view only with tracking enabled, a public key, a
 * secret key (the relay key reaches AxiTrace only in a secret-key claim) and stored
 * relay credentials; otherwise a relay request is answered 404 by the core.
 */
class MagentoRelayAdapter implements PlatformAdapter
{
    /** Where the release build puts the SDK (tools/bundle-sdk.sh); never in git. */
    public const LIBRARY_RELATIVE_PATH = 'relay/sdk.min.js';

    private const CACHE_PREFIX = 'axitrace_relay_';

    public function __construct(
        private readonly RelayCredentialStore $credentials,
        private readonly ModuleConfig $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly CurlFactory $curlFactory,
        private readonly CacheInterface $cache,
        private readonly DateTime $dateTime,
        private readonly RemoteAddress $remoteAddress,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The bundled SDK build of this module copy.
     */
    public static function libraryFile(): string
    {
        return dirname(__DIR__, 2) . '/' . self::LIBRARY_RELATIVE_PATH;
    }

    public static function isLibraryBundled(): bool
    {
        return is_file(self::libraryFile());
    }

    /**
     * The cheap first check, static so the router can ask it on every page view
     * without building this class: the store view's home path with a query key from
     * the relay pool.
     */
    public static function mayBeRelayRequest(HttpRequest $request): bool
    {
        return trim((string) $request->getPathInfo(), '/') === ''
            && self::carriesPoolName(self::stringMap($request->getQuery()));
    }

    /**
     * The current request as a relay request, or null when it is not one: a path
     * other than the store view's home, no query key from the relay pool, no stored
     * credentials, or not the stored parameter.
     */
    public function relayRequest(HttpRequest $request): ?RelayRequest
    {
        if (!self::mayBeRelayRequest($request)) {
            return null;
        }
        $query = self::stringMap($request->getQuery());
        $credentials = $this->credentials->load();
        if ($credentials === null || !isset($query[$credentials->param])) {
            return null;
        }

        $method = strtoupper((string) $request->getMethod());

        return new RelayRequest(
            $query[$credentials->param],
            $method,
            $query,
            self::headers(self::stringMap($request->getServer())),
            $this->cookies($request),
            $method === 'POST' ? (string) $request->getContent() : '',
            $this->clientIp(),
            (bool) $request->isSecure()
        );
    }

    public function relayConfig(): RelayConfig
    {
        $storeId = $this->storeId();
        $publicKey = $storeId === null ? '' : trim($this->config->getWorkspacePublicKey($storeId));
        $credentials = $this->credentials->load();
        $enabled = $storeId !== null
            && $credentials !== null
            && $publicKey !== ''
            && $this->config->isEnabled($storeId)
            && $this->config->getDomainProofSecretKey($storeId) !== '';

        return new RelayConfig(
            $publicKey,
            $enabled ? $credentials->key : '',
            $storeId === null ? '' : $this->config->getApiBaseUrl($storeId),
            self::libraryFile()
        );
    }

    public function loadCredentials(): ?RelayCredentials
    {
        return $this->credentials->load();
    }

    public function saveCredentials(RelayCredentials $credentials): void
    {
        $this->credentials->save($credentials);
    }

    public function randomBytes(int $length): string
    {
        return random_bytes(max(1, $length));
    }

    public function send(OutboundRequest $request): OutboundResponse
    {
        $curl = $this->curlFactory->create();
        $curl->setOption(CURLOPT_CONNECTTIMEOUT_MS, OutboundRequest::CONNECT_TIMEOUT_MS);
        $curl->setOption(CURLOPT_TIMEOUT_MS, OutboundRequest::TOTAL_TIMEOUT_MS);
        $curl->setOption(CURLOPT_NOSIGNAL, true);
        $curl->setOption(CURLOPT_FOLLOWLOCATION, false);
        $curl->setOption(CURLOPT_RETURNTRANSFER, true);
        $curl->setOption(CURLOPT_FAILONERROR, false);
        SingleResponse::enforce($curl);
        foreach ($request->headers as $name => $value) {
            $curl->addHeader($name, $value);
        }

        try {
            if ($request->method === 'GET') {
                $curl->get($request->url);
            } else {
                $curl->post($request->url, $request->body);
            }
        } catch (\Throwable $e) {
            throw new RelayTransportException($e->getMessage(), 0, $e);
        }

        $headers = [];
        foreach ((array) $curl->getHeaders() as $name => $value) {
            if (is_string($name)) {
                $headers[strtolower($name)] = is_array($value) ? (string) reset($value) : (string) $value;
            }
        }

        return new OutboundResponse((int) $curl->getStatus(), $headers, (string) $curl->getBody());
    }

    public function cacheGet(string $key): ?string
    {
        $value = $this->cache->load(self::CACHE_PREFIX . hash('sha256', $key));

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function cacheSet(string $key, string $value, int $ttlSeconds): void
    {
        $this->cache->save($value, self::CACHE_PREFIX . hash('sha256', $key), [], $ttlSeconds);
    }

    public function now(): int
    {
        return (int) $this->dateTime->gmtTimestamp();
    }

    public function logFailure(string $message): void
    {
        $this->logger->error($message);
    }

    /**
     * Magento sends the answer through the controller result of
     * Controller\Relay\Endpoint (RelayHandler::handle), never by ending the
     * request here: Magento's own response pipeline stays intact.
     */
    public function emit(RelayResponse $response): never
    {
        throw new \LogicException('The Magento relay answers through Controller\\Relay\\Endpoint, not emit().');
    }

    /**
     * True when any query key is a relay pool name: the cheap check that keeps
     * every normal page request away from the stored credentials.
     *
     * @param array<string, string> $query
     */
    public static function carriesPoolName(array $query): bool
    {
        foreach (array_keys($query) as $name) {
            if (RelayParamPicker::isPoolName((string) $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Request headers from the server parameters, lower-case and dash-separated.
     *
     * @param array<string, string> $server
     * @return array<string, string>
     */
    public static function headers(array $server): array
    {
        $headers = [];
        foreach ($server as $name => $value) {
            if (str_starts_with($name, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = $value;
            } elseif ($name === 'CONTENT_TYPE') {
                $headers['content-type'] = $value;
            }
        }

        return $headers;
    }

    /**
     * The string entries of a parameter bag (Laminas Parameters or an array).
     *
     * @return array<string, string>
     */
    private static function stringMap(mixed $values): array
    {
        if ($values instanceof \Traversable) {
            $values = iterator_to_array($values);
        }
        if (!is_array($values)) {
            return [];
        }
        $map = [];
        foreach ($values as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $map[$name] = $value;
            }
        }

        return $map;
    }

    /**
     * Only the cookies the relay core ever reads: the visitor id and the SDK's
     * persisted click ids. The shop's session and login cookies are never read.
     *
     * @return array<string, string>
     */
    private function cookies(HttpRequest $request): array
    {
        $cookies = [];
        foreach (array_merge([CookieKeeper::VISITOR_COOKIE], array_keys(CookieKeeper::CLICK_ID_COOKIES)) as $name) {
            $value = $request->getCookie($name, null);
            if (is_string($value)) {
                $cookies[$name] = $value;
            }
        }

        return $cookies;
    }

    /**
     * The visitor address the relay asserts: the one Magento resolved for this
     * request (REMOTE_ADDR, or a trusted proxy header only when the merchant
     * configured one for RemoteAddress), never a forwarding header the visitor
     * could write (security rule 3.3). The core asserts only a public address.
     */
    private function clientIp(): string
    {
        $ip = $this->remoteAddress->getRemoteAddress();

        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
    }

    private function storeId(): ?int
    {
        try {
            return (int) $this->storeManager->getStore()->getId();
        } catch (\Throwable $e) {
            $this->logger->critical('AxiTrace relay: the store view could not be resolved: ' . get_class($e) . ': ' . $e->getMessage());

            return null;
        }
    }
}
