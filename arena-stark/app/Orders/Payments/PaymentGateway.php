<?php

namespace App\Orders\Payments;

interface PaymentGateway
{
    /**
     * Cobra o pedido. A $idempotencyKey garante que retries não cobram duas vezes.
     *
     * @throws PaymentUnavailableException
     */
    public function charge(string $idempotencyKey, string $orderId, int $amountCents, string $cardNumber): PaymentResult;

    /**
     * Estorna (compensação). Idempotente.
     *
     * @throws PaymentUnavailableException
     */
    public function refund(string $paymentId): void;
}
