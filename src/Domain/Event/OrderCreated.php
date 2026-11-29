<?php

declare(strict_types=1);

namespace GalacticParcel\Domain\Event;

use DateTimeImmutable;

final readonly class OrderCreated implements DomainEvent
{
    public function __construct(
        public string $orderId,
        public string $destination,
        public int $totalCents,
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
        return 'order.created';
    }

    public function toPayload(): array
    {
        return [
            'destination' => $this->destination,
            'total_cents' => $this->totalCents,
        ];
    }

    public static function fromPayload(
        string $aggregateId,
        array $payload,
        DateTimeImmutable $occurredAt,
    ): self {
        return new self(
            orderId: $aggregateId,
            destination: (string) $payload['destination'],
            totalCents: (int) $payload['total_cents'],
            occurredAt: $occurredAt,
        );
    }
}
