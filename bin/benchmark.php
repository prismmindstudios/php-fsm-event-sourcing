#!/usr/bin/env php
<?php

/**
 * Benchmarks Event Replay Latency in PHP 8.3 + SQLite:
 *   1. Raw O(N) replay from version 1..N
 *   2. Snapshotted O(K) replay (checkpoint every K = 100 events)
 *
 * Uses an in-memory SQLite ledger modeled identically to SqliteEventStore
 * so you can verify the scaling curve on your own hardware.
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

const SNAPSHOT_INTERVAL = 100;
const BENCHMARK_SIZES = [10, 100, 1000, 5000, 10000];

try {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $pdo->exec(<<<'SQL'
        CREATE TABLE bench_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            aggregate_id TEXT NOT NULL,
            version INTEGER NOT NULL,
            event_name TEXT NOT NULL,
            payload TEXT NOT NULL,
            occurred_at TEXT NOT NULL,
            UNIQUE(aggregate_id, version)
        );
        CREATE INDEX idx_bench_agg_ver ON bench_events(aggregate_id, version);

        CREATE TABLE bench_snapshots (
            aggregate_id TEXT PRIMARY KEY,
            version INTEGER NOT NULL,
            state_json TEXT NOT NULL
        );
    SQL);

    echo str_repeat('=', 74) . "\n";
    echo sprintf("  PHP %s EVENT REPLAY BENCHMARK (Raw O(N) vs. Snapshot K=%d)\n", PHP_VERSION, SNAPSHOT_INTERVAL);
    echo str_repeat('=', 74) . "\n";
    echo sprintf(
        "  %-12s | %-16s | %-18s | %-10s\n",
        'Events (N)',
        'Raw Replay (ms)',
        'Snapshotted (ms)',
        'Speedup',
    );
    echo str_repeat('-', 74) . "\n";

    $insertEvent = $pdo->prepare(<<<'SQL'
        INSERT INTO bench_events (aggregate_id, version, event_name, payload, occurred_at)
        VALUES (:agg, :ver, 'parcel.checkpoint_passed', :payload, :at)
    SQL);

    $upsertSnapshot = $pdo->prepare(<<<'SQL'
        INSERT INTO bench_snapshots (aggregate_id, version, state_json)
        VALUES (:agg, :ver, :state)
        ON CONFLICT(aggregate_id) DO UPDATE SET version = excluded.version, state_json = excluded.state_json
    SQL);

    $selectAll = $pdo->prepare(
        'SELECT version, payload, occurred_at FROM bench_events WHERE aggregate_id = :agg ORDER BY version ASC'
    );
    $selectAfter = $pdo->prepare(
        'SELECT version, payload, occurred_at FROM bench_events WHERE aggregate_id = :agg AND version > :ver ORDER BY version ASC'
    );
    $selectSnapshot = $pdo->prepare(
        'SELECT version, state_json FROM bench_snapshots WHERE aggregate_id = :agg'
    );

    $baseTime = new DateTimeImmutable('2026-11-28T00:00:00+00:00');

    foreach (BENCHMARK_SIZES as $count) {
        $aggId = 'BENCH-' . $count;
        $runningDistanceKm = 0;

        // Populate event stream and periodic snapshots inside a transaction
        $pdo->beginTransaction();
        for ($v = 1; $v <= $count; $v++) {
            $delta = 42;
            $runningDistanceKm += $delta;
            $insertEvent->execute([
                ':agg'     => $aggId,
                ':ver'     => $v,
                ':payload' => json_encode(['delta_km' => $delta, 'sector' => 'S-' . ($v % 12)], JSON_THROW_ON_ERROR),
                ':at'      => $baseTime->modify("+{$v} seconds")->format(DateTimeImmutable::ATOM),
            ]);

            if ($v % SNAPSHOT_INTERVAL === 0) {
                $upsertSnapshot->execute([
                    ':agg'   => $aggId,
                    ':ver'   => $v,
                    ':state' => json_encode([
                        'distance_km' => $runningDistanceKm,
                        'last_sector' => 'S-' . ($v % 12),
                    ], JSON_THROW_ON_ERROR),
                ]);
            }
        }
        $pdo->commit();

        // Warm-up + measured runs (average of 5 runs for stable timings)
        $iterations = 5;

        // 1. Measure Raw O(N) Replay
        $rawStart = hrtime(true);
        for ($r = 0; $r < $iterations; $r++) {
            $selectAll->execute([':agg' => $aggId]);
            $rows = $selectAll->fetchAll(PDO::FETCH_ASSOC);

            $distance = 0;
            $lastSector = '';
            foreach ($rows as $row) {
                $data = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR);
                $distance += (int) $data['delta_km'];
                $lastSector = (string) $data['sector'];
            }
        }
        $rawMs = ((hrtime(true) - $rawStart) / 1e6) / $iterations;

        // 2. Measure Snapshotted Replay
        $snapStart = hrtime(true);
        for ($r = 0; $r < $iterations; $r++) {
            $selectSnapshot->execute([':agg' => $aggId]);
            $snapRow = $selectSnapshot->fetch(PDO::FETCH_ASSOC);

            $snapVersion = 0;
            $distance = 0;
            $lastSector = '';

            if ($snapRow !== false) {
                $snapVersion = (int) $snapRow['version'];
                $state = json_decode((string) $snapRow['state_json'], true, 512, JSON_THROW_ON_ERROR);
                $distance = (int) $state['distance_km'];
                $lastSector = (string) $state['last_sector'];
            }

            $selectAfter->execute([':agg' => $aggId, ':ver' => $snapVersion]);
            $tailRows = $selectAfter->fetchAll(PDO::FETCH_ASSOC);

            foreach ($tailRows as $row) {
                $data = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR);
                $distance += (int) $data['delta_km'];
                $lastSector = (string) $data['sector'];
            }
        }
        $snapMs = ((hrtime(true) - $snapStart) / 1e6) / $iterations;

        $speedup = $snapMs > 0 ? $rawMs / $snapMs : 1.0;

        echo sprintf(
            "  %-12s | %14.3f   | %16.3f   | %8.2fx\n",
            number_format($count),
            $rawMs,
            $snapMs,
            $speedup,
        );
    }

    echo str_repeat('=', 74) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Benchmark failed: {$e->getMessage()}\n");
    exit(1);
}
