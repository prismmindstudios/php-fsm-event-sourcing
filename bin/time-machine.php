#!/usr/bin/env php
<?php

/**
 * Interactive CLI Time-Travel Debugger for Galactic Parcel Service.
 *
 * Lets you scrub forward/backward through an order's event stream (`v1..vN`)
 * or jump directly to any ISO-8601 timestamp using `Order::reconstituteAt()`.
 *
 * Usage:
 *   php bin/time-machine.php [ORDER_ID]
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GalacticParcel\Domain\Event\DomainEvent;
use GalacticParcel\Domain\Order;
use GalacticParcel\Infrastructure\SqliteEventStore;

$dbPath = galacticParcelDbPath();
if (!is_file($dbPath)) {
    echo "Database not found. Seeding sample orders first...\n";
    require __DIR__ . '/seed.php';
    echo "\n";
}

try {
    $store = new SqliteEventStore(new PDO('sqlite:' . $dbPath));
    $availableIds = $store->listAggregateIds();

    if ($availableIds === []) {
        fwrite(STDERR, "No orders found in the Event Store. Run `php bin/seed.php` first.\n");
        exit(1);
    }

    $orderId = $argv[1] ?? $availableIds[0];
    $events = $store->load($orderId);

    if ($events === []) {
        fwrite(STDERR, sprintf(
            "Order \"%s\" not found. Available orders: %s\n",
            $orderId,
            implode(', ', $availableIds),
        ));
        exit(1);
    }

    $totalVersions = count($events);
    $currentVersion = 1;
    $statusNote = '';

    while (true) {
        $order = Order::reconstituteUpToVersion($events, $currentVersion);
        $activeEvent = $events[$currentVersion - 1];

        renderTimeMachineFrame($order, $events, $currentVersion, $activeEvent, $statusNote);
        $statusNote = '';

        echo "Command ([p] prev, [n] next, [t] timestamp, [q] quit): ";
        $input = fgets(STDIN);

        if ($input === false) {
            // Gracefully exit on EOF / non-interactive pipes
            echo "\n";
            break;
        }

        $cmd = strtolower(trim($input));

        if ($cmd === 'q' || $cmd === 'quit') {
            echo "Exiting Time Machine. Safe travels!\n";
            break;
        }

        if ($cmd === 'n' || $cmd === 'next' || $cmd === '') {
            if ($currentVersion < $totalVersions) {
                $currentVersion++;
            } else {
                $statusNote = 'Already at the latest event (present time).';
            }
            continue;
        }

        if ($cmd === 'p' || $cmd === 'prev') {
            if ($currentVersion > 1) {
                $currentVersion--;
            } else {
                $statusNote = 'Already at version 1 (order creation).';
            }
            continue;
        }

        if ($cmd === 't' || $cmd === 'timestamp') {
            echo "Enter ISO timestamp (e.g. {$events[0]->occurredAt()->format(DateTimeImmutable::ATOM)}): ";
            $tsInput = fgets(STDIN);
            if ($tsInput === false) {
                break;
            }

            try {
                $cutoff = new DateTimeImmutable(trim($tsInput));
                $replayed = Order::reconstituteAt($events, $cutoff);
                $currentVersion = $replayed->version();
                $statusNote = sprintf('Jumped to state as of %s (v%d).', $cutoff->format(DateTimeImmutable::ATOM), $currentVersion);
            } catch (Throwable $e) {
                $statusNote = 'Timestamp error: ' . $e->getMessage();
            }
            continue;
        }

        if (ctype_digit($cmd)) {
            $requested = (int) $cmd;
            if ($requested >= 1 && $requested <= $totalVersions) {
                $currentVersion = $requested;
            } else {
                $statusNote = sprintf('Version must be between 1 and %d.', $totalVersions);
            }
            continue;
        }

        $statusNote = sprintf('Unknown command "%s". Use p, n, t, a version number, or q.', $cmd);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Time Machine error: {$e->getMessage()}\n");
    exit(1);
}

/**
 * Renders a crisp terminal dashboard showing the Order's exact state at `$version`.
 *
 * @param list<DomainEvent> $events
 */
function renderTimeMachineFrame(
    Order $order,
    array $events,
    int $version,
    DomainEvent $activeEvent,
    string $statusNote,
): void {
    $timelineParts = [];
    $total = count($events);
    for ($i = 1; $i <= $total; $i++) {
        $timelineParts[] = $i === $version ? "[v{$i}*]" : "[v{$i}]";
    }
    $timeline = implode('---', $timelineParts);

    echo "\n";
    echo str_repeat('=', 64) . "\n";
    echo sprintf("  GALACTIC PARCEL TIME MACHINE  |  Order: %s\n", $order->id());
    echo str_repeat('=', 64) . "\n";
    echo "  Timeline:     {$timeline}\n";
    echo sprintf(
        "  Event:        %s @ %s\n",
        $activeEvent->eventName(),
        $activeEvent->occurredAt()->format(DateTimeImmutable::ATOM),
    );
    echo str_repeat('-', 64) . "\n";
    echo sprintf("  Status:       %s\n", $order->status()->value);
    echo sprintf("  Destination:  %s\n", $order->destination());
    echo sprintf("  Total:        %s\n", formatUsd($order->totalCents()));
    echo sprintf("  Warehouse:    %s\n", $order->warehouseId() ?? '(not yet packed)');
    echo sprintf("  Tracking:     %s\n", $order->trackingCode() ?? '(not yet shipped)');
    echo sprintf(
        "  Delivered At: %s\n",
        $order->deliveredAt()?->format(DateTimeImmutable::ATOM) ?? '(not yet delivered)',
    );
    if ($order->cancellationReason() !== null) {
        echo sprintf("  Cancelled:    %s\n", $order->cancellationReason());
    }
    if ($order->refundReason() !== null) {
        echo sprintf("  Refunded:     %s\n", $order->refundReason());
    }
    echo str_repeat('=', 64) . "\n";

    if ($statusNote !== '') {
        echo "  Note: {$statusNote}\n";
    }
}
