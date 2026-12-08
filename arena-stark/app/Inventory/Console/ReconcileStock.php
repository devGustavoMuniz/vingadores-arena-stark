<?php

namespace App\Inventory\Console;

use App\Inventory\Models\Event;
use App\Inventory\Services\InventoryService;
use Illuminate\Console\Command;

/**
 * Recalcula o estoque do Redis a partir do MySQL (stock = disponível - reservas abertas).
 * Útil depois de um flush do Redis ou para a demo.
 */
class ReconcileStock extends Command
{
    protected $signature = 'inventory:reconcile {event? : id do evento (padrão: todos os ativos)}';

    protected $description = 'Reconstrói o estoque do Redis a partir do MySQL';

    public function handle(InventoryService $inventory): int
    {
        $ids = $this->argument('event')
            ? [(int) $this->argument('event')]
            : Event::query()->where('status', 'active')->pluck('id')->all();

        foreach ($ids as $id) {
            $this->line("evento {$id}: estoque = {$inventory->reconcile($id)}");
        }

        return self::SUCCESS;
    }
}
