<?php

namespace App\Inventory\Services;

use App\Inventory\Models\Event;
use App\Shared\Cache\CacheStatus;
use App\Shared\Cache\SwrCache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Leitura do catálogo de eventos (lado "query", muito mais lido que escrito).
 *
 * Dados estáticos (nome, local, preço...) ficam no cache com SWR. O estoque NÃO
 * vai junto: muda a cada venda, então é lido ao vivo do Redis (1 MGET) e mesclado.
 * Resultado: listar eventos com cache quente = 0 consultas ao MySQL.
 */
class CatalogService
{
    public const LIST_KEY = 'catalog:events:active';

    public function __construct(
        private readonly SwrCache $cache,
        private readonly CacheStatus $status,
        private readonly InventoryService $inventory,
    ) {}

    /**
     * @return array{events: list<array<string, mixed>>, degraded: bool}
     */
    public function activeEvents(bool $bypassCache = false): array
    {
        if ($bypassCache || ! config('inventory.catalog.cache_enabled')) {
            // Linha de base do benchmark: tudo direto do MySQL, como na Sprint 1.
            $this->status->record('catalog', 'BYPASS');

            return ['events' => $this->withDatabaseStock($this->loadActive()), 'degraded' => false];
        }

        try {
            $result = $this->cache->remember('catalog', self::LIST_KEY, ...$this->ttl(), loader: fn () => $this->loadActive());

            return ['events' => $this->withLiveStock($result->data), 'degraded' => $result->degraded];
        } catch (Throwable $e) {
            return $this->databaseFallback($e, fn () => $this->loadActive());
        }
    }

    /**
     * @return array{event: array<string, mixed>|null, degraded: bool}
     */
    public function event(int $id, bool $bypassCache = false): array
    {
        if ($bypassCache || ! config('inventory.catalog.cache_enabled')) {
            $this->status->record('catalog', 'BYPASS');
            $event = $this->loadOne($id);

            return ['event' => $event ? $this->withDatabaseStock([$event])[0] : null, 'degraded' => false];
        }

        try {
            $result = $this->cache->remember('catalog', $this->eventKey($id), ...$this->ttl(), loader: fn () => $this->loadOne($id));

            return [
                'event' => $result->data ? $this->withLiveStock([$result->data])[0] : null,
                'degraded' => $result->degraded,
            ];
        } catch (Throwable $e) {
            $fallback = $this->databaseFallback($e, fn () => array_filter([$this->loadOne($id)]));

            return ['event' => $fallback['events'][0] ?? null, 'degraded' => true];
        }
    }

    /**
     * Invalidação: chamada quando um evento é criado/alterado/removido.
     */
    public function forget(?int $eventId = null): void
    {
        try {
            $this->cache->forget(self::LIST_KEY);
            if ($eventId !== null) {
                $this->cache->forget($this->eventKey($eventId));
            }
        } catch (Throwable $e) {
            Log::warning('catalog.invalidation_failed', ['event_id' => $eventId, 'error' => $e->getMessage()]);
        }
    }

    public function eventKey(int $id): string
    {
        return "catalog:event:{$id}";
    }

    /** @return array{fresh: int, maxAge: int} */
    private function ttl(): array
    {
        return [
            'fresh' => (int) config('inventory.catalog.fresh_ttl'),
            'maxAge' => (int) config('inventory.catalog.max_age'),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function loadActive(): array
    {
        return Event::query()
            ->where('status', 'active')
            ->orderBy('starts_at')
            ->get()
            ->map(fn (Event $event) => $this->present($event))
            ->all();
    }

    /** @return array<string, mixed>|null */
    private function loadOne(int $id): ?array
    {
        $event = Event::query()->find($id);

        return $event ? $this->present($event) : null;
    }

    /** @return array<string, mixed> */
    private function present(Event $event): array
    {
        return [
            'id' => $event->id,
            'name' => $event->name,
            'description' => $event->description,
            'venue' => $event->venue,
            'starts_at' => $event->starts_at->toIso8601String(),
            'price' => $event->price,
            'status' => $event->status,
            'total_tickets' => $event->total_tickets,
            // usado só no modo sem cache / fallback
            'db_available_tickets' => $event->available_tickets,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    private function withLiveStock(array $events): array
    {
        $stocks = $this->inventory->stocks(array_column($events, 'id'));

        return array_map(fn (array $event) => $this->finish($event, $stocks[$event['id']] ?? 0), $events);
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    private function withDatabaseStock(array $events): array
    {
        return array_map(fn (array $event) => $this->finish($event, (int) $event['db_available_tickets']), $events);
    }

    /** @return array<string, mixed> */
    private function finish(array $event, int $available): array
    {
        unset($event['db_available_tickets']);

        return $event + [
            'available_tickets' => max($available, 0),
            'is_available' => $event['status'] === 'active' && $available > 0,
        ];
    }

    /**
     * Redis fora (ou falha inesperada no cache): lê direto do MySQL e avisa a UI.
     *
     * @return array{events: list<array<string, mixed>>, degraded: bool}
     */
    private function databaseFallback(Throwable $e, \Closure $loader): array
    {
        Log::warning('catalog.cache_unavailable', ['error' => $e->getMessage()]);
        $this->status->record('catalog', 'FALLBACK');

        $events = array_values($loader());
        $stocks = $this->inventory->databaseStocks(array_column($events, 'id'));

        return [
            'events' => array_map(fn (array $event) => $this->finish($event, $stocks[$event['id']] ?? 0), $events),
            'degraded' => true,
        ];
    }
}
