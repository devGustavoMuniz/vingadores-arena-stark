<?php

namespace App\Orders\ReadModel;

use App\Shared\Messaging\MessageHandler;
use App\Shared\Messaging\StreamMessage;
use App\Shared\Outbox\Outbox;
use Illuminate\Support\Facades\Redis;

/**
 * CQRS — lado da LEITURA. "Minhas compras" e o painel de vendas leem só daqui
 * (Redis), nunca das tabelas transacionais do MySQL. O modelo é alimentado
 * pelos eventos do stream (projeção) e pode ser reconstruído do zero
 * reprocessando o stream (`php artisan readmodel:rebuild`).
 */
class OrderHistory implements MessageHandler
{
    public const PREFIX = 'readmodel:';

    private ?string $script = null;

    public function group(): string
    {
        return 'order-history';
    }

    public function stream(): string
    {
        return Outbox::ORDERS_STREAM;
    }

    public function handle(StreamMessage $message): void
    {
        if (! in_array($message->type, ['order.confirmed', 'order.failed'], true)) {
            return;
        }

        $p = $message->payload;
        $this->script ??= (string) file_get_contents(__DIR__.'/lua/project_order.lua');

        Redis::eval($this->script, 5,
            self::PREFIX.'processed',
            self::PREFIX."user:{$p['user_id']}:orders",
            self::PREFIX."user:{$p['user_id']}:orders:idx",
            self::PREFIX."event:{$p['event']['id']}:sales",
            self::PREFIX.'stats',
            $message->messageId,
            $p['order_id'],
            json_encode($p, JSON_UNESCAPED_UNICODE),
            strtotime($p['updated_at'] ?? 'now') ?: time(),
            $p['status'],
            $p['amount_cents'],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forUser(int $userId, int $limit = 50): array
    {
        $ids = Redis::zrevrange(self::PREFIX."user:{$userId}:orders:idx", 0, $limit - 1);

        if ($ids === []) {
            return [];
        }

        $rows = Redis::hmget(self::PREFIX."user:{$userId}:orders", $ids);

        return array_values(array_filter(array_map(
            fn ($json) => is_string($json) ? json_decode($json, true) : null,
            $rows,
        )));
    }

    /**
     * @param  list<int>  $eventIds
     * @return array<int, array{sold: int, revenue_cents: int, failed: int}>
     */
    public function salesByEvent(array $eventIds): array
    {
        $result = [];
        foreach ($eventIds as $id) {
            $data = Redis::hgetall(self::PREFIX."event:{$id}:sales") ?: [];
            $result[$id] = [
                'sold' => (int) ($data['sold'] ?? 0),
                'revenue_cents' => (int) ($data['revenue_cents'] ?? 0),
                'failed' => (int) ($data['failed'] ?? 0),
            ];
        }

        return $result;
    }

    /** @return array{confirmed: int, failed: int, revenue_cents: int} */
    public function stats(): array
    {
        $data = Redis::hgetall(self::PREFIX.'stats') ?: [];

        return [
            'confirmed' => (int) ($data['confirmed'] ?? 0),
            'failed' => (int) ($data['failed'] ?? 0),
            'revenue_cents' => (int) ($data['revenue_cents'] ?? 0),
        ];
    }
}
