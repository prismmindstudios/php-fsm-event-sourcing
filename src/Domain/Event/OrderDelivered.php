<?php

declare(strict_types=1);

namespace GalacticParcel\Domain\Event;

use DateTimeImmutable;

final readonly class OrderDelivered implements DomainEvent
{
    public function __construct(
        public string $orderId,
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
        return 'order.delivered';
    }

    public function toPayload(): array
    {
        return [];
    }

    public static function fromPayload(
        string $aggregateId,
        array $payload,
        DateTimeImmutable $occurredAt,
    ): self {
        return new self(
            orderId: $aggregateId,
            occurredAt: $occurredAt,
        );
    }
}
