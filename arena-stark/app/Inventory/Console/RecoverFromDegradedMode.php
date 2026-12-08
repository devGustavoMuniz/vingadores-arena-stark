<?php

namespace App\Inventory\Console;

use App\Inventory\Services\InventoryService;
use Illuminate\Console\Command;

/**
 * Agendado a cada 10s: se o Redis caiu e já voltou, reconcilia o estoque.
 */
class RecoverFromDegradedMode extends Command
{
    protected $signature = 'inventory:recover';

    protected $description = 'Reconcilia o estoque no Redis depois de um período em modo degradado';

    public function handle(InventoryService $inventory): int
    {
        $events = $inventory->recoverFromDegradedMode();

        $this->info($events === null ? 'Nada a fazer.' : "Redis de volta: {$events} eventos reconciliados.");

        return self::SUCCESS;
    }
}
