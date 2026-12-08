<?php

namespace App\Orders\Payments;

use RuntimeException;
use Throwable;

/**
 * Falha TÉCNICA (timeout, 5xx, circuito aberto) — diferente de "cartão recusado",
 * que é um resultado de negócio. A SAGA trata as duas de forma diferente.
 */
class PaymentUnavailableException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $circuitOpen = false, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
