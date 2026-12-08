<?php

namespace App\Http\Controllers;

use App\Inventory\Models\Event;
use App\Inventory\Reservations\RedisReservationStore;
use App\Inventory\Services\InventoryService;
use App\Orders\ReadModel\OrderHistory;
use App\Shared\Cache\CacheMetrics;
use App\Shared\Observability\CorrelationId;
use App\Shared\Outbox\Outbox;
use App\Shared\Outbox\OutboxRelay;
use App\Shared\Resilience\CircuitBreaker;
use App\Shared\Resilience\RedisHealth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Painel operacional (vitrine + teste do caos): cache, estoque, filas,
 * circuit breaker e saúde de cada dependência — atualizado a cada 2s.
 * Cada bloco é independente: se uma dependência cair, só o bloco dela some.
 */
class PainelController extends Controller
{
    public function index(
        InventoryService $inventory,
        RedisReservationStore $store,
        OrderHistory $history,
        CacheMetrics $metrics,
        OutboxRelay $relay,
        RedisHealth $redisHealth,
    ): Response {
        $events = Event::query()->where('status', 'active')->orderBy('starts_at')->get(['id', 'name', 'total_tickets', 'available_tickets']);
        $ids = $events->pluck('id')->all();

        $stocks = $this->attempt(fn () => $inventory->stocks($ids), []);
        $held = $this->attempt(fn () => array_combine($ids, array_map($store->held(...), $ids)), []);
        $sales = $this->attempt(fn () => $history->salesByEvent($ids), []);

        return Inertia::render('painel', [
            'events' => $events->map(fn (Event $e) => [
                'id' => $e->id,
                'name' => $e->name,
                'total' => $e->total_tickets,
                'mysql_available' => $e->available_tickets,
                'stock' => $stocks[$e->id] ?? null,
                'held' => $held[$e->id] ?? null,
                'sold' => $sales[$e->id]['sold'] ?? null,
                'revenue_cents' => $sales[$e->id]['revenue_cents'] ?? null,
            ]),
            'cache' => $metrics->snapshot(['catalog'])['catalog'],
            'stats' => $this->attempt(fn () => $history->stats(), null),
            'redis' => [
                'up' => $redisHealth->isUp(),
                'degraded_since' => $redisHealth->degradedSince(),
                'memory' => $this->attempt(fn () => Redis::info('memory')['used_memory_human'] ?? null, null),
                'keys' => $this->attempt(fn () => Redis::dbsize(), null),
            ],
            'payment' => [
                'circuit' => $this->breaker()->state(),
                'health' => $this->paymentHealth(),
            ],
            'messaging' => [
                'outbox_pending' => $this->attempt(fn () => $relay->pendingCount(), null),
                'stream_length' => $this->attempt(fn () => Redis::xlen(Outbox::ORDERS_STREAM), null),
                'dlq_length' => $this->attempt(fn () => Redis::xlen(Outbox::ORDERS_STREAM.':dlq'), null),
                'groups' => $this->attempt(fn () => $this->groups(), []),
            ],
        ]);
    }

    /** Troca o modo de falha do payment-service (normal | slow | error). */
    public function chaos(Request $request): RedirectResponse
    {
        $mode = $request->validate(['mode' => ['required', 'in:normal,slow,error']])['mode'];

        try {
            Http::baseUrl(config('services_internal.payment.url'))
                ->withHeaders([CorrelationId::HEADER => app(CorrelationId::class)->get()])
                ->timeout(2)
                ->put('/admin/chaos', ['mode' => $mode])
                ->throw();
        } catch (Throwable) {
            return back()->with('error', 'payment-service inacessível — não foi possível trocar o modo.');
        }

        return back()->with('success', "payment-service em modo \"{$mode}\".");
    }

    public function resetMetrics(CacheMetrics $metrics): RedirectResponse
    {
        $metrics->reset(['catalog']);
        $this->breaker()->reset();

        return back()->with('success', 'Métricas de cache e circuit breaker zerados.');
    }

    /** @return list<array{name: string, pending: int, lag: int|null}> */
    private function groups(): array
    {
        $groups = Redis::xinfo('GROUPS', Outbox::ORDERS_STREAM) ?: [];

        return array_map(fn (array $g) => [
            'name' => (string) $g['name'],
            'pending' => (int) $g['pending'],
            'lag' => isset($g['lag']) ? (int) $g['lag'] : null,
        ], $groups);
    }

    /** @return array{up: bool, mode: string|null} */
    private function paymentHealth(): array
    {
        try {
            $body = Http::baseUrl(config('services_internal.payment.url'))->timeout(0.5)->connectTimeout(0.5)->get('/health')->json();

            return ['up' => true, 'mode' => $body['chaos_mode'] ?? null];
        } catch (Throwable) {
            return ['up' => false, 'mode' => null];
        }
    }

    private function breaker(): CircuitBreaker
    {
        $config = config('services_internal.payment.breaker');

        return new CircuitBreaker('payment', $config['failures'], $config['window'], $config['open_seconds']);
    }

    private function attempt(\Closure $fn, mixed $default): mixed
    {
        try {
            return $fn();
        } catch (Throwable) {
            return $default;
        }
    }
}
