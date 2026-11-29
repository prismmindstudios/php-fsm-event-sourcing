<?php

declare(strict_types=1);

namespace GalacticParcel\Domain\Event;

use DateTimeImmutable;

final readonly class OrderCancelled implements DomainEvent
{
    public function __construct(
        public string $orderId,
        public string $reason,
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
        return 'order.cancelled';
    }

    public function toPayload(): array
    {
        return [
            'reason' => $this->reason,
        ];
    }

    public static function fromPayload(
        string $aggregateId,
        array $payload,
        DateTimeImmutable $occurredAt,
    ): self {
        return new self(
            orderId: $aggregateId,
            reason: (string) $payload['reason'],
            occurredAt: $occurredAt,
        );
    }
}
