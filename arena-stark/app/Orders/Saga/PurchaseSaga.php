<?php

namespace App\Orders\Saga;

use App\Inventory\Reservations\Reservation;
use App\Inventory\Services\CatalogService;
use App\Inventory\Services\InventoryService;
use App\Orders\Models\Order;
use App\Orders\Payments\PaymentGateway;
use App\Orders\Payments\PaymentResult;
use App\Orders\Payments\PaymentUnavailableException;
use App\Shared\Outbox\Outbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * SAGA ORQUESTRADA da compra (ver ADR-0006). Os passos e suas compensações:
 *
 *  #  Passo                          Onde              Compensação se um passo SEGUINTE falhar
 *  1  reserva (já feita) + claim     Redis (Inventory) release(): devolve o ingresso ao estoque
 *  2  pedido "pending"               MySQL (Orders)    pedido vira "failed" + evento order.failed
 *  3  cobrança                       payment-service   refund(): estorno (idempotente)
 *  4  ingresso + "confirmed" + outbox MySQL (1 transação local)
 *  5  finalize da reserva            Redis
 *
 * Três desfechos de falha, tratados de formas diferentes:
 *  - cartão RECUSADO (negócio)       -> compensa 2 e 1; ingresso volta à venda na hora
 *  - payment FORA (técnico)          -> não compensa: devolve a reserva ao prazo original
 *                                       para o usuário tentar de novo; se ele desistir,
 *                                       o reaper libera o estoque quando vencer
 *  - falha no passo 4 após cobrar    -> compensa 3, 2 e 1 (estorna, cancela, libera)
 *
 * Não existe ROLLBACK entre Redis, MySQL e payment-service: cada "desfazer" é
 * uma ação de negócio explícita — é exatamente isso que a SAGA formaliza.
 */
class PurchaseSaga
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly CatalogService $catalog,
        private readonly PaymentGateway $payments,
        private readonly Outbox $outbox,
    ) {}

    public function execute(string $reservationToken, int $userId, string $cardNumber): Order
    {
        // Passo 1 — tranca a reserva (dono, prazo e checkout duplicado validados no Lua)
        $reservation = $this->inventory->claim($reservationToken, $userId);
        Log::info('saga.started', ['token' => Str::limit($reservationToken, 8, ''), 'event_id' => $reservation->eventId]);

        // Passo 2 — pedido pendente; 1 por reserva (nova tentativa reaproveita o mesmo
        // pedido e, portanto, a mesma Idempotency-Key no pagamento)
        $order = $this->pendingOrder($reservation);

        // Passo 3 — cobrança
        try {
            $payment = $this->payments->charge($order->uuid, $order->uuid, (int) round($order->amount * 100), $cardNumber);
        } catch (PaymentUnavailableException $e) {
            $this->inventory->unclaim($reservationToken);
            Log::warning('saga.payment_unavailable', ['order' => $order->uuid, 'circuit_open' => $e->circuitOpen]);

            throw new PurchaseFailed(
                PurchaseFailed::PAYMENT_UNAVAILABLE,
                'O pagamento está temporariamente indisponível. Sua reserva continua garantida até '
                    .$reservation->expiresAt->setTimezone('America/Sao_Paulo')->format('H:i').' — tente novamente em instantes.',
                $order,
                $reservation->expiresAt,
            );
        }

        if (! $payment->approved) {
            $this->compensate($order, $reservation, PurchaseFailed::DECLINED, null);

            throw new PurchaseFailed(
                PurchaseFailed::DECLINED,
                "Pagamento recusado ({$payment->reasonLabel()}). O ingresso voltou para a venda.",
                $order->refresh(),
            );
        }

        // Passo 4 — registra a venda: ingresso + pedido + evento numa única transação local
        try {
            DB::transaction(function () use ($order, $reservation, $payment) {
                $ticket = $this->inventory->issueTicket($reservation);

                $order->update([
                    'status' => 'confirmed',
                    'ticket_id' => $ticket->id,
                    'payment_id' => $payment->paymentId,
                ]);

                $this->outbox->record('order.confirmed', 'order', $order->uuid, OrderEvents::payload($order->refresh()));
            });
        } catch (Throwable $e) {
            Log::error('saga.record_sale_failed', ['order' => $order->uuid, 'error' => $e->getMessage()]);
            $this->compensate($order, $reservation, PurchaseFailed::SALE_NOT_RECORDED, $payment);

            throw new PurchaseFailed(
                PurchaseFailed::SALE_NOT_RECORDED,
                'Não foi possível concluir a compra. O valor foi estornado e nada foi cobrado.',
                $order,
            );
        }

        // Passo 5 — a reserva deixa de contar como "aberta"
        $this->inventory->finalize($reservation);
        Log::info('saga.completed', ['order' => $order->uuid]);

        return $order;
    }

    /**
     * Desfaz os passos já executados, do último para o primeiro.
     */
    private function compensate(Order $order, Reservation $reservation, string $reason, ?PaymentResult $payment): void
    {
        Log::warning('saga.compensating', ['order' => $order->uuid, 'reason' => $reason]);

        // 3 -> estorno. Tenta na hora; se o payment estiver fora, o pedido de estorno
        // vai pelo outbox e o consumidor "refunds" insiste até conseguir.
        $refundPending = false;
        if ($payment !== null) {
            try {
                $this->payments->refund($payment->paymentId);
            } catch (Throwable $e) {
                $refundPending = true;
                Log::warning('saga.refund_deferred', ['order' => $order->uuid, 'error' => $e->getMessage()]);
            }
        }

        // 1 -> devolve o ingresso ao estoque (Redis; idempotente)
        $this->inventory->release($reservation);

        // 2 -> pedido "failed" + eventos, atomicamente
        try {
            DB::transaction(function () use ($order, $reason, $payment, $refundPending) {
                $order->update([
                    'status' => 'failed',
                    'failure_reason' => $reason,
                    'payment_id' => $payment?->paymentId,
                ]);

                if ($refundPending) {
                    $this->outbox->record('payment.refund_requested', 'order', $order->uuid, [
                        'order_id' => $order->uuid,
                        'payment_id' => $payment->paymentId,
                    ]);
                }

                $this->outbox->record('order.failed', 'order', $order->uuid, OrderEvents::payload($order->refresh()));
            });
        } catch (Throwable $e) {
            // MySQL e payment fora ao mesmo tempo: registra para intervenção manual.
            Log::critical('saga.compensation_incomplete', [
                'order' => $order->uuid,
                'payment_id' => $payment?->paymentId,
                'refund_pending' => $refundPending,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function pendingOrder(Reservation $reservation): Order
    {
        $event = $this->catalog->event($reservation->eventId)['event'];

        return Order::query()->firstOrCreate(
            ['reservation_token' => $reservation->token],
            [
                'uuid' => (string) Str::uuid(),
                'user_id' => $reservation->userId,
                'event_id' => $reservation->eventId,
                'status' => 'pending',
                'amount' => $event['price'],
                'expires_at' => $reservation->expiresAt,
            ],
        );
    }
}
