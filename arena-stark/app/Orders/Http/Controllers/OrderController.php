<?php

namespace App\Orders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Inventory\Exceptions\ReservationException;
use App\Inventory\Services\CatalogService;
use App\Inventory\Services\InventoryService;
use App\Orders\Http\Requests\ConfirmPurchaseRequest;
use App\Orders\Http\Requests\ReserveTicketRequest;
use App\Orders\Models\Order;
use App\Orders\ReadModel\OrderHistory;
use App\Orders\Saga\PurchaseFailed;
use App\Orders\Saga\PurchaseSaga;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class OrderController extends Controller
{
    /**
     * Passo 1 da compra: reserva atômica no Redis (TTL).
     */
    public function reserve(ReserveTicketRequest $request, InventoryService $inventory): RedirectResponse
    {
        try {
            $reservation = $inventory->reserve($request->integer('event_id'), $request->user()->id);

            return redirect()
                ->route('orders.confirm-view', ['token' => $reservation->token])
                ->with('success', 'Ingresso reservado! Conclua a compra antes do prazo.');
        } catch (ReservationException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function confirmView(string $token, InventoryService $inventory, CatalogService $catalog): Response|RedirectResponse
    {
        $reservation = $inventory->findReservation($token);

        if ($reservation === null || $reservation->userId !== auth()->id()) {
            return redirect()->route('events.index')->with('error', 'Reserva não encontrada ou expirada.');
        }

        return Inertia::render('orders/confirm', [
            'token' => $token,
            'expires_at' => $reservation->expiresAt->toIso8601String(),
            'event' => $catalog->event($reservation->eventId)['event'],
        ]);
    }

    /**
     * Executa a SAGA: claim -> cobrança -> registro da venda (ou compensação).
     */
    public function confirm(ConfirmPurchaseRequest $request, string $token, PurchaseSaga $saga): RedirectResponse
    {
        try {
            $order = $saga->execute($token, $request->user()->id, $request->cardNumber());

            return redirect()
                ->route('orders.success', ['order' => $order->id])
                ->with('success', 'Compra confirmada!');
        } catch (PurchaseFailed $e) {
            if ($e->canRetry()) {
                return redirect()->route('orders.confirm-view', ['token' => $token])->with('error', $e->getMessage());
            }

            return redirect()->route('events.index')->with('error', $e->getMessage());
        } catch (ReservationException $e) {
            return redirect()->route('events.index')->with('error', $e->getMessage());
        }
    }

    public function success(int $orderId): Response
    {
        $order = Order::with(['event', 'ticket'])
            ->where('user_id', auth()->id())
            ->where('status', 'confirmed')
            ->findOrFail($orderId);

        return Inertia::render('orders/success', [
            'order' => [
                'id' => $order->id,
                'uuid' => $order->uuid,
                'event_name' => $order->event->name,
                'ticket_code' => $order->ticket->code,
                'amount' => $order->amount,
                'confirmed_at' => $order->updated_at->toIso8601String(),
            ],
        ]);
    }

    /**
     * "Minhas compras" — lado de LEITURA do CQRS: vem só do read model no Redis.
     */
    public function index(OrderHistory $history): Response
    {
        try {
            $orders = $history->forUser(auth()->id());
            $available = true;
        } catch (Throwable) {
            $orders = [];
            $available = false; // Redis fora: a página abre e avisa, em vez de quebrar
        }

        return Inertia::render('orders/index', [
            'orders' => $orders,
            'read_model_available' => $available,
        ]);
    }
}
