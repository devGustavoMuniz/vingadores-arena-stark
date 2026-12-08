<?php

namespace App\Inventory\Console;

use App\Inventory\Services\InventoryService;
use Illuminate\Console\Command;

/**
 * Reaper: devolve ao estoque as reservas cujo prazo venceu sem pagamento.
 * Agendado a cada 10s (routes/console.php) e executado pelo container "scheduler".
 */
class ReleaseExpiredReservations extends Command
{
    protected $signature = 'inventory:release-expired';

    protected $description = 'Devolve ao estoque as reservas expiradas';

    public function handle(InventoryService $inventory): int
    {
        $released = $inventory->releaseExpired();
        $this->info("Reservas liberadas: {$released}");

        return self::SUCCESS;
    }
}
