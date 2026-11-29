<?php

declare(strict_types=1);

namespace GalacticParcel\Domain;

/**
 * Finite State Machine modeled as a PHP 8.1+ string-backed enum.
 *
 * Guarantees that an Order occupies exactly one valid state at any instant
 * and encodes every legal state transition right alongside the enum cases.
 */
enum OrderStatus: string
{
    case Draft = 'draft';
    case Paid = 'paid';
    case Packed = 'packed';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';

    /**
     * Returns every state directly reachable from the current state.
     *
     * Intentionally omits a `default` arm so adding a new enum case without
     * defining its transitions triggers an UnhandledMatchError at runtime
     * (and a compile-time error in static analyzers like PHPStan/Psalm).
     *
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft     => [self::Paid, self::Cancelled],
            self::Paid      => [self::Packed, self::Refunded],
            self::Packed    => [self::Shipped, self::Refunded],
            self::Shipped   => [self::Delivered],
            self::Delivered => [self::Refunded],
            self::Cancelled => [],
            self::Refunded  => [],
        };
    }

    /**
     * Checks whether transitioning directly to `$next` is permitted by the FSM graph.
     */
    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }

    /**
     * Terminal states (`Cancelled`, `Refunded`) have zero outgoing transitions.
     */
    public function isTerminal(): bool
    {
        return $this->allowedTransitions() === [];
    }
}
