<?php

declare(strict_types=1);

namespace GalacticParcel\Domain\Event;

use DateTimeImmutable;

final readonly class OrderShipped implements DomainEvent
{
    public function __construct(
        public string $orderId,
        public string $trackingCode,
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
        return 'order.shipped';
    }

    public function toPayload(): array
    {
        return [
            'tracking_code' => $this->trackingCode,
        ];
    }

    public static function fromPayload(
        string $aggregateId,
        array $payload,
        DateTimeImmutable $occurredAt,
    ): self {
        return new self(
            orderId: $aggregateId,
            trackingCode: (string) $payload['tracking_code'],
            occurredAt: $occurredAt,
        );
    }
}
