<?php

namespace App\Orders\Saga;

use App\Orders\Payments\PaymentGateway;
use App\Shared\Messaging\MessageHandler;
use App\Shared\Messaging\StreamMessage;
use App\Shared\Outbox\Outbox;
use Illuminate\Support\Facades\Log;

/**
 * Compensação assíncrona: quando o estorno não pôde ser feito na hora (payment
 * fora), a SAGA grava "payment.refund_requested" no outbox. Este consumidor
 * tenta de novo; se falhar, a mensagem NÃO recebe XACK e volta na próxima rodada
 * (até 5 vezes, depois DLQ). O estorno é idempotente no payment-service.
 */
class RefundRequestedHandler implements MessageHandler
{
    public function __construct(private readonly PaymentGateway $payments) {}

    public function group(): string
    {
        return 'refunds';
    }

    public function stream(): string
    {
        return Outbox::ORDERS_STREAM;
    }

    public function handle(StreamMessage $message): void
    {
        if ($message->type !== 'payment.refund_requested') {
            return;
        }

        $this->payments->refund($message->payload['payment_id']);
        Log::info('saga.refund_completed', ['order' => $message->payload['order_id']]);
    }
}
