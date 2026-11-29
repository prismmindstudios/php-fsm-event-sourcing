<?php

declare(strict_types=1);

final class LegacyOrder
{
    public bool $isPaid = false;
    public bool $isPacked = false;
    public bool $isShipped = false;
    public bool $isDelivered = false;
    public bool $isCancelled = false;
    public bool $isRefunded = false;

    public function cancel(): void
    {
        $this->isCancelled = true;
    }

    public function ship(): void
    {
        // Oops: forgot to check !$this->isCancelled and $this->isPacked!
        $this->isShipped = true;
    }

    public function refund(): void
    {
        // Oops: forgot to check $this->isPaid and !$this->isShipped!
        $this->isRefunded = true;
    }
}
