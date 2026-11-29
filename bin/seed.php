#!/usr/bin/env php
<?php

/**
 * Seeds the SQLite Event Store (`var/galactic_parcel.sqlite`) with realistic
 * Galactic Parcel Service orders covering every path through our State Machine.
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GalacticParcel\Domain\Order;
use GalacticParcel\Infrastructure\SqliteEventStore;

$dbPath = galacticParcelDbPath();
if (is_file($dbPath)) {
    unlink($dbPath);
}

try {
    $pdo = new PDO('sqlite:' . $dbPath);
    $store = new SqliteEventStore($pdo);

    // 1. GPS-4042: Full happy path -> Delivered (featured in Videos 1-3 & Blog)
    $order1 = Order::create(
        'GPS-4042',
        'New Mars Colony',
        4999,
        new DateTimeImmutable('2026-11-28T10:00:00+00:00'),
    );
    $order1->capturePayment(4999, new DateTimeImmutable('2026-11-28T10:02:11+00:00'));
    $order1->pack('ORBITAL-HUB-7', new DateTimeImmutable('2026-11-28T10:15:40+00:00'));
    $order1->ship('WARP-9942', new DateTimeImmutable('2026-11-28T11:00:05+00:00'));
    $order1->deliver(new DateTimeImmutable('2026-11-28T14:22:00+00:00'));
    $store->append($order1->id(), $order1->releaseEvents(), 0);

    // 2. GPS-4043: Delivered and then Refunded within the 30-day return window
    $order2 = Order::create(
        'GPS-4043',
        'Titan Research Outpost',
        12500,
        new DateTimeImmutable('2026-11-25T08:30:00+00:00'),
    );
    $order2->capturePayment(12500, new DateTimeImmutable('2026-11-25T08:31:00+00:00'));
    $order2->pack('ORBITAL-HUB-7', new DateTimeImmutable('2026-11-25T09:10:00+00:00'));
    $order2->ship('WARP-8810', new DateTimeImmutable('2026-11-25T11:45:00+00:00'));
    $order2->deliver(new DateTimeImmutable('2026-11-26T16:00:00+00:00'));
    $order2->refund('Freeze-dried ice cream melted in airlock', new DateTimeImmutable('2026-11-28T09:00:00+00:00'));
    $store->append($order2->id(), $order2->releaseEvents(), 0);

    // 3. GPS-4044: Currently in transit (Shipped) from Lunar Depot
    $order3 = Order::create(
        'GPS-4044',
        'Europa Ice Station',
        8450,
        new DateTimeImmutable('2026-11-28T07:00:00+00:00'),
    );
    $order3->capturePayment(8450, new DateTimeImmutable('2026-11-28T07:01:22+00:00'));
    $order3->pack('LUNAR-DEPOT-2', new DateTimeImmutable('2026-11-28T07:45:00+00:00'));
    $order3->ship('WARP-9955', new DateTimeImmutable('2026-11-28T09:12:00+00:00'));
    $store->append($order3->id(), $order3->releaseEvents(), 0);

    // 4. GPS-4045: Cancelled while still Draft (never paid)
    $order4 = Order::create(
        'GPS-4045',
        'Ceres Mining Ring',
        3200,
        new DateTimeImmutable('2026-11-28T11:00:00+00:00'),
    );
    $order4->cancel('Customer changed mind before checkout', new DateTimeImmutable('2026-11-28T11:04:30+00:00'));
    $store->append($order4->id(), $order4->releaseEvents(), 0);

    // 5. GPS-4046: Paid and Packed at Orbital Hub 7, awaiting warp shuttle
    $order5 = Order::create(
        'GPS-4046',
        'Venus Cloud City',
        19900,
        new DateTimeImmutable('2026-11-28T12:00:00+00:00'),
    );
    $order5->capturePayment(19900, new DateTimeImmutable('2026-11-28T12:01:15+00:00'));
    $order5->pack('ORBITAL-HUB-7', new DateTimeImmutable('2026-11-28T12:30:00+00:00'));
    $store->append($order5->id(), $order5->releaseEvents(), 0);

    echo "Seeded 5 Galactic Parcel orders into: {$dbPath}\n";
    echo "Total events recorded: " . count($store->loadAll()) . "\n";
    echo "Try running: php bin/time-machine.php GPS-4042\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Seeding failed: {$e->getMessage()}\n");
    exit(1);
}
