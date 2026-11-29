<?php

declare(strict_types=1);

namespace GalacticParcel\Domain\Exception;

use DomainException;
use GalacticParcel\Domain\OrderStatus;

/**
 * Thrown whenever a command attempts an illegal FSM transition or fails a
 * domain transition guard (such as payment mismatch or expired return window).
 */
final class InvalidStateTransitionException extends DomainException
{
    public static function fromTransition(
        OrderStatus $from,
        OrderStatus $to,
        string $reason = '',
    ): self {
        $message = sprintf(
            'Cannot transition order from "%s" to "%s".',
            $from->value,
            $to->value,
        );

        if ($reason !== '') {
            $message .= ' Reason: ' . $reason;
        }

        return new self($message);
    }
}
