<?php

namespace App\Inventory\Console;

use App\Inventory\Reservations\ConcurrentBuyers;
use App\Inventory\Reservations\RedisReservationStore;
use App\Inventory\Services\InventoryService;
use Illuminate\Console\Command;

/**
 * Demo ao vivo: N compradores simultâneos (processos reais) contra o estoque de um evento.
 *   php artisan inventory:stress 1 --buyers=300
 */
class StressReservations extends Command
{
    protected $signature = 'inventory:stress {event : id do evento} {--buyers=200} {--keep : não devolve o estoque ao final}';

    protected $description = 'Dispara compradores concorrentes contra o estoque (prova de não-overselling)';

    public function handle(ConcurrentBuyers $buyers, InventoryService $inventory, RedisReservationStore $store): int
    {
        $eventId = (int) $this->argument('event');
        $before = $inventory->getAvailableStock($eventId);

        $this->info("Estoque antes: {$before} | compradores simultâneos: {$this->option('buyers')}");

        $result = $buyers->run($eventId, (int) $this->option('buyers'));
        $after = $inventory->getAvailableStock($eventId);

        $this->table(['Reservaram', 'Esgotado', 'Estoque depois', 'Tempo (ms)'], [[
            $result['reserved'], $result['sold_out'], $after, $result['duration_ms'],
        ]]);

        $oversold = $result['reserved'] > $before;
        $oversold
            ? $this->error('OVERSELLING: mais reservas do que estoque!')
            : $this->info('Sem overselling: reservas = min(estoque, compradores).');

        if (! $this->option('keep')) {
            foreach ($result['tokens'] as $token) {
                $store->release($token, $eventId);
            }
            $this->line("Reservas de teste devolvidas. Estoque: {$inventory->getAvailableStock($eventId)}");
        }

        return $oversold ? self::FAILURE : self::SUCCESS;
    }
}
