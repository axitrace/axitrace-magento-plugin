<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\HttpClient;

use AxiTrace\Tracking\Exception\IngestionUnreachableException;
use AxiTrace\Tracking\Exception\SecretKeyRejectedException;
use AxiTrace\Tracking\Model\Config\ModuleConfig;
use AxiTrace\Tracking\Model\Panel\PanelUrl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Psr\Log\LoggerInterface;

/**
 * Thin POST wrapper around Magento's curl client.
 *
 * Hard requirements baked in:
 *   - CURLOPT_TIMEOUT = 5 seconds.
 *   - CURLOPT_CONNECTTIMEOUT = 3 seconds.
 *   - Content-Type: application/json.
 *   - Body is the JSON-encoded GeneratedEvent payload built by the normalizer.
 *
 * Failure modes:
 *   - 2xx response → returns silently (success).
 *   - 4xx/5xx response → throws IngestionUnreachableException with status code
 *     and truncated response body (≤500 bytes, no PII leak risk).
 *   - Network failure (DNS, TCP, TLS, timeout) → throws IngestionUnreachableException.
 *   - 401 to a request that carried the secret key → throws SecretKeyRejectedException
 *     (a subclass), so the caller can resend the purchase without cost data. AxiTrace
 *     answers 401 only to a valid secret key of ANOTHER workspace.
 *   - 2xx with `X-AxiTrace-Cost-Key: unverified` to a request that carried a key: the
 *     purchase was accepted but the key is not a valid secret key (mistyped, rotated,
 *     garbage), so its costs were dropped. Logged critical; sendOrderEvent() returns
 *     false so the caller can record it where the merchant sees it.
 *
 * Secret key: when the merchant configured one, requests carry
 * `Authorization: Basic base64(<secret key>:)`. AxiTrace honours cost fields and
 * accepts refunds only with that header.
 */
class IngestionApiClient
{
    /** Set by AxiTrace on a 2xx to a request whose secret key did not verify. */
    public const COST_KEY_HEADER = 'x-axitrace-cost-key';

    private const ENDPOINT_PATH = '/magento/pixel';
    private const REFUND_PATH   = '/v1/refund';

    private const CONNECT_TIMEOUT_SECONDS = 3;
    private const REQUEST_TIMEOUT_SECONDS = 5;

    public function __construct(
        private readonly CurlFactory $curlFactory,
        private readonly ModuleConfig $config,
        private readonly LoggerInterface $logger,
        private readonly PanelUrl $panelUrl,
    ) {
    }

    /**
     * POST a single event payload (JSON) to ingestion-api.
     *
     * @param string $secretKey Workspace secret key; '' sends no Authorization header.
     *
     * @return bool False when the request carried a secret key that AxiTrace did not
     *              recognise: the purchase was accepted, its product costs were dropped.
     *
     * @throws IngestionUnreachableException
     */
    public function sendOrderEvent(string $payloadJson, string $secretKey = '', ?int $storeId = null): bool
    {
        return $this->post($this->config->getApiBaseUrl($storeId) . self::ENDPOINT_PATH, $payloadJson, $secretKey);
    }

    /**
     * POST a refund or cancellation payload to `/v1/refund`. The endpoint accepts
     * only secret-key authentication, so a call without a key is a programming error.
     *
     * @throws IngestionUnreachableException
     */
    public function sendRefund(string $payloadJson, string $secretKey, ?int $storeId = null): void
    {
        if ($secretKey === '') {
            throw new \InvalidArgumentException('A refund can only be sent with the AxiTrace secret key.');
        }

        $this->post($this->config->getApiBaseUrl($storeId) . self::REFUND_PATH, $payloadJson, $secretKey);
    }

