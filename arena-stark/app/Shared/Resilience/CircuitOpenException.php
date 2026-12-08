<?php

namespace App\Shared\Resilience;

use RuntimeException;

class CircuitOpenException extends RuntimeException
{
    public function __construct(public readonly string $circuit, public readonly int $retryAfter)
    {
        parent::__construct("Circuito [{$circuit}] aberto: chamadas suspensas por {$retryAfter}s.");
    }
}
