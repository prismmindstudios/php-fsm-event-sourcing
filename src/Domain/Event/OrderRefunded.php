<?php

declare(strict_types=1);

namespace GalacticParcel\Domain\Event;

use DateTimeImmutable;

final readonly class OrderRefunded implements DomainEvent
{
    public function __construct(
        public string $orderId,
        public int $amountCents,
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
        return 'order.refunded';
    }

    public function toPayload(): array
    {
        return [
            'amount_cents' => $this->amountCents,
            'reason'       => $this->reason,
        ];
    }

    public static function fromPayload(
        string $aggregateId,
        array $payload,
        DateTimeImmutable $occurredAt,
    ): self {
        return new self(
            orderId: $aggregateId,
            amountCents: (int) $payload['amount_cents'],
            reason: (string) $payload['reason'],
            occurredAt: $occurredAt,
        );
    }
}
