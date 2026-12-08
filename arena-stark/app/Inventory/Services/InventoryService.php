<?php

namespace App\Inventory\Services;

use App\Inventory\Exceptions\ReservationException;
use App\Inventory\Models\Event;
use App\Inventory\Models\Ticket;
use App\Inventory\Reservations\DatabaseReservationStore;
use App\Inventory\Reservations\RedisReservationStore;
use App\Inventory\Reservations\Reservation;
use App\Shared\Resilience\RedisHealth;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * API pública do contexto Inventory: estoque, reservas e emissão de ingressos.
 * Os outros contextos (Orders) falam só com esta classe, nunca com os Models.
 *
 * Ciclo de vida de uma reserva:
 *   reserve() -> claim() -> [pagamento] -> issueTicket() + finalize()   (venda)
 *                                       -> release()                    (compensação)
 *                                       -> unclaim()                    (pagamento fora; tenta de novo)
 *   reserva "held" vencida -> releaseExpired() (reaper agendado)
 *
 * Caminho normal: Redis (Lua atômico). Se o Redis estiver FORA, as reservas novas
 * vão para o MySQL (DatabaseReservationStore, SELECT ... FOR UPDATE). O token diz
 * onde cada reserva vive (prefixo "db_"), então o resto do fluxo não muda.
 */
class InventoryService
{
    public function __construct(
        private readonly RedisReservationStore $store,
        private readonly DatabaseReservationStore $fallback,
        private readonly RedisHealth $redisHealth,
    ) {}

    /**
     * Estoque disponível para reserva (fonte: Redis; reconstrói do MySQL se faltar).
     */
    public function getAvailableStock(int $eventId): int
    {
        return $this->stocks([$eventId])[$eventId] ?? 0;
    }

    /**
     * Estoque de vários eventos com 1 MGET; só vai ao MySQL para chaves ausentes.
     * Redis fora: calcula pelo MySQL (disponível - reservas do modo degradado).
     *
     * @param  list<int>  $eventIds
     * @return array<int, int>
     */
    public function stocks(array $eventIds): array
    {
        try {
            $stocks = $this->store->stocks($eventIds);

            foreach ($stocks as $eventId => $value) {
                if ($value === null) {
                    $stocks[$eventId] = $this->rebuildStock($eventId);
                }
            }

            return $stocks;
        } catch (Throwable $e) {
            if (! RedisHealth::isConnectionFailure($e)) {
                throw $e;
            }

            // Marca a queda já na leitura do catálogo: liga o aviso de modo degradado
            // na loja e agenda a reconciliação para quando o Redis voltar.
            $this->redisHealth->markDegraded($e);

            return $this->databaseStocks($eventIds);
        }
    }

    /**
     * @param  list<int>  $eventIds
     * @return array<int, int>
     */
    public function databaseStocks(array $eventIds): array
    {
        $available = Event::query()->whereIn('id', $eventIds)->pluck('available_tickets', 'id');
        $held = $this->fallback->activeCounts($eventIds);

        $result = [];
        foreach ($eventIds as $id) {
            $result[$id] = max(0, (int) ($available[$id] ?? 0) - ($held[$id] ?? 0));
        }

        return $result;
    }

    /**
     * Reserva 1 ingresso atomicamente. Lança ReservationException se esgotado.
     */
    public function reserve(int $eventId, int $userId): Reservation
    {
        $event = Event::query()->find($eventId);

        if ($event === null || $event->status !== 'active') {
            throw ReservationException::eventUnavailable();
        }

        $expiresAt = now()->addSeconds(config('inventory.reservation_ttl'));

        try {
            return $this->reserveInRedis($eventId, $userId, $expiresAt);
        } catch (Throwable $e) {
            if (! RedisHealth::isConnectionFailure($e)) {
                throw $e;
            }

            $this->redisHealth->markDegraded($e);
            Log::warning('inventory.reserve_fallback_mysql', ['event_id' => $eventId]);

            return $this->fallback->reserve($eventId, $userId, $expiresAt);
        }
    }

    public function findReservation(string $token): ?Reservation
    {
        return $this->route($token, fn () => $this->fallback->find($token), fn () => $this->store->find($token));
    }

    /**
     * Tranca a reserva para o checkout (o reaper não a libera durante o pagamento).
     */
    public function claim(string $token, int $userId): Reservation
    {
        return $this->route($token, fn () => $this->fallback->claim($token, $userId), fn () => $this->store->claim($token, $userId));
    }

    /**
     * Pagamento indisponível: devolve a reserva ao prazo original para nova tentativa.
     */
    public function unclaim(string $token): void
    {
        $this->route($token, fn () => $this->fallback->unclaim($token), fn () => $this->store->unclaim($token));
    }

