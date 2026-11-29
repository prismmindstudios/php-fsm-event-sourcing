<?php

declare(strict_types=1);

namespace GalacticParcel\Legacy;

/**
 * ANTI-PATTERN EXAMPLE ("Boolean Soup")
 *
 * Six independent booleans create 2^6 = 64 representable combinations, even
 * though only 7 lifecycle states are valid in our domain. A single forgotten
 * guard allows impossible states (e.g., cancelled + unpaid + shipped + refunded).
 */
final class LegacyOrder
{
    public bool $isPaid = false;
    public bool $isPacked = false;
    public bool $isShipped = false;
    public bool $isDelivered = false;
    public bool $isCancelled = false;
    public bool $isRefunded = false;

    public function __construct(
        public readonly string $id,
        public readonly int $totalCents,
    ) {}

    public function cancel(): void
    {
        $this->isCancelled = true;
    }

    public function ship(): void
    {
        // Bug: forgot to check !$this->isCancelled && $this->isPacked
        $this->isShipped = true;
    }

    public function refund(): void
    {
        // Bug: forgot to check $this->isPaid && !$this->isShipped
        $this->isRefunded = true;
    }
}
