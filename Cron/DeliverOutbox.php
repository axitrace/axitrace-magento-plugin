<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Cron;

use AxiTrace\Tracking\Model\Capture\OutboxReconciler;
use AxiTrace\Tracking\Model\Delivery\OutboxProcessor;
use AxiTrace\Tracking\Model\Safety\FailureGuard;

/**
 * Cron entry points of the outbox (etc/crontab.xml): `execute` every minute sends what
 * was recorded, `reconcile` every 15 minutes records paid orders that were missed.
 */
class DeliverOutbox
{
    public function __construct(
        private readonly OutboxProcessor $processor,
        private readonly OutboxReconciler $reconciler,
        private readonly FailureGuard $guard,
    ) {
    }

    public function execute(): void
    {
        $this->guard->run('sending recorded purchases', fn () => $this->processor->run());
    }

    public function reconcile(): void
    {
        $this->guard->run('looking for purchases that were not recorded', fn () => $this->reconciler->run());
    }
}
