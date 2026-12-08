<?php

namespace App\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Inventory\Services\CatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogApiController extends Controller
{
    public function __construct(private readonly CatalogService $catalog) {}

    public function index(Request $request): JsonResponse
    {
        $result = $this->catalog->activeEvents($this->bypass($request));

        return response()->json(['data' => $result['events'], 'degraded' => $result['degraded']]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $result = $this->catalog->event($id, $this->bypass($request));

        abort_if($result['event'] === null, 404);

        return response()->json(['data' => $result['event'], 'degraded' => $result['degraded']]);
    }

    private function bypass(Request $request): bool
    {
        return config('inventory.catalog.allow_bypass') && $request->header('X-Cache-Bypass') === '1';
    }
}