    /**
     * Emite o ingresso no MySQL. Deve rodar DENTRO da transação do pedido.
     * O "where available_tickets > 0" é a última linha de defesa contra overselling:
     * mesmo que o Redis erre, o MySQL nunca fica negativo.
     */
    public function issueTicket(Reservation $reservation): Ticket
    {
        $updated = Event::query()
            ->whereKey($reservation->eventId)
            ->where('available_tickets', '>', 0)
            ->decrement('available_tickets');

        if ($updated === 0) {
            throw ReservationException::soldOut();
        }

        return Ticket::create([
            'event_id' => $reservation->eventId,
            'code' => strtoupper(Str::random(10)),
            'status' => 'sold',
        ]);
    }

    /**
     * Venda concluída: chamar DEPOIS do commit no MySQL.
     */
    public function finalize(Reservation $reservation): void
    {
        $this->route(
            $reservation->token,
            fn () => $this->fallback->remove($reservation->token),
            fn () => $this->store->finalize($reservation),
        );
    }

    /**
     * Compensação: devolve o ingresso ao estoque. Idempotente.
     */
    public function release(Reservation $reservation): bool
    {
        return $this->route(
            $reservation->token,
            fn () => $this->fallback->remove($reservation->token),
            fn () => $this->store->release($reservation->token, $reservation->eventId),
        );
    }

    /**
     * Reaper: devolve ao estoque as reservas "held" vencidas (Redis e modo degradado).
     *
     * @return int quantidade liberada
     */
    public function releaseExpired(): int
    {
        $released = $this->fallback->releaseExpired();
        $now = now()->getTimestamp();

        try {
            foreach ($this->store->expiredTokens($now) as $token) {
                $eventId = $this->store->eventIdOf($token);

                if ($eventId !== null && $this->store->release($token, $eventId, $now)) {
                    $released++;
                }
            }
        } catch (Throwable $e) {
            if (! RedisHealth::isConnectionFailure($e)) {
                throw $e;
            }
        }

        if ($released > 0) {
            Log::info('inventory.reservations_expired', ['released' => $released]);
        }

        return $released;
    }

    /**
     * Força a reconstrução do estoque no Redis a partir do MySQL.
     */
    public function reconcile(int $eventId): int
    {
        $this->store->forgetStock($eventId);

        return $this->rebuildStock($eventId);
    }

    /**
     * Redis voltou depois de um período fora: as vendas e reservas feitas no MySQL
     * não passaram pelo Redis, então o estoque dele está desatualizado. Reconstrói
     * todos os eventos ativos e limpa a marca de degradação.
     *
     * @return int|null eventos reconciliados, ou null se não havia nada a fazer
     */
    public function recoverFromDegradedMode(): ?int
    {
        if ($this->redisHealth->degradedSince() === null || ! $this->redisHealth->isUp()) {
            return null;
        }

        $ids = Event::query()->where('status', 'active')->pluck('id')->all();
        foreach ($ids as $id) {
            $this->reconcile($id);
        }

        $this->redisHealth->clear();
        Log::info('redis.recovered_stock_reconciled', ['events' => count($ids)]);

        return count($ids);
    }

    /**
     * stock = disponível no MySQL - reservas abertas (Redis e modo degradado).
     * Lê "held" ANTES do MySQL para que uma venda concorrente faça o resultado
     * errar para menos, nunca para mais.
     */
    private function rebuildStock(int $eventId): int
    {
        $held = $this->store->held($eventId) + $this->fallback->activeCount($eventId);
        $available = (int) Event::query()->whereKey($eventId)->value('available_tickets');

        $this->store->initStock($eventId, $available - $held);

        $stocks = $this->store->stocks([$eventId]);

        Log::info('inventory.stock_rebuilt', ['event_id' => $eventId, 'available' => $available, 'held' => $held]);

        return $stocks[$eventId] ?? 0;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $database
     * @param  Closure(): T  $redis
     * @return T
     */
    private function route(string $token, Closure $database, Closure $redis): mixed
    {
        return DatabaseReservationStore::owns($token) ? $database() : $redis();
    }

    private function reserveInRedis(int $eventId, int $userId, CarbonImmutable $expiresAt): Reservation
    {
        $token = Str::random(40);

        $result = $this->store->reserve($token, $eventId, $userId, $expiresAt);

        if ($result === -1) {
            // Chave de estoque ausente (Redis reiniciou, evento novo...): reconstrói e tenta 1x.
            $this->rebuildStock($eventId);
            $result = $this->store->reserve($token, $eventId, $userId, $expiresAt);
        }

        if ($result !== 1) {
            throw ReservationException::soldOut();
        }

        return new Reservation($token, $eventId, $userId, $expiresAt);
    }
}
