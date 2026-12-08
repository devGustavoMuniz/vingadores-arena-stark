<?php

namespace App\Orders\Saga;

use App\Orders\Models\Order;

/**
 * Payload dos eventos de pedido. Leva tudo que os consumidores precisam
 * ("event-carried state transfer"): o read model e as notificações não
 * precisam consultar o MySQL do Orders.
 */
final class OrderEvents
{
    /** @return array<string, mixed> */
    public static function payload(Order $order): array
    {
        $order->loadMissing(['event', 'ticket']);

        return [
            'order_id' => $order->uuid,
            'user_id' => $order->user_id,
            'status' => $order->status,
            'failure_reason' => $order->failure_reason,
            'amount_cents' => (int) round($order->amount * 100),
            'ticket_code' => $order->ticket?->code,
            'event' => [
                'id' => $order->event_id,
                'name' => $order->event?->name,
                'venue' => $order->event?->venue,
                'starts_at' => $order->event?->starts_at?->toIso8601String(),
            ],
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];
    }
}
