<?php

declare(strict_types=1);

namespace GalacticParcel\Domain;

use DateTimeImmutable;
use GalacticParcel\Domain\Event\DomainEvent;
use GalacticParcel\Domain\Event\OrderCancelled;
use GalacticParcel\Domain\Event\OrderCreated;
use GalacticParcel\Domain\Event\OrderDelivered;
use GalacticParcel\Domain\Event\OrderPacked;
use GalacticParcel\Domain\Event\OrderRefunded;
use GalacticParcel\Domain\Event\OrderShipped;
use GalacticParcel\Domain\Event\PaymentCaptured;
use GalacticParcel\Domain\Exception\InvalidStateTransitionException;
use InvalidArgumentException;
use OutOfRangeException;

/**
 * Event-Sourced Aggregate Root guarded by the OrderStatus Finite State Machine.
 *
 * State changes follow a strict 3-step pipeline:
 *   1. Command validates FSM edge + domain guards.
 *   2. `recordThat()` stages an immutable DomainEvent in `$recordedEvents`.
 *   3. Pure `apply()` mutates internal state with zero side effects.
 */
final class Order
{
    private const int REFUND_WINDOW_DAYS = 30;

    private string $id = '';
    private string $destination = '';
    private int $totalCents = 0;
    private OrderStatus $status = OrderStatus::Draft;
    private ?string $warehouseId = null;
    private ?string $trackingCode = null;
    private ?DateTimeImmutable $deliveredAt = null;
    private ?string $cancellationReason = null;
    private ?string $refundReason = null;

    private int $version = 0;

    /** @var list<DomainEvent> */
    private array $recordedEvents = [];

    private function __construct() {}

    /**
     * Named constructor for brand-new orders. Records an `OrderCreated` event.
     */
    public static function create(
        string $id,
        string $destination,
        int $totalCents,
        DateTimeImmutable $now,
    ): self {
        if ($id === '') {
            throw new InvalidArgumentException('Order ID cannot be empty.');
        }
        if ($destination === '') {
            throw new InvalidArgumentException('Order destination cannot be empty.');
        }
        if ($totalCents <= 0) {
            throw new InvalidArgumentException('Order total must be greater than zero cents.');
        }

        $order = new self();
        $order->recordThat(new OrderCreated($id, $destination, $totalCents, $now));

        return $order;
    }

    /**
     * Rehydrates an Order purely by replaying its historical Domain Events.
     * Does NOT append to `$recordedEvents`.
     *
     * @param list<DomainEvent> $events
     */
    public static function reconstituteFromHistory(array $events): self
    {
        if ($events === []) {
            throw new InvalidArgumentException('Cannot reconstitute an Order from an empty event stream.');
        }

        $order = new self();
        foreach ($events as $event) {
            $order->apply($event);
        }

        return $order;
    }

    /**
     * Time-Travel helper: reconstructs the Order state at a specific version (1-indexed).
     *
     * @param list<DomainEvent> $events
     */
    public static function reconstituteUpToVersion(array $events, int $maxVersion): self
    {
        $totalEvents = count($events);
        if ($maxVersion < 1 || $maxVersion > $totalEvents) {
            throw new OutOfRangeException(
                sprintf('Version %d is out of range (1..%d).', $maxVersion, $totalEvents)
            );
        }

        return self::reconstituteFromHistory(array_slice($events, 0, $maxVersion));
    }

    /**
     * Time-Travel helper: reconstructs the Order state as it existed at `$pointInTime`.
     *
     * @param list<DomainEvent> $events
     */
    public static function reconstituteAt(array $events, DateTimeImmutable $pointInTime): self
    {
        $pastEvents = array_values(array_filter(
            $events,
            static fn (DomainEvent $e): bool => $e->occurredAt() <= $pointInTime,
        ));

        return self::reconstituteFromHistory($pastEvents);
    }

    // ========================================================================
    // Domain Commands (Validate FSM + Guards -> recordThat)
    // ========================================================================

    public function capturePayment(int $amountCents, DateTimeImmutable $now): void
    {
        $this->assertCanTransitionTo(OrderStatus::Paid);

        // Transition Guard: exact payment required
        if ($amountCents !== $this->totalCents) {
            throw InvalidStateTransitionException::fromTransition(
                $this->status,
                OrderStatus::Paid,
                sprintf('Expected %d cents, received %d cents.', $this->totalCents, $amountCents),
            );
        }

        $this->recordThat(new PaymentCaptured($this->id, $amountCents, $now));
    }

    public function pack(string $warehouseId, DateTimeImmutable $now): void
    {
        $this->assertCanTransitionTo(OrderStatus::Packed);

        if (trim($warehouseId) === '') {
            throw InvalidStateTransitionException::fromTransition(
                $this->status,
                OrderStatus::Packed,
                'Warehouse ID must be non-empty.',
            );
        }

        $this->recordThat(new OrderPacked($this->id, $warehouseId, $now));
    }

