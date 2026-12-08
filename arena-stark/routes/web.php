<?php

use App\Http\Controllers\PainelController;
use App\Inventory\Http\Controllers\EventController;
use App\Orders\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/events')->name('home');

// Inventory context — public event listing
Route::get('/events', [EventController::class, 'index'])->name('events.index');
Route::get('/events/{id}', [EventController::class, 'show'])->name('events.show');

// Orders context — ticket purchase flow (requires auth)
Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');

    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');

    Route::post('/orders/reserve', [OrderController::class, 'reserve'])->name('orders.reserve');
    Route::get('/orders/confirm/{token}', [OrderController::class, 'confirmView'])->name('orders.confirm-view');
    Route::post('/orders/confirm/{token}', [OrderController::class, 'confirm'])->name('orders.confirm');
    Route::get('/orders/success/{order}', [OrderController::class, 'success'])->name('orders.success');
});

// Painel operacional (cache, filas, circuito e botões de caos): só perfil admin.
// Um cliente recebe 403 — os botões de caos derrubariam o pagamento de todos.
Route::middleware(['auth', 'verified', 'can:view-painel'])->group(function () {
    Route::get('/painel', [PainelController::class, 'index'])->name('painel');
    Route::post('/painel/chaos', [PainelController::class, 'chaos'])->name('painel.chaos');
    Route::post('/painel/reset', [PainelController::class, 'resetMetrics'])->name('painel.reset');
});

require __DIR__.'/settings.php';
