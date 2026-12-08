<?php

namespace Tests\Support;

use App\Orders\Payments\PaymentGateway;
use App\Orders\Payments\PaymentResult;
use App\Orders\Payments\PaymentUnavailableException;

/**
 * Dublê do payment-service para os testes da SAGA: permite forçar cada desfecho.
 */
class FakePaymentGateway implements PaymentGateway
{
    public string $mode = 'approve'; // approve | decline | unavailable

    public bool $refundFails = false;

    /** @var list<array{key: string, order: string, cents: int}> */
    public array $charges = [];

    /** @var list<string> */
    public array $refunds = [];

    public function charge(string $idempotencyKey, string $orderId, int $amountCents, string $cardNumber): PaymentResult
    {
        if ($this->mode === 'unavailable') {
            throw new PaymentUnavailableException('fora do ar');
        }

        $this->charges[] = ['key' => $idempotencyKey, 'order' => $orderId, 'cents' => $amountCents];

        return $this->mode === 'decline'
            ? new PaymentResult('pay-'.count($this->charges), false, 'card_declined')
            : new PaymentResult('pay-'.count($this->charges), true);
    }

    public function refund(string $paymentId): void
    {
        if ($this->refundFails) {
            throw new PaymentUnavailableException('fora do ar');
        }

        $this->refunds[] = $paymentId;
    }
}
