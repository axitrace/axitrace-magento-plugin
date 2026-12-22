<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Capture;

use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Framework\App\ResourceConnection;

/**
 * Runs the module's own database writes after the shop's transaction is over.
 *
 * Order, invoice and credit memo events are dispatched inside the transaction that
 * saves the order. A failed write there cannot be repaired by a catch block: a
 * model save that fails marks Magento's outer transaction as rolled back, so the
 * shop's own commit throws and the order is lost, and a deadlock rolls the order
 * back in the database. So nothing is written there. The work is queued in memory
 * and run
 *   1. when the order or credit memo reports its commit (*_save_commit_after), and
 *   2. at the end of the request, for the code paths that commit the connection
 *      directly and never report it (Magento's own refund service is one).
 *
 * A job says whether it found its row in the database (true). One that did not - the
 * shop has not committed it yet, or has rolled it back - is tried again after the next
 * commits and at the end of the request, and then dropped.
 */
class AfterCommitRunner
{
    /** Keeps a long import that rolls orders back from collecting jobs for ever. */
    private const MAX_TRIES = 5;

    /** @var array<string, callable(): bool> */
    private array $jobs = [];

    /** @var array<string, int> How often a job did not find its row. */
    private array $misses = [];

    private bool $shutdownRegistered = false;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly FailureGuard $guard,
    ) {
    }

    /**
     * @param string           $key Two jobs with one key are the same work; the last one wins.
     * @param callable(): bool $job
     */
    public function add(string $key, callable $job): void
    {
        $this->jobs[$key] = $job;

        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the only hook after every commit path
            register_shutdown_function(fn () => $this->finish());
        }
    }

    /**
     * Runs the queued jobs unless a transaction is still open.
     */
    public function flush(): void
    {
        if ($this->jobs === [] || $this->isTransactionOpen()) {
            return;
        }

        foreach ($this->jobs as $key => $job) {
            $done = $this->guard->run('recording ' . $key, $job, true);
            $this->misses[$key] = ($this->misses[$key] ?? 0) + 1;
            if ($done || $this->misses[$key] >= self::MAX_TRIES) {
                unset($this->jobs[$key], $this->misses[$key]);
            }
        }
    }

    /**
     * End of the request: the last attempt. A transaction that is still open here is
     * rolled back by the database, so its jobs are dropped with it.
     */
    public function finish(): void
    {
        $this->guard->run('recording after the request', function (): void {
            $this->flush();
            $this->jobs = [];
        });
    }

    private function isTransactionOpen(): bool
    {
        return $this->resource->getConnection()->getTransactionLevel() > 0
            || $this->resource->getConnection('sales')->getTransactionLevel() > 0;
    }
}
