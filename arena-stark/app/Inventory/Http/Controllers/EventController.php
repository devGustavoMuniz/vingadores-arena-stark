<?php

namespace App\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Inventory\Services\CatalogService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EventController extends Controller
{
    public function __construct(
        private readonly CatalogService $catalog,
    ) {}

    /**
     * Lista os eventos ativos: dados estáticos do cache (SWR) + estoque ao vivo do Redis.
     */
    public function index(Request $request): Response
    {
        $result = $this->catalog->activeEvents($this->bypass($request));

        return Inertia::render('events/index', [
            'events' => $result['events'],
            'degraded' => $result['degraded'],
        ]);
    }

    public function show(Request $request, int $id): Response
    {
        $result = $this->catalog->event($id, $this->bypass($request));

        abort_if($result['event'] === null, 404);

        return Inertia::render('events/show', [
            'event' => $result['event'],
            'degraded' => $result['degraded'],
        ]);
    }

    /**
     * Header X-Cache-Bypass: 1 desliga o cache nesta request (só fora de produção):
     * é assim que o benchmark mede "sem cache" contra "com cache" no mesmo ambiente.
     */
    private function bypass(Request $request): bool
    {
        return config('inventory.catalog.allow_bypass') && $request->header('X-Cache-Bypass') === '1';
    }
}
