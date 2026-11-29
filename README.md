# Galactic Parcel Service — PHP 8.3 Finite State Machines & Event Sourcing

> **Making Impossible States Unrepresentable:** Kill boolean flag soup forever by combining a strict PHP 8.3 backed-enum **Finite State Machine**, lightweight **Event Sourcing** on SQLite, an interactive **CLI Time-Travel Debugger**, and retroactive **Read Projections**.

This repository is the companion codebase for the **3-Part Video Mini-Series** and the [**Dev.to Written Guide**](https://dev.to/emptyheap/making-impossible-states-unrepresentable-finite-state-machines-event-sourcing-in-php-83-2710).

## Requirements

- **PHP 8.3+** with the `pdo_sqlite` and `json` extensions enabled
- **Composer** (optional for CLI demos—`bin/bootstrap.php` includes a fallback PSR-4 autoloader; required for running PHPUnit)

## Quick Start

```bash
# 1. Install dev dependencies (PHPUnit)
composer install

# 2. Seed sample Galactic Parcel orders (including GPS-4042) into var/galactic_parcel.sqlite
php bin/seed.php

# 3. Launch the interactive CLI Time-Travel Debugger
php bin/time-machine.php GPS-4042

# 4. Run the retroactive Revenue & Warehouse Read Projection
php bin/revenue-report.php

# 5. Benchmark O(N) Raw Replay vs. Snapshotted Replay (10 to 10,000 events)
php bin/benchmark.php

# 6. Run the full PHPUnit test suite
./vendor/bin/phpunit
```

## Progressive Tutorial Branches Guide

If you are publishing or following along step-by-step with the video series, organize commits/branches as follows:

| Tutorial Part | Git Branch | Focus |
| :--- | :--- | :--- |
| **Intro (The Bug)** | `01-boolean-spaghetti` | `src/Legacy/LegacyOrder.php` showing how 6 booleans create 57 impossible states |
| **Part 1 (FSM)** | `02-enum-state-machine` | `OrderStatus` backed enum, exhaustive `match` transitions, and domain guards |
| **Part 2 (Event Sourcing)** | `03-event-sourced-aggregate` | Immutable `readonly` Event DTOs, `Order` Aggregate Root, and `SqliteEventStore` |
| **Part 3 (Time Travel)** | `04-time-travel-cli-and-projections` (`main`) | `reconstituteUpToVersion()`, `reconstituteAt()`, CLI Time Machine, Projections, and Benchmarks |

## Project Structure

```text
php-fsm-event-sourcing/
├── bin/
│   ├── bootstrap.php                # Composer + zero-dependency fallback PSR-4 autoloader
│   ├── seed.php                     # Seeds sample orders into SQLite
│   ├── time-machine.php             # Interactive CLI Time-Travel Debugger
│   ├── revenue-report.php           # Retroactive Read Projection CLI report
│   └── benchmark.php                # Raw O(N) replay vs. Snapshotted replay benchmark
├── src/
│   ├── Legacy/
│   │   └── LegacyOrder.php          # "Before" boolean-soup anti-pattern
│   ├── Domain/
│   │   ├── Order.php                # Event-Sourced Aggregate Root + FSM Guards
│   │   ├── OrderStatus.php          # Backed Enum Finite State Machine
│   │   ├── Event/
│   │   │   ├── DomainEvent.php
│   │   │   ├── OrderCreated.php
│   │   │   ├── PaymentCaptured.php
│   │   │   ├── OrderPacked.php
│   │   │   ├── OrderShipped.php
│   │   │   ├── OrderDelivered.php
│   │   │   ├── OrderCancelled.php
│   │   │   └── OrderRefunded.php
│   │   └── Exception/
│   │       └── InvalidStateTransitionException.php
│   ├── Infrastructure/
│   │   └── SqliteEventStore.php     # ACID append-only store with optimistic locking
│   └── Projection/
│       └── RevenueReportProjection.php
├── tests/
│   ├── OrderStateMachineTest.php
│   └── TimeTravelReplayTest.php
├── composer.json
├── phpunit.xml
└── README.md
```

## Bonus Hands-On Challenge

Extend the workflow by adding a **`ReturnRequested`** state between `Delivered` and `Refunded`:

1. Add `case ReturnRequested = 'return_requested';` to `src/Domain/OrderStatus.php`.
2. Run `./vendor/bin/phpunit` and observe how our exhaustive `match` expression immediately flags missing rules!
3. Update `OrderStatus::allowedTransitions()` so `Delivered -> ReturnRequested -> Refunded` (and optionally `ReturnRequested -> Delivered` if a return is denied).
4. Create `src/Domain/Event/ReturnRequested.php`, register `'order.return_requested'` in `SqliteEventStore::EVENT_MAP`, and wire `requestReturn()` + `applyReturnRequested()` inside `src/Domain/Order.php`.
5. Update `bin/seed.php` and scrub through the new workflow using `php bin/time-machine.php`!
