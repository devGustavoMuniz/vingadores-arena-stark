<?php

namespace App\Notifications\Handlers;

use App\Notifications\Models\UserNotification;
use App\Shared\Messaging\MessageHandler;
use App\Shared\Messaging\StreamMessage;
use App\Shared\Outbox\Outbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Contexto Notifications: consome os eventos de pedido e avisa o comprador
 * (caixa de entrada + e-mail simulado no log).
 *
 * IDEMPOTENTE: a linha em processed_messages e a notificação são gravadas na
 * MESMA transação. Se a mensagem chegar de novo (relay republicou, consumidor
 * caiu antes do XACK), o INSERT na chave única (consumer, message_id) é ignorado
 * e nada é duplicado.
 */
class OrderNotificationHandler implements MessageHandler
{
    public function group(): string
    {
        return 'notifications';
    }

    public function stream(): string
    {
        return Outbox::ORDERS_STREAM;
    }

    public function handle(StreamMessage $message): void
    {
        $content = match ($message->type) {
            'order.confirmed' => [
                'title' => 'Compra confirmada!',
                'body' => sprintf(
                    'Seu ingresso para %s está garantido. Código: %s.',
                    $message->payload['event']['name'] ?? 'o evento',
                    $message->payload['ticket_code'] ?? '—',
                ),
            ],
            'order.failed' => [
                'title' => 'Compra não concluída',
                'body' => sprintf(
                    'Não conseguimos concluir sua compra para %s. Nenhum valor foi cobrado.',
                    $message->payload['event']['name'] ?? 'o evento',
                ),
            ],
            default => null,
        };

        if ($content === null) {
            return; // evento que não interessa a este contexto
        }

        DB::transaction(function () use ($message, $content) {
            $first = DB::table('processed_messages')->insertOrIgnore([
                'consumer' => $this->group(),
                'message_id' => $message->messageId,
                'processed_at' => now(),
            ]);

            if ($first === 0) {
                Log::info('notification.duplicate_ignored', ['message_id' => $message->messageId]);

                return;
            }

            UserNotification::create([
                'user_id' => $message->payload['user_id'],
                'type' => $message->type,
                'title' => $content['title'],
                'body' => $content['body'],
                'reference' => $message->payload['order_id'] ?? null,
                'correlation_id' => $message->correlationId,
            ]);

            Log::info('notification.email_sent', [
                'user_id' => $message->payload['user_id'],
                'type' => $message->type,
                'order_id' => $message->payload['order_id'] ?? null,
            ]);
        });
    }
}
