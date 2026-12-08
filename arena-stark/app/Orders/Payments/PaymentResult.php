<?php

namespace App\Orders\Payments;

final readonly class PaymentResult
{
    public function __construct(
        public string $paymentId,
        public bool $approved,
        public ?string $reason = null,
    ) {}

    public function reasonLabel(): string
    {
        return match ($this->reason) {
            'card_declined' => 'cartão recusado',
            'insufficient_funds' => 'saldo insuficiente',
            default => 'pagamento não autorizado',
        };
    }
}
