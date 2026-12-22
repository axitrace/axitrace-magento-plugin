<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Safety;

use Psr\Log\LoggerInterface;

/**
 * The one boundary between the shop and this module: whatever fails inside is
 * logged critical with its class and message and never reaches Magento.
 *
 * Every entry point that runs inside a shopper's or an administrator's request
 * (observers, blocks, the CSP collector, the relay router) does its work through
 * run(), and gets its heavy collaborators as generated proxies, so an error while
 * they are constructed is thrown inside the callback and caught here too.
 */
class FailureGuard
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * @template T
     *
     * @param string        $what     What was being done, for the log ("order capture").
     * @param callable(): T $callback
     * @param T             $fallback Returned when the callback failed.
     *
     * @return T
     */
    public function run(string $what, callable $callback, mixed $fallback = null): mixed
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            $this->logger->critical(
                'AxiTrace: ' . $what . ' failed, the shop continues without it: '
                . $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine(),
                ['exception' => $e]
            );

            return $fallback;
        }
    }
}
