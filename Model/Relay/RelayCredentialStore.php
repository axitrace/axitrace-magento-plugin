<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Relay;

use AxiTrace\Tracking\Model\Relay\Core\RelayCredentials;
use Magento\Framework\FlagManager;

/**
 * Keeps the store's relay key and relay query parameter in Magento's flag table
 * (one value for the whole installation: every store view answers the relay on
 * its own base URL with the same parameter).
 *
 * The flag table (not core_config_data) holds it because it is written by the
 * setup patch and read fresh, without a config cache flush. The key never reaches
 * a storefront page; the page only carries the parameter.
 *
 * `claim_pending` is set when new credentials were generated and cleared once a
 * store domain claim carried the key, so the next cron run sends it to AxiTrace
 * (StoreDomainClaimer::claimIfNeverClaimed).
 *
 * Shape: {key: string, param: string, claim_pending: bool}
 */
class RelayCredentialStore
{
    public const FLAG_CODE = 'axitrace_relay';

    public function __construct(private readonly FlagManager $flagManager)
    {
    }

    /**
     * The stored credentials, or null when none (or malformed ones) are stored.
     */
    public function load(): ?RelayCredentials
    {
        $value = $this->raw();

        return $value === null ? null : RelayCredentials::fromStored($value['key'] ?? null, $value['param'] ?? null);
    }

    /**
     * Saves fresh credentials; AxiTrace learns the key with the next claim.
     */
    public function save(RelayCredentials $credentials): void
    {
        $this->flagManager->saveFlag(self::FLAG_CODE, [
            'key'           => $credentials->key,
            'param'         => $credentials->param,
            'claim_pending' => true,
        ]);
    }

    /**
     * True when the stored key has not yet travelled in a store domain claim.
     */
    public function isClaimPending(): bool
    {
        $value = $this->raw();

        return $value !== null && !empty($value['claim_pending']) && $this->load() !== null;
    }

    /**
     * Records that a successful claim carried the stored key.
     */
    public function markClaimed(): void
    {
        $value = $this->raw();
        if ($value === null || empty($value['claim_pending'])) {
            return;
        }
        $value['claim_pending'] = false;
        $this->flagManager->saveFlag(self::FLAG_CODE, $value);
    }

    /**
     * Removes the credentials (module uninstall).
     */
    public function delete(): void
    {
        $this->flagManager->deleteFlag(self::FLAG_CODE);
    }

    /**
     * @return array<mixed>|null
     */
    private function raw(): ?array
    {
        $value = $this->flagManager->getFlagData(self::FLAG_CODE);

        return is_array($value) ? $value : null;
    }
}
