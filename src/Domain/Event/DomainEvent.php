<?php

declare(strict_types=1);

namespace GalacticParcel\Domain\Event;

use DateTimeImmutable;

/**
 * Contract for all immutable historical facts recorded by an Aggregate Root.
 */
interface DomainEvent
{
    public function aggregateId(): string;

    public function occurredAt(): DateTimeImmutable;

    /**
     * Stable string identifier persisted in the Event Store (e.g., "order.shipped").
     */
    public function eventName(): string;

    /**
     * Serializes event-specific data for JSON storage.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array;

    /**
     * Reconstructs the immutable Event DTO from persisted Event Store data.
     *
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(
        string $aggregateId,
        array $payload,
        DateTimeImmutable $occurredAt,
    ): self;
}
