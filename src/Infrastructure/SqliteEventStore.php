<?php

declare(strict_types=1);

namespace GalacticParcel\Infrastructure;

use DateTimeImmutable;
use GalacticParcel\Domain\Event\DomainEvent;
use GalacticParcel\Domain\Event\OrderCancelled;
use GalacticParcel\Domain\Event\OrderCreated;
use GalacticParcel\Domain\Event\OrderDelivered;
use GalacticParcel\Domain\Event\OrderPacked;
use GalacticParcel\Domain\Event\OrderRefunded;
use GalacticParcel\Domain\Event\OrderShipped;
use GalacticParcel\Domain\Event\PaymentCaptured;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Zero-dependency ACID Event Store backed by PHP PDO + SQLite.
 *
 * Uses `UNIQUE(aggregate_id, version)` to enforce optimistic concurrency
 * control without requiring external distributed locks or message brokers.
 */
final class SqliteEventStore
{
    /** @var array<string, class-string<DomainEvent>> */
    private const array EVENT_MAP = [
        'order.created'    => OrderCreated::class,
        'payment.captured' => PaymentCaptured::class,
        'order.packed'     => OrderPacked::class,
        'order.shipped'    => OrderShipped::class,
        'order.delivered'  => OrderDelivered::class,
        'order.cancelled'  => OrderCancelled::class,
        'order.refunded'   => OrderRefunded::class,
    ];

    public function __construct(private readonly PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->initializeSchema();
    }

    private function initializeSchema(): void
    {
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS domain_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                aggregate_id TEXT NOT NULL,
                version INTEGER NOT NULL,
                event_name TEXT NOT NULL,
                payload TEXT NOT NULL,
                occurred_at TEXT NOT NULL,
                UNIQUE(aggregate_id, version)
            );
            CREATE INDEX IF NOT EXISTS idx_aggregate_id ON domain_events(aggregate_id);
        SQL);
    }

    /**
     * Atomically appends new events to an aggregate stream starting at `$expectedVersion + 1`.
     *
     * @param list<DomainEvent> $events
     */
    public function append(string $aggregateId, array $events, int $expectedVersion): void
    {
        if ($events === []) {
            return;
        }

        $this->pdo->beginTransaction();

        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO domain_events (aggregate_id, version, event_name, payload, occurred_at)
                VALUES (:aggregate_id, :version, :event_name, :payload, :occurred_at)
            SQL);

            $version = $expectedVersion;
            foreach ($events as $event) {
                $version++;
                $stmt->execute([
                    ':aggregate_id' => $aggregateId,
                    ':version'      => $version,
                    ':event_name'   => $event->eventName(),
                    ':payload'      => json_encode($event->toPayload(), JSON_THROW_ON_ERROR),
                    ':occurred_at'  => $event->occurredAt()->format(DateTimeImmutable::ATOM),
                ]);
            }

            $this->pdo->commit();
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            if (str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
                throw new RuntimeException(
                    sprintf(
                        'Concurrency conflict for aggregate "%s" at expected version %d.',
                        $aggregateId,
                        $expectedVersion,
                    ),
                    previous: $e,
                );
            }

            throw $e;
        }
    }

    /**
     * Loads the complete ordered event stream for a single aggregate.
     *
     * @return list<DomainEvent>
     */
    public function load(string $aggregateId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT aggregate_id, event_name, payload, occurred_at FROM domain_events WHERE aggregate_id = :id ORDER BY version ASC'
        );
        $stmt->execute([':id' => $aggregateId]);

        return $this->hydrateRows($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Loads every event across all aggregates in global insertion order (ideal for Projections).
     *
     * @return list<DomainEvent>
     */
    public function loadAll(): array
    {
        $stmt = $this->pdo->query(
            'SELECT aggregate_id, event_name, payload, occurred_at FROM domain_events ORDER BY id ASC'
        );

        return $this->hydrateRows($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Returns all distinct aggregate IDs stored in the ledger.
     *
     * @return list<string>
     */
    public function listAggregateIds(): array
    {
        $stmt = $this->pdo->query(
            'SELECT DISTINCT aggregate_id FROM domain_events ORDER BY aggregate_id ASC'
        );

        /** @var list<string> */
        return array_map(static fn (mixed $val): string => (string) $val, $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<DomainEvent>
     */
    private function hydrateRows(array $rows): array
    {
        $events = [];
        foreach ($rows as $row) {
            $eventName = (string) $row['event_name'];
            $eventClass = self::EVENT_MAP[$eventName]
                ?? throw new RuntimeException("Unknown event type: {$eventName}");

            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR);
            $occurredAt = new DateTimeImmutable((string) $row['occurred_at']);

            $events[] = $eventClass::fromPayload((string) $row['aggregate_id'], $payload, $occurredAt);
        }

        return $events;
    }
}
