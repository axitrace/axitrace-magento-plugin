<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Delivery;

/**
 * What became of one outbox row that did not fail: sent (perhaps with a note the
 * merchant should see), skipped for good, or left for a later run. A failure is an
 * exception.
 */
class DeliveryOutcome
{
    private function __construct(
        public readonly bool $sent,
        public readonly bool $waiting,
        public readonly ?string $note,
        public readonly int $payloadBytes,
    ) {
    }

    public static function sent(int $payloadBytes, ?string $note = null): self
    {
        return new self(true, false, $note, $payloadBytes);
    }

    public static function skipped(string $reason): self
    {
        return new self(false, false, $reason, 0);
    }

    public static function waiting(): self
    {
        return new self(false, true, null, 0);
    }
}
