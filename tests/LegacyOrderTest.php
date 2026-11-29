<?php

declare(strict_types=1);

namespace GalacticParcel\Tests;

use GalacticParcel\Legacy\LegacyOrder;
use PHPUnit\Framework\TestCase;

final class LegacyOrderTest extends TestCase
{
    public function test_cancelled_unpaid_order_gets_refunded_while_shipped(): void
    {
        $order = new LegacyOrder('GPS-4042', 4999);
        $order->cancel();
        $order->ship();
        $order->refund();

        // Proves boolean soup allows an impossible, corrupted state!
        self::assertFalse($order->isPaid);
        self::assertTrue($order->isCancelled);
        self::assertTrue($order->isShipped);
        self::assertTrue($order->isRefunded);
    }
}
