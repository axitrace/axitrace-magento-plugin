<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Setup\Patch\Data;

use AxiTrace\Tracking\Model\Relay\RelayBootstrap;
use AxiTrace\Tracking\Model\Relay\RelayCredentialStore;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Framework\Setup\Patch\PatchRevertableInterface;

/**
 * Generates the installation's relay key and relay query parameter on install and
 * on the first `setup:upgrade` after updating from a version without them. Stored
 * credentials are kept. The new key is claim-pending: the next cron run claims the
 * store domains with it (StoreDomainClaimer::claimIfNeverClaimed).
 *
 * Makes no network call (setup must work offline). A failure is logged as critical
 * and the relay stays off; every later claim tries again (RelayBootstrap::provision).
 *
 * `revert()` (module:uninstall) removes the credentials.
 */
class GenerateRelayCredentials implements DataPatchInterface, PatchRevertableInterface
{
    public function __construct(
        private readonly RelayBootstrap $bootstrap,
        private readonly RelayCredentialStore $credentials,
    ) {
    }

    public function apply(): self
    {
        $this->bootstrap->provision();

        return $this;
    }

    public function revert(): void
    {
        $this->credentials->delete();
    }

    /**
     * @return list<string>
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    public function getAliases(): array
    {
        return [];
    }
}
