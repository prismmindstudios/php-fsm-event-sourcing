<?php

declare(strict_types=1);

namespace GalacticParcel\Projection;

use GalacticParcel\Domain\Event\DomainEvent;
use GalacticParcel\Domain\Event\OrderPacked;
use GalacticParcel\Domain\Event\OrderRefunded;
use GalacticParcel\Domain\Event\PaymentCaptured;

/**
 * Retroactive Read Model (CQRS Projection) hydrated purely from Domain Events.
 *
 * Computes gross revenue, total refunds, net revenue, refund rate, and
 * warehouse packing throughput without touching any write-side tables.
 */
final class RevenueReportProjection
{
    private int $grossRevenueCents = 0;
    private int $totalRefundedCents = 0;
    private int $paidOrdersCount = 0;
    private int $refundedOrdersCount = 0;

    /** @var array<string, int> */
    private array $ordersPerWarehouse = [];

    /**
     * @param iterable<DomainEvent> $events
     */
    public function project(iterable $events): void
    {
        foreach ($events as $event) {
            match ($event::class) {
                PaymentCaptured::class => $this->onPaymentCaptured($event),
                OrderRefunded::class   => $this->onOrderRefunded($event),
                OrderPacked::class     => $this->onOrderPacked($event),
                default                => null, // Ignore events irrelevant to this report
            };
        }
    }

    private function onPaymentCaptured(PaymentCaptured $event): void
    {
        $this->grossRevenueCents += $event->amountCents;
        $this->paidOrdersCount++;
    }

    private function onOrderRefunded(OrderRefunded $event): void
    {
        $this->totalRefundedCents += $event->amountCents;
        $this->refundedOrdersCount++;
    }

    private function onOrderPacked(OrderPacked $event): void
    {
        $this->ordersPerWarehouse[$event->warehouseId] = ($this->ordersPerWarehouse[$event->warehouseId] ?? 0) + 1;
    }

    public function grossRevenueCents(): int
    {
        return $this->grossRevenueCents;
    }

    public function totalRefundedCents(): int
    {
        return $this->totalRefundedCents;
    }

    public function netRevenueCents(): int
    {
        return $this->grossRevenueCents - $this->totalRefundedCents;
    }

    public function paidOrdersCount(): int
    {
        return $this->paidOrdersCount;
    }

    public function refundedOrdersCount(): int
    {
        return $this->refundedOrdersCount;
    }

    public function refundRatePercent(): float
    {
        if ($this->paidOrdersCount === 0) {
            return 0.0;
        }

        return round(($this->refundedOrdersCount / $this->paidOrdersCount) * 100, 2);
    }

    /**
     * Returns warehouse IDs sorted descending by packed parcel count.
     *
     * @return array<string, int>
     */
    public function ordersPerWarehouse(): array
    {
        $sorted = $this->ordersPerWarehouse;
        arsort($sorted);

        return $sorted;
    }
}