    public function ship(string $trackingCode, DateTimeImmutable $now): void
    {
        $this->assertCanTransitionTo(OrderStatus::Shipped);

        if (trim($trackingCode) === '') {
            throw InvalidStateTransitionException::fromTransition(
                $this->status,
                OrderStatus::Shipped,
                'Tracking code must be non-empty.',
            );
        }

        $this->recordThat(new OrderShipped($this->id, $trackingCode, $now));
    }

    public function deliver(DateTimeImmutable $deliveredAt): void
    {
        $this->assertCanTransitionTo(OrderStatus::Delivered);
        $this->recordThat(new OrderDelivered($this->id, $deliveredAt));
    }

    public function cancel(string $reason, DateTimeImmutable $now): void
    {
        $this->assertCanTransitionTo(OrderStatus::Cancelled);
        $this->recordThat(new OrderCancelled($this->id, $reason, $now));
    }

    public function refund(string $reason, DateTimeImmutable $now): void
    {
        $this->assertCanTransitionTo(OrderStatus::Refunded);

        // Transition Guard: Delivered parcels must be refunded within 30 days
        if (
            $this->status === OrderStatus::Delivered
            && $this->deliveredAt !== null
            && $this->deliveredAt->modify('+' . self::REFUND_WINDOW_DAYS . ' days') < $now
        ) {
            throw InvalidStateTransitionException::fromTransition(
                $this->status,
                OrderStatus::Refunded,
                sprintf('Exceeded the %d-day post-delivery return window.', self::REFUND_WINDOW_DAYS),
            );
        }

        $this->recordThat(new OrderRefunded($this->id, $this->totalCents, $reason, $now));
    }

    // ========================================================================
    // Event Recording & Pure State Application
    // ========================================================================

    private function recordThat(DomainEvent $event): void
    {
        $this->recordedEvents[] = $event;
        $this->apply($event);
    }

    /**
     * Pure state transition handler. Must NEVER trigger side effects
     * (no emails, no network calls, no `new DateTimeImmutable('now')`).
     */
    private function apply(DomainEvent $event): void
    {
        $this->version++;

        match ($event::class) {
            OrderCreated::class    => $this->applyOrderCreated($event),
            PaymentCaptured::class => $this->applyPaymentCaptured($event),
            OrderPacked::class     => $this->applyOrderPacked($event),
            OrderShipped::class    => $this->applyOrderShipped($event),
            OrderDelivered::class  => $this->applyOrderDelivered($event),
            OrderCancelled::class  => $this->applyOrderCancelled($event),
            OrderRefunded::class   => $this->applyOrderRefunded($event),
            default => throw new InvalidArgumentException(
                sprintf('Unsupported domain event "%s".', $event::class)
            ),
        };
    }

    private function applyOrderCreated(OrderCreated $event): void
    {
        $this->id = $event->orderId;
        $this->destination = $event->destination;
        $this->totalCents = $event->totalCents;
        $this->status = OrderStatus::Draft;
    }

    private function applyPaymentCaptured(PaymentCaptured $event): void
    {
        $this->status = OrderStatus::Paid;
    }

    private function applyOrderPacked(OrderPacked $event): void
    {
        $this->warehouseId = $event->warehouseId;
        $this->status = OrderStatus::Packed;
    }

    private function applyOrderShipped(OrderShipped $event): void
    {
        $this->trackingCode = $event->trackingCode;
        $this->status = OrderStatus::Shipped;
    }

    private function applyOrderDelivered(OrderDelivered $event): void
    {
        $this->deliveredAt = $event->occurredAt;
        $this->status = OrderStatus::Delivered;
    }

    private function applyOrderCancelled(OrderCancelled $event): void
    {
        $this->cancellationReason = $event->reason;
        $this->status = OrderStatus::Cancelled;
    }

    private function applyOrderRefunded(OrderRefunded $event): void
    {
        $this->refundReason = $event->reason;
        $this->status = OrderStatus::Refunded;
    }

    /**
     * Releases all newly recorded uncommitted events and clears the internal buffer.
     *
     * @return list<DomainEvent>
     */
    public function releaseEvents(): array
    {
        $events = $this->recordedEvents;
        $this->recordedEvents = [];

        return $events;
    }

    private function assertCanTransitionTo(OrderStatus $next): void
    {
        if (!$this->status->canTransitionTo($next)) {
            throw InvalidStateTransitionException::fromTransition($this->status, $next);
        }
    }

    // ========================================================================
    // Read-Only Accessors
    // ========================================================================

    public function id(): string
    {
        return $this->id;
    }

    public function destination(): string
    {
        return $this->destination;
    }

    public function totalCents(): int
    {
        return $this->totalCents;
    }

    public function status(): OrderStatus
    {
        return $this->status;
    }

    public function warehouseId(): ?string
    {
        return $this->warehouseId;
    }

    public function trackingCode(): ?string
    {
        return $this->trackingCode;
    }

    public function deliveredAt(): ?DateTimeImmutable
    {
        return $this->deliveredAt;
    }

    public function cancellationReason(): ?string
    {
        return $this->cancellationReason;
    }

    public function refundReason(): ?string
    {
        return $this->refundReason;
    }

    public function version(): int
    {
        return $this->version;
    }
}
