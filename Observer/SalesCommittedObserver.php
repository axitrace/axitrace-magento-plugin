<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Observer;

use AxiTrace\Tracking\Model\Capture\OrderCapture;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * *_save_commit_after of orders and credit memos: writes what the save queued.
 *
 * MUST NOT throw: an exception here would break the shop's own save. OrderCapture comes
 * as a generated proxy (etc/di.xml), so nothing of it is built outside the guard.
 */
class SalesCommittedObserver implements ObserverInterface
{
    public function __construct(
        private readonly OrderCapture $capture,
        private readonly FailureGuard $guard,
    ) {
    }

    public function execute(Observer $observer): void
    {
        $this->guard->run('recording after commit', function (): void {
            $this->capture->committed();
        });
    }
}