    /**
     * @return bool False when a keyed request was accepted with its key unverified.
     *
     * @throws IngestionUnreachableException
     */
    private function post(string $url, string $payloadJson, string $secretKey): bool
    {
        $curl = $this->curlFactory->create();

        // Explicit timeouts — Magento ships NO defaults for these; without them
        // a hung ingestion endpoint would block the delivery cron indefinitely.
        $curl->setOption(CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        $curl->setOption(CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);
        $curl->setOption(CURLOPT_RETURNTRANSFER, true);
        $curl->setOption(CURLOPT_FAILONERROR, false);
        SingleResponse::enforce($curl);

        // Second barrier behind ModuleConfig::getSecretKey(): the key never travels
        // over a URL that is not https.
        if ($secretKey !== '' && strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            $this->logger->warning('AxiTrace: secret key not sent over a non-https API base URL.');
            $secretKey = '';
        }

        $curl->addHeader('Content-Type', 'application/json');
        $curl->addHeader('Accept', 'application/json');
        if ($secretKey !== '') {
            $curl->addHeader('Authorization', 'Basic ' . base64_encode($secretKey . ':'));
        }

        try {
            $curl->post($url, $payloadJson);
        } catch (\Throwable $e) {
            throw new IngestionUnreachableException(
                'network error: ' . $e->getMessage(),
                $e
            );
        }

        $statusCode = (int) $curl->getStatus();
        $responseBody = (string) $curl->getBody();

        if ($statusCode < 200 || $statusCode >= 300) {
            $excerpt = substr($responseBody, 0, 500);

            if ($statusCode === 401 && $secretKey !== '') {
                $this->logger->critical(
                    'AxiTrace ingestion-api rejected the configured secret key (HTTP 401) for ' . $url
                    . '. Check Stores > Configuration > AxiTrace > AxiTrace secret key. body=' . $excerpt
                );

                throw new SecretKeyRejectedException('HTTP 401 from ingestion-api: secret key rejected', null, $statusCode);
            }

            $this->logger->critical(
                'AxiTrace ingestion-api non-2xx response: status=' . $statusCode
                . ' url=' . $url . ' body=' . $excerpt
            );

            throw new IngestionUnreachableException(
                'HTTP ' . $statusCode . ' from ingestion-api',
                null,
                $statusCode
            );
        }

        // AxiTrace always answers JSON. Anything else came from a proxy, a firewall or a
        // hosting block page on the way: the purchase has not arrived and is sent again.
        if (!is_array(json_decode($responseBody, true))) {
            throw new IngestionUnreachableException(
                'HTTP ' . $statusCode . ' with an answer that is not from AxiTrace (a proxy or firewall?): "'
                . substr(trim(strip_tags($responseBody)), 0, 100) . '"'
            );
        }

        if ($secretKey !== '' && $this->costKeyUnverified($curl->getHeaders())) {
            // Accepted, but the key is not a valid AxiTrace secret key, so the costs
            // were dropped. Nothing to resend: only the merchant can fix the key.
            $this->logger->critical(
                'AxiTrace: the configured secret key is not a valid AxiTrace secret key (' . $url . '). '
                . 'The event was tracked but its product costs were dropped, so profit uses the default margin. '
                . 'Copy the Secret Key of the same workspace as the public key into '
                . 'Stores > Configuration > AxiTrace > AxiTrace secret key.'
            );

            return false;
        }

        return true;
    }

    /**
     * @param mixed $headers Response headers as Magento's curl client returns them.
     */
    private function costKeyUnverified(mixed $headers): bool
    {
        if (!is_array($headers)) {
            return false;
        }

        foreach ($headers as $name => $value) {
            if (strtolower(trim((string) $name)) !== self::COST_KEY_HEADER) {
                continue;
            }
            foreach ((array) $value as $one) {
                if (strtolower(trim((string) $one)) === 'unverified') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Looks the public key up in the AxiTrace panel.
     *
     * @return array{found: bool, domain: string} `domain` is the workspace's own verified
     *         tracking domain, '' when it has none (the usual case).
     *
     * @throws IngestionUnreachableException When the panel gave no usable answer.
     */
    public function lookUpWorkspace(string $workspacePublicKey): array
    {
        [$statusCode, $body] = $this->get(
            $this->panelUrl->to('/api/public/workspace/tracking-domain?key=' . rawurlencode($workspacePublicKey))
        );
        $answer = json_decode($body, true, 8);
        $error = is_array($answer) ? ($answer['error'] ?? null) : null;

        if ($statusCode === 200 && is_array($answer) && !empty($answer['success'])) {
            return ['found' => true, 'domain' => (string) ($answer['domain'] ?? '')];
        }
        // The workspace exists and uses the AxiTrace tracking domain.
        if ($error === 'no_default_domain_configured') {
            return ['found' => true, 'domain' => ''];
        }
        if ($error === 'workspace_not_found') {
            return ['found' => false, 'domain' => ''];
        }

        throw new IngestionUnreachableException('HTTP ' . $statusCode . ' from axitrace.com', null, $statusCode);
    }

    /**
     * Asks the address that receives the events whether it is up.
     *
     * @throws IngestionUnreachableException
     */
    public function checkHealth(?int $storeId = null): void
    {
        $url = $this->config->getApiBaseUrl($storeId);
        [$statusCode] = $this->get($url . '/health');
        if ($statusCode !== 200) {
            throw new IngestionUnreachableException('HTTP ' . $statusCode . ' from ' . $url, null, $statusCode);
        }
    }

    /**
     * @return array{int, string} Status code and body.
     *
     * @throws IngestionUnreachableException
     */
    private function get(string $url): array
    {
        $curl = $this->curlFactory->create();
        $curl->setOption(CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        $curl->setOption(CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);
        $curl->setOption(CURLOPT_RETURNTRANSFER, true);
        $curl->setOption(CURLOPT_FAILONERROR, false);
        SingleResponse::enforce($curl);
        $curl->addHeader('Accept', 'application/json');

        try {
            $curl->get($url);
        } catch (\Throwable $e) {
            throw new IngestionUnreachableException('network error: ' . $e->getMessage(), $e);
        }

        return [(int) $curl->getStatus(), (string) $curl->getBody()];
    }
}
