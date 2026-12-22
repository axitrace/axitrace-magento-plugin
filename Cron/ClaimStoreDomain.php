<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Cron;

use AxiTrace\Tracking\Model\Domain\StoreDomainClaimer;
use AxiTrace\Tracking\Model\Safety\FailureGuard;

/**
 * Cron entry points of the store domain claim (etc/crontab.xml):
 * `execute` once a day, `executeIfNeverClaimed` every 15 minutes, which claims only
 * while no outcome is stored, so a store that installed or upgraded the module but
 * never saves its configuration is still verified on the next cron run.
 */
class ClaimStoreDomain
{
    public function __construct(
        private readonly StoreDomainClaimer $claimer,
        private readonly FailureGuard $guard,
    ) {
    }

    public function execute(): void
    {
        $this->guard->run('daily store domain claim', fn () => $this->claimer->claim());
    }

    public function executeIfNeverClaimed(): void
    {
        $this->guard->run('first store domain claim', fn () => $this->claimer->claimIfNeverClaimed());
    }
}
