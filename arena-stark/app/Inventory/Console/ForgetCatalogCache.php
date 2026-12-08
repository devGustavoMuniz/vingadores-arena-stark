<?php

namespace App\Inventory\Console;

use App\Inventory\Models\Event;
use App\Inventory\Services\CatalogService;
use Illuminate\Console\Command;

/**
 * Esvazia o cache do catálogo (lista e páginas de evento). A próxima visita é
 * um MISS que vai ao MySQL; a seguinte já é HIT. Usado na demonstração do cache
 * e depois de alterar eventos direto no banco.
 */
class ForgetCatalogCache extends Command
{
    protected $signature = 'catalog:forget';

    protected $description = 'Esvazia o cache do catálogo (a próxima leitura vai ao MySQL)';

    public function handle(CatalogService $catalog): int
    {
        $catalog->forget();

        foreach (Event::query()->pluck('id') as $id) {
            $catalog->forget((int) $id);
        }

        $this->info('Cache do catálogo esvaziado: a próxima visita a /events é um MISS.');

        return self::SUCCESS;
    }
}
