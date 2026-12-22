<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Domain;

use AxiTrace\Tracking\Model\HttpClient\SingleResponse;
use AxiTrace\Tracking\Model\Normalizer\OrderEventNormalizer;
use AxiTrace\Tracking\Model\Panel\PanelUrl;
use AxiTrace\Tracking\Model\Relay\Core\RelayCredentials;
use AxiTrace\Tracking\Model\Relay\RelayBootstrap;
use AxiTrace\Tracking\Model\Relay\RelayCredentialStore;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Psr\Log\LoggerInterface;

/**
 * Asks AxiTrace to verify the storefront hosts, so the browser events of every
 * store view are accepted without the merchant adding the domain by hand.
 *
 * AxiTrace accepts browser events (page views, add-to-cart, checkout) only from
 * verified domains of the workspace. Without a verified domain they are dropped
 * while server-side purchases still arrive, so nothing looks broken.
 *
 * Flow: one POST https://axitrace.com/api/public/store-domains/claim per public key
 * with the hosts of its store views (plus the secret key as HTTP Basic when set).
 * AxiTrace then fetches /axitrace/domain/proof on each host (Controller\Domain\Proof).
 * The claim goes to the panel (PanelUrl), never to the ingestion API base URL.
 *
 * Runs on save of the AxiTrace configuration section, once a day from cron, on the
 * first cron run after install or upgrade when nothing is stored yet, and from the
 * "Verify store domain" button. A failed claim is stored for the status shown in the
 * configuration and logged; the callers run it through FailureGuard.
 *
 * With the secret key set, the claim also carries the installation's relay key
 * (`relay_key`, Model/Relay); AxiTrace keeps it pending until the proof serves its
 * fingerprint, then the shop-domain relay is trusted. Freshly generated relay
 * credentials make the 15-minute cron claim once more, so the key arrives soon.
 */
class StoreDomainClaimer
{
    public const CLAIM_PATH = '/api/public/store-domains/claim';

    private const MAX_HOSTS_PER_CLAIM     = 10;
    private const CONNECT_TIMEOUT_SECONDS = 5;
    private const REQUEST_TIMEOUT_SECONDS = 20;

    public function __construct(
        private readonly StoreHosts $storeHosts,
        private readonly StoreDomainStatusStore $statusStore,
        private readonly CurlFactory $curlFactory,
        private readonly DateTime $dateTime,
        private readonly LoggerInterface $logger,
        private readonly PanelUrl $panelUrl,
        private readonly RelayBootstrap $relay,
        private readonly RelayCredentialStore $relayCredentials,
    ) {
    }

    /**
     * Claims only when no claim outcome was ever stored (install or upgrade), or
     * when the relay key generated since then has not travelled in a claim yet.
     */
    public function claimIfNeverClaimed(): void
    {
        if ($this->statusStore->load() === null || ($this->relayCredentials->isClaimPending() && $this->hasSecretKey())) {
            $this->claim();
        }
    }

    /**
     * AxiTrace takes the relay key only from a claim signed with the secret key.
     */
    private function hasSecretKey(): bool
    {
        return array_filter(array_column($this->storeHosts->groupsByPublicKey(), 'secret_key')) !== [];
    }

    /**
     * Claims every storefront host now and stores the outcome.
     *
     * @return array{checked_at: int, hosts: list<array{host: string, status: string, reason: string|null, browser_events_rejected: bool}>, error: string|null}
     */
    public function claim(): array
    {
        $groups = $this->storeHosts->groupsByPublicKey();
        if ($groups === []) {
            return $this->store([], 'no_public_key');
        }

        $relay = $this->relay->provision();
        $previous = $this->statusStore->load();
        $hosts = [];
        $error = null;
        $relayKeySent = false;
        foreach ($groups as $publicKey => $group) {
            foreach (array_chunk($group['hosts'], self::MAX_HOSTS_PER_CLAIM) as $chunk) {
                $outcome = $this->post((string) $publicKey, $group['secret_key'], $chunk, $relay);
                if ($outcome['error'] !== null) {
                    $error ??= $outcome['error'];
                    $hosts = array_merge($hosts, self::previousEntries($previous, $chunk));
                    continue;
                }
                $relayKeySent = $relayKeySent || ($relay !== null && $group['secret_key'] !== '');
                $hosts = array_merge($hosts, $outcome['hosts']);
            }
        }
        if ($relayKeySent && $error === null) {
            $this->relayCredentials->markClaimed();
        }

        return $this->store($hosts, $error);
    }

