<?php

namespace App\Orders\Console;

use App\Orders\Models\Order;
use App\Orders\Saga\OrderEvents;
use App\Shared\Outbox\Outbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pedidos que ficaram "pending" (pagamento indisponível e o usuário não voltou)
 * viram "failed" depois que a reserva vence. O estoque já foi devolvido pelo
 * reaper do Inventory; aqui só fechamos o pedido e avisamos via evento.
 */
class ExpirePendingOrders extends Command
{
    protected $signature = 'orders:expire-pending';

    protected $description = 'Encerra pedidos pendentes cuja reserva expirou';

    public function handle(Outbox $outbox): int
    {
        $expired = 0;

        Order::query()
            ->where('status', 'pending')
            ->where('expires_at', '<', now()->subSeconds(30))
            ->each(function (Order $order) use ($outbox, &$expired) {
                DB::transaction(function () use ($order, $outbox) {
                    $order->update(['status' => 'failed', 'failure_reason' => 'reservation_expired']);
                    $outbox->record('order.failed', 'order', $order->uuid, OrderEvents::payload($order));
                });
                $expired++;
            });

        $this->info("Pedidos expirados: {$expired}");

        return self::SUCCESS;
    }
}
