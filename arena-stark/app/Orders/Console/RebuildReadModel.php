<?php

namespace App\Orders\Console;

use App\Orders\ReadModel\OrderHistory;
use App\Shared\Messaging\StreamMessage;
use App\Shared\Outbox\Outbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;

/**
 * Apaga o read model e o reconstrói REPROCESSANDO o stream desde o início
 * (replay). Prova que o lado de leitura é derivado: pode ser jogado fora.
 */
class RebuildReadModel extends Command
{
    protected $signature = 'readmodel:rebuild';

    protected $description = 'Reconstrói o read model (CQRS) reprocessando o stream de pedidos';

    public function handle(OrderHistory $history): int
    {
        $prefix = config('database.redis.options.prefix');
        $keys = Redis::keys(OrderHistory::PREFIX.'*');
        foreach ($keys as $key) {
            Redis::del(str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key);
        }

        $count = 0;
        $from = '-';
        do {
            $entries = Redis::xrange(Outbox::ORDERS_STREAM, $from, '+', 500) ?: [];
            foreach ($entries as $id => $fields) {
                if ($from !== '-' && $id === $from) {
                    continue;
                }
                $history->handle(StreamMessage::fromFields($id, $fields));
                $count++;
                $from = $id;
            }
        } while (count($entries) === 500);

        $this->info("Read model reconstruído a partir de {$count} eventos.");

        return self::SUCCESS;
    }
}