    /**
     * @param list<string> $hosts
     * @return array{hosts: list<array{host: string, status: string, reason: string|null, browser_events_rejected: bool}>, error: string|null}
     */
    private function post(string $publicKey, string $secretKey, array $hosts, ?RelayCredentials $relay): array
    {
        $curl = $this->curlFactory->create();
        $curl->setOption(CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        $curl->setOption(CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);
        $curl->setOption(CURLOPT_RETURNTRANSFER, true);
        $curl->setOption(CURLOPT_FAILONERROR, false);
        SingleResponse::enforce($curl);
        $curl->addHeader('Content-Type', 'application/json');
        $curl->addHeader('Accept', 'application/json');
        $curl->addHeader('User-Agent', 'AxiTrace-Magento/' . OrderEventNormalizer::PLUGIN_VERSION);
        if ($secretKey !== '') {
            $curl->addHeader('Authorization', 'Basic ' . base64_encode($secretKey . ':'));
        }

        $payload = [
            'public_key' => $publicKey,
            'platform'   => DomainProof::PLATFORM,
            'hosts'      => $hosts,
        ];
        if ($secretKey !== '' && $relay !== null) {
            // Accepted by AxiTrace only in a claim authenticated with the secret key.
            $payload['relay_key'] = $relay->key;
        }
        $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);

        try {
            $curl->post($this->panelUrl->to(self::CLAIM_PATH), $body);
        } catch (\Throwable $e) {
            $this->logger->error('AxiTrace store domain claim: AxiTrace could not be reached: ' . $e::class . ': ' . $e->getMessage());

            return ['hosts' => [], 'error' => 'unreachable'];
        }

        $status = (int) $curl->getStatus();
        $json = json_decode((string) $curl->getBody(), true);
        if ($status !== 200 || !is_array($json) || empty($json['success']) || !is_array($json['hosts'] ?? null)) {
            $error = is_array($json) && is_string($json['error'] ?? null) ? $json['error'] : 'http_' . $status;
            $this->logger->error(sprintf(
                'AxiTrace store domain claim refused: HTTP %d %s (hosts: %s)',
                $status,
                $error,
                implode(', ', $hosts)
            ));

            return ['hosts' => [], 'error' => $error];
        }

        return ['hosts' => StoreDomainStatusStore::hostsOf($json['hosts']), 'error' => null];
    }

    /**
     * The last known entries of these hosts, so a failed claim does not erase them.
     *
     * @param array{checked_at: int, hosts: list<array{host: string, status: string, reason: string|null, browser_events_rejected: bool}>, error: string|null}|null $previous
     * @param list<string> $hosts
     * @return list<array{host: string, status: string, reason: string|null, browser_events_rejected: bool}>
     */
    private static function previousEntries(?array $previous, array $hosts): array
    {
        if ($previous === null) {
            return [];
        }

        return array_values(array_filter(
            $previous['hosts'],
            static fn (array $entry): bool => in_array($entry['host'], $hosts, true)
        ));
    }

    /**
     * @param list<array{host: string, status: string, reason: string|null, browser_events_rejected: bool}> $hosts
     * @return array{checked_at: int, hosts: list<array{host: string, status: string, reason: string|null, browser_events_rejected: bool}>, error: string|null}
     */
    private function store(array $hosts, ?string $error): array
    {
        $status = [
            'checked_at' => (int) $this->dateTime->gmtTimestamp(),
            'hosts'      => $hosts,
            'error'      => $error,
        ];
        $this->statusStore->save($status);

        return $status;
    }
}
