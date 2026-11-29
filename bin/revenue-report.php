#!/usr/bin/env php
<?php

/**
 * Streams every event from the SQLite Event Store into RevenueReportProjection
 * and prints an executive summary table.
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GalacticParcel\Infrastructure\SqliteEventStore;
use GalacticParcel\Projection\RevenueReportProjection;

$dbPath = galacticParcelDbPath();
if (!is_file($dbPath)) {
    echo "Database not found. Seeding sample orders first...\n";
    require __DIR__ . '/seed.php';
    echo "\n";
}

try {
    $store = new SqliteEventStore(new PDO('sqlite:' . $dbPath));
    $events = $store->loadAll();

    $projection = new RevenueReportProjection();
    $projection->project($events);

    echo str_repeat('=', 56) . "\n";
    echo "  GALACTIC PARCEL SERVICE — RETROACTIVE REVENUE REPORT\n";
    echo str_repeat('=', 56) . "\n";
    echo sprintf("  Events Processed:   %d\n", count($events));
    echo sprintf("  Paid Orders:        %d\n", $projection->paidOrdersCount());
    echo sprintf("  Refunded Orders:    %d (%.2f%%)\n", $projection->refundedOrdersCount(), $projection->refundRatePercent());
    echo str_repeat('-', 56) . "\n";
    echo sprintf("  Gross Revenue:      %s\n", formatUsd($projection->grossRevenueCents()));
    echo sprintf("  Total Refunded:    -%s\n", formatUsd($projection->totalRefundedCents()));
    echo sprintf("  Net Revenue:        %s\n", formatUsd($projection->netRevenueCents()));
    echo str_repeat('-', 56) . "\n";
    echo "  Parcels Packed by Warehouse:\n";

    foreach ($projection->ordersPerWarehouse() as $warehouse => $count) {
        echo sprintf("    - %-20s %d parcel(s)\n", $warehouse, $count);
    }

    echo str_repeat('=', 56) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Report generation failed: {$e->getMessage()}\n");
    exit(1);
}
