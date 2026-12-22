<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Logger;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * The module's logger: writes to var/log/axitrace.log and never throws.
 *
 * Monolog throws when the log file cannot be opened, for example after a
 * `bin/magento` run as root left it unwritable for the web server. Every failure
 * of this module is reported from a catch block, so a throwing logger would turn a
 * handled failure into a broken checkout. When the log file cannot be written the
 * message goes to PHP's own error log instead.
 */
class SafeLogger extends AbstractLogger
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * Parameters are untyped on purpose: psr/log 1, 2 and 3 declare them differently
     * and Magento 2.4.6 - 2.4.9 install different majors.
     *
     * @param mixed $level
     * @param string|\Stringable $message
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (\Throwable $e) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the module log itself is broken
            error_log(
                'AxiTrace [' . (is_scalar($level) ? (string) $level : 'log') . '] ' . (string) $message
                . ' (var/log/axitrace.log is not writable: ' . $e::class . ': ' . $e->getMessage() . ')'
            );
        }
    }
}
