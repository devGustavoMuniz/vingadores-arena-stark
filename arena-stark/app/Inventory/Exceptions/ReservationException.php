<?php

namespace App\Inventory\Exceptions;

use RuntimeException;

/**
 * Falhas de negócio da reserva. Mensagens já em português porque sobem até a UI.
 */
class ReservationException extends RuntimeException
{
    public static function soldOut(): self
    {
        return new self('Ingressos esgotados para este evento.');
    }

    public static function notFound(): self
    {
        return new self('Reserva não encontrada ou já utilizada.');
    }

    public static function notOwner(): self
    {
        return new self('Esta reserva pertence a outro usuário.');
    }

    public static function alreadyProcessing(): self
    {
        return new self('Esta reserva já está com um pagamento em andamento.');
    }

    public static function expired(): self
    {
        return new self('Sua reserva expirou e o ingresso voltou para venda.');
    }

    public static function eventUnavailable(): self
    {
        return new self('Este evento não está disponível para venda.');
    }
}
