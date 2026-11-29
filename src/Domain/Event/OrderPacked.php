<?php

declare(strict_types=1);

namespace GalacticParcel\Domain\Event;

use DateTimeImmutable;

final readonly class OrderPacked implements DomainEvent
{
    public function __construct(
        public string $orderId,
        public string $warehouseId,
        public DateTimeImmutable $occurredAt,
    ) {}

    public function aggregateId(): string
    {
        return $this->orderId;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function eventName(): string
    {
        return 'order.packed';
    }

    public function toPayload(): array
    {
        return [
            'warehouse_id' => $this->warehouseId,
        ];
    }

    public static function fromPayload(
        string $aggregateId,
        array $payload,
        DateTimeImmutable $occurredAt,
    ): self {
        return new self(
            orderId: $aggregateId,
            warehouseId: (string) $payload['warehouse_id'],
            occurredAt: $occurredAt,
        );
    }
}
