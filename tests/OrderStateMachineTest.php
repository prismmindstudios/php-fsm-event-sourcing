<?php

declare(strict_types=1);

namespace GalacticParcel\Tests;

use DateTimeImmutable;
use GalacticParcel\Domain\Exception\InvalidStateTransitionException;
use GalacticParcel\Domain\Order;
use GalacticParcel\Domain\OrderStatus;
use GalacticParcel\Legacy\LegacyOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderStateMachineTest extends TestCase
{
    public function test_legacy_boolean_soup_allows_impossible_corrupted_state(): void
    {
        $legacy = new LegacyOrder('GPS-BUG', 4999);
        $legacy->cancel();
        $legacy->ship();
        $legacy->refund();

        // Proves the anti-pattern: unpaid, cancelled, shipped, and refunded all at once!
        self::assertFalse($legacy->isPaid);
        self::assertTrue($legacy->isCancelled);
        self::assertTrue($legacy->isShipped);
        self::assertTrue($legacy->isRefunded);
    }

    public function test_happy_path_from_draft_to_delivered(): void
    {
        $t0 = new DateTimeImmutable('2026-11-28T10:00:00+00:00');
        $order = Order::create('GPS-4042', 'New Mars Colony', 4999, $t0);

        self::assertSame(OrderStatus::Draft, $order->status());
        self::assertFalse($order->status()->isTerminal());

        $order->capturePayment(4999, $t0->modify('+2 minutes'));
        self::assertSame(OrderStatus::Paid, $order->status());

        $order->pack('ORBITAL-HUB-7', $t0->modify('+15 minutes'));
        self::assertSame(OrderStatus::Packed, $order->status());
        self::assertSame('ORBITAL-HUB-7', $order->warehouseId());

        $order->ship('WARP-9942', $t0->modify('+1 hour'));
        self::assertSame(OrderStatus::Shipped, $order->status());
        self::assertSame('WARP-9942', $order->trackingCode());

        $deliveredAt = $t0->modify('+4 hours');
        $order->deliver($deliveredAt);
        self::assertSame(OrderStatus::Delivered, $order->status());
        self::assertEquals($deliveredAt, $order->deliveredAt());
        self::assertSame(5, $order->version());
    }

    public function test_guard_blocks_mismatched_payment_amount(): void
    {
        $now = new DateTimeImmutable('2026-11-28T10:00:00+00:00');
        $order = Order::create('GPS-5001', 'Lunar Base', 5000, $now);

        $this->expectException(InvalidStateTransitionException::class);
        $this->expectExceptionMessage('Expected 5000 cents, received 4999 cents.');

        $order->capturePayment(4999, $now->modify('+1 minute'));
    }

    public function test_shipped_order_cannot_be_directly_refunded_while_in_transit(): void
    {
        $t0 = new DateTimeImmutable('2026-11-28T10:00:00+00:00');
        $order = Order::create('GPS-5002', 'Europa Station', 7500, $t0);
        $order->capturePayment(7500, $t0->modify('+1 minute'));
        $order->pack('ORBITAL-HUB-7', $t0->modify('+10 minutes'));
        $order->ship('WARP-1001', $t0->modify('+30 minutes'));

        $this->expectException(InvalidStateTransitionException::class);
        $this->expectExceptionMessage('Cannot transition order from "shipped" to "refunded".');

        $order->refund('Changed mind mid-flight', $t0->modify('+45 minutes'));
    }

    public function test_delivered_order_refund_allowed_within_30_days_and_blocked_after(): void
    {
        $t0 = new DateTimeImmutable('2026-11-01T10:00:00+00:00');

        // Within 30 days -> allowed
        $eligible = Order::create('GPS-5003', 'Mars', 2000, $t0);
        $eligible->capturePayment(2000, $t0->modify('+1 minute'));
        $eligible->pack('HUB-1', $t0->modify('+2 minutes'));
        $eligible->ship('WARP-1', $t0->modify('+3 minutes'));
        $eligible->deliver($t0->modify('+1 day'));
        $eligible->refund('Damaged crate', $t0->modify('+15 days'));

        self::assertSame(OrderStatus::Refunded, $eligible->status());
        self::assertTrue($eligible->status()->isTerminal());

        // Day 31 -> blocked by guard
        $expired = Order::create('GPS-5004', 'Mars', 2000, $t0);
        $expired->capturePayment(2000, $t0->modify('+1 minute'));
        $expired->pack('HUB-1', $t0->modify('+2 minutes'));
        $expired->ship('WARP-2', $t0->modify('+3 minutes'));
        $expired->deliver($t0->modify('+1 day'));

        $this->expectException(InvalidStateTransitionException::class);
        $this->expectExceptionMessage('Exceeded the 30-day post-delivery return window.');

        $expired->refund('Too late', $t0->modify('+32 days'));
    }

    /**
     * @return iterable<string, array{OrderStatus, OrderStatus, bool}>
     */
    public static function transitionMatrixProvider(): iterable
    {
        yield 'Draft -> Paid (legal)'            => [OrderStatus::Draft, OrderStatus::Paid, true];
        yield 'Draft -> Cancelled (legal)'       => [OrderStatus::Draft, OrderStatus::Cancelled, true];
        yield 'Draft -> Shipped (illegal)'       => [OrderStatus::Draft, OrderStatus::Shipped, false];
        yield 'Draft -> Refunded (illegal)'      => [OrderStatus::Draft, OrderStatus::Refunded, false];
        yield 'Paid -> Packed (legal)'           => [OrderStatus::Paid, OrderStatus::Packed, true];
        yield 'Paid -> Refunded (legal)'         => [OrderStatus::Paid, OrderStatus::Refunded, true];
        yield 'Paid -> Cancelled (illegal)'      => [OrderStatus::Paid, OrderStatus::Cancelled, false];
        yield 'Packed -> Shipped (legal)'        => [OrderStatus::Packed, OrderStatus::Shipped, true];
        yield 'Packed -> Refunded (legal)'       => [OrderStatus::Packed, OrderStatus::Refunded, true];
        yield 'Shipped -> Delivered (legal)'     => [OrderStatus::Shipped, OrderStatus::Delivered, true];
        yield 'Shipped -> Refunded (illegal)'    => [OrderStatus::Shipped, OrderStatus::Refunded, false];
        yield 'Delivered -> Refunded (legal)'    => [OrderStatus::Delivered, OrderStatus::Refunded, true];
        yield 'Cancelled -> Paid (terminal)'     => [OrderStatus::Cancelled, OrderStatus::Paid, false];
        yield 'Refunded -> Delivered (terminal)' => [OrderStatus::Refunded, OrderStatus::Delivered, false];
    }

    #[DataProvider('transitionMatrixProvider')]
    public function test_state_transition_matrix(OrderStatus $from, OrderStatus $to, bool $expected): void
    {
        self::assertSame($expected, $from->canTransitionTo($to));
    }
}
