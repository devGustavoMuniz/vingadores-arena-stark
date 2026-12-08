<?php

namespace App\Inventory\Reservations;

use Carbon\CarbonImmutable;

/**
 * Reserva temporária de 1 ingresso, guardada no Redis.
 */
final readonly class Reservation
{
    public function __construct(
        public string $token,
        public int $eventId,
        public int $userId,
        public CarbonImmutable $expiresAt,
    ) {}
}
