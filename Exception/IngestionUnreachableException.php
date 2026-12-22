<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Exception;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

/**
 * Raised when a request to AxiTrace did not succeed: no connection (DNS, TCP, TLS,
 * timeout; HTTP status 0) or an answer outside 2xx. The delivery cron marks the row
 * failed and tries again later.
 */
class IngestionUnreachableException extends LocalizedException
{
    public function __construct(string $reason, ?\Throwable $previous = null, private readonly int $httpStatus = 0)
    {
        parent::__construct(
            new Phrase('AxiTrace ingestion-api unreachable: %1', [$reason]),
            // LocalizedException takes only an \Exception as its cause.
            $previous instanceof \Exception ? $previous : null
        );
    }

    /**
     * True when AxiTrace as a whole does not answer now (no connection, 429, 5xx), as
     * opposed to refusing this one request: the next rows would fail the same way.
     */
    public function isOutage(): bool
    {
        return $this->httpStatus === 0 || $this->httpStatus === 429 || $this->httpStatus >= 500;
    }
}
