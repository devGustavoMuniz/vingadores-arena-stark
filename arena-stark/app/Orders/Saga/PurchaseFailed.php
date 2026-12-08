<?php

namespace App\Orders\Saga;

use App\Orders\Models\Order;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * Resultado de uma compra que não se concluiu, com a mensagem para o usuário.
 */
class PurchaseFailed extends RuntimeException
{
    public const DECLINED = 'payment_declined';

    public const PAYMENT_UNAVAILABLE = 'payment_unavailable';

    public const SALE_NOT_RECORDED = 'sale_not_recorded';

    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?Order $order = null,
        public readonly ?CarbonInterface $retryUntil = null,
    ) {
        parent::__construct($message);
    }

    /** O usuário pode tentar de novo com a mesma reserva? */
    public function canRetry(): bool
    {
        return $this->reason === self::PAYMENT_UNAVAILABLE;
    }
}
