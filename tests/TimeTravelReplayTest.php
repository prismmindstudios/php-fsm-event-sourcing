<?php

declare(strict_types=1);

namespace GalacticParcel\Tests;

use DateTimeImmutable;
use GalacticParcel\Domain\Order;
use GalacticParcel\Domain\OrderStatus;
use GalacticParcel\Infrastructure\SqliteEventStore;
use GalacticParcel\Projection\RevenueReportProjection;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TimeTravelReplayTest extends TestCase
{
    private SqliteEventStore $store;

    protected function setUp(): void
    {
        $this->store = new SqliteEventStore(new PDO('sqlite::memory:'));
    }

    public function test_persist_and_reconstitute_order_from_sqlite_event_store(): void
    {
        $t0 = new DateTimeImmutable('2026-11-28T10:00:00+00:00');
        $order = Order::create('GPS-4042', 'New Mars Colony', 4999, $t0);
        $order->capturePayment(4999, $t0->modify('+2 minutes'));
        $order->pack('ORBITAL-HUB-7', $t0->modify('+15 minutes'));
        $order->ship('WARP-9942', $t0->modify('+1 hour'));

        $uncommitted = $order->releaseEvents();
        self::assertCount(4, $uncommitted);
        self::assertSame([], $order->releaseEvents(), 'Releasing events must clear the buffer.');

        $this->store->append($order->id(), $uncommitted, 0);

        $reloadedEvents = $this->store->load('GPS-4042');
        $rehydrated = Order::reconstituteFromHistory($reloadedEvents);

        self::assertSame('GPS-4042', $rehydrated->id());
        self::assertSame('New Mars Colony', $rehydrated->destination());
        self::assertSame(4999, $rehydrated->totalCents());
        self::assertSame(OrderStatus::Shipped, $rehydrated->status());
        self::assertSame('ORBITAL-HUB-7', $rehydrated->warehouseId());
        self::assertSame('WARP-9942', $rehydrated->trackingCode());
        self::assertSame(4, $rehydrated->version());
        self::assertSame([], $rehydrated->releaseEvents(), 'Reconstituting must never record new events.');
    }

    public function test_time_travel_by_version_and_timestamp(): void
    {
        $order = Order::create('GPS-777', 'Titan', 9900, new DateTimeImmutable('2026-11-28T10:00:00+00:00'));
        $order->capturePayment(9900, new DateTimeImmutable('2026-11-28T10:02:00+00:00'));
        $order->pack('ORBITAL-HUB-7', new DateTimeImmutable('2026-11-28T10:15:00+00:00'));
        $order->ship('WARP-777', new DateTimeImmutable('2026-11-28T11:00:00+00:00'));
        $order->deliver(new DateTimeImmutable('2026-11-28T14:00:00+00:00'));

        $this->store->append($order->id(), $order->releaseEvents(), 0);
        $stream = $this->store->load('GPS-777');

        // Rewind to v2 (Paid)
        $atV2 = Order::reconstituteUpToVersion($stream, 2);
        self::assertSame(OrderStatus::Paid, $atV2->status());
        self::assertNull($atV2->warehouseId());
        self::assertNull($atV2->trackingCode());

        // Rewind to 10:20:00 (after Packed at 10:15, before Shipped at 11:00)
        $atTenTwenty = Order::reconstituteAt($stream, new DateTimeImmutable('2026-11-28T10:20:00+00:00'));
        self::assertSame(OrderStatus::Packed, $atTenTwenty->status());
        self::assertSame('ORBITAL-HUB-7', $atTenTwenty->warehouseId());
        self::assertNull($atTenTwenty->trackingCode());
        self::assertSame(3, $atTenTwenty->version());
    }

    public function test_optimistic_concurrency_rejects_conflicting_version_writes(): void
    {
        $t0 = new DateTimeImmutable('2026-11-28T10:00:00+00:00');
        $initial = Order::create('GPS-RACE', 'Mars', 3000, $t0);
        $initial->capturePayment(3000, $t0->modify('+1 minute'));
        $initial->pack('HUB-1', $t0->modify('+5 minutes'));
        $this->store->append('GPS-RACE', $initial->releaseEvents(), 0);

        // Two concurrent requests load version 3 simultaneously
        $stream = $this->store->load('GPS-RACE');
        $writerA = Order::reconstituteFromHistory($stream);
        $writerB = Order::reconstituteFromHistory($stream);

        // Writer A ships the parcel -> commits version 4
        $writerA->ship('WARP-WIN', $t0->modify('+10 minutes'));
        $this->store->append('GPS-RACE', $writerA->releaseEvents(), 3);

        // Writer B attempts to refund based on stale version 3 -> must fail!
        $writerB->refund('Stale refund attempt', $t0->modify('+10 minutes'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Concurrency conflict for aggregate "GPS-RACE" at expected version 3.');

        $this->store->append('GPS-RACE', $writerB->releaseEvents(), 3);
    }

    public function test_retroactive_revenue_report_projection(): void
    {
        $t0 = new DateTimeImmutable('2026-11-28T10:00:00+00:00');

        // Order A: $100.00 paid & packed at HUB-1
        $a = Order::create('GPS-A', 'Mars', 10000, $t0);
        $a->capturePayment(10000, $t0->modify('+1 minute'));
        $a->pack('HUB-1', $t0->modify('+5 minutes'));
        $this->store->append($a->id(), $a->releaseEvents(), 0);

        // Order B: $50.00 paid, packed at HUB-1, then refunded
        $b = Order::create('GPS-B', 'Titan', 5000, $t0);
        $b->capturePayment(5000, $t0->modify('+1 minute'));
        $b->pack('HUB-1', $t0->modify('+5 minutes'));
        $b->refund('Damaged', $t0->modify('+20 minutes'));
        $this->store->append($b->id(), $b->releaseEvents(), 0);

        // Order C: $25.00 paid & packed at HUB-2
        $c = Order::create('GPS-C', 'Europa', 2500, $t0);
        $c->capturePayment(2500, $t0->modify('+1 minute'));
        $c->pack('HUB-2', $t0->modify('+5 minutes'));
        $this->store->append($c->id(), $c->releaseEvents(), 0);

        $projection = new RevenueReportProjection();
        $projection->project($this->store->loadAll());

        self::assertSame(17500, $projection->grossRevenueCents());
        self::assertSame(5000, $projection->totalRefundedCents());
        self::assertSame(12500, $projection->netRevenueCents());
        self::assertSame(3, $projection->paidOrdersCount());
        self::assertSame(1, $projection->refundedOrdersCount());
        self::assertSame(33.33, $projection->refundRatePercent());
        self::assertSame(['HUB-1' => 2, 'HUB-2' => 1], $projection->ordersPerWarehouse());
    }
}
