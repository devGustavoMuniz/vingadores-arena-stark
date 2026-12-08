<?php

use App\Inventory\Http\Controllers\CatalogApiController;
use Illuminate\Support\Facades\Route;

// API pública do catálogo (sem sessão/cookies): o que um app mobile ou um BFF consumiria.
// Também é o alvo "isolado" do benchmark de cache.
Route::get('/catalog/events', [CatalogApiController::class, 'index'])->name('api.catalog.index');
Route::get('/catalog/events/{id}', [CatalogApiController::class, 'show'])->name('api.catalog.show');
