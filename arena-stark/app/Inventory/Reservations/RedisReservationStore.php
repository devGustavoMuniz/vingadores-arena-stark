<?php

namespace App\Inventory\Reservations;

use App\Inventory\Exceptions\ReservationException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Redis;

/**
 * Guarda estoque e reservas no Redis usando scripts Lua atômicos (ver lua/*.lua).
 *
 * Chaves (o Laravel adiciona o prefixo REDIS_PREFIX automaticamente):
 *  - inventory:stock:{event}        ingressos livres para reservar
 *  - inventory:held:{event}         reservas abertas, ainda não vendidas no MySQL
 *  - inventory:reservation:{token}  hash da reserva (event_id, user_id, expires_at, status)
 *  - inventory:expirations          ZSET token -> expires_at, varrido pelo reaper
 *
 * Invariante: stock = events.available_tickets (MySQL) - held.
 */
class RedisReservationStore
{
    public const EXPIRATIONS_KEY = 'inventory:expirations';

    /** @var array<string, string> */
    private array $scripts = [];

    public function stockKey(int $eventId): string
    {
        return "inventory:stock:{$eventId}";
    }

    public function heldKey(int $eventId): string
    {
        return "inventory:held:{$eventId}";
    }

    public function reservationKey(string $token): string
    {
        return "inventory:reservation:{$token}";
    }

    /**
     * @return int 1 reservado | 0 esgotado | -1 estoque não inicializado
     */
    public function reserve(string $token, int $eventId, int $userId, CarbonImmutable $expiresAt): int
    {
        return (int) $this->run('reserve', [
            $this->stockKey($eventId),
            $this->heldKey($eventId),
            $this->reservationKey($token),
            self::EXPIRATIONS_KEY,
        ], [$token, $eventId, $userId, $expiresAt->getTimestamp()]);
    }

    /**
     * Lê "held" — deve ser chamado ANTES de ler o MySQL (ver init_stock.lua).
     */
    public function held(int $eventId): int
    {
        return (int) Redis::get($this->heldKey($eventId));
    }

    public function initStock(int $eventId, int $value): bool
    {
        return (int) $this->run('init_stock', [$this->stockKey($eventId)], [$value]) === 1;
    }

    public function hasStock(int $eventId): bool
    {
        return (bool) Redis::exists($this->stockKey($eventId));
    }

    /**
     * Estoque de vários eventos em um único round-trip (MGET).
     *
     * @param  list<int>  $eventIds
     * @return array<int, int|null> null quando a chave não existe
     */
    public function stocks(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }

        $values = Redis::mget(array_map($this->stockKey(...), $eventIds));

        $result = [];
        foreach ($eventIds as $i => $id) {
            $value = $values[$i] ?? null;
            $result[$id] = ($value === null || $value === false) ? null : (int) $value;
        }

        return $result;
    }

    public function find(string $token): ?Reservation
    {
        $data = Redis::hgetall($this->reservationKey($token));

        if (! is_array($data) || $data === []) {
            return null;
        }

        return new Reservation(
            token: $token,
            eventId: (int) $data['event_id'],
            userId: (int) $data['user_id'],
            expiresAt: CarbonImmutable::createFromTimestamp((int) $data['expires_at']),
        );
    }

    public function claim(string $token, int $userId): Reservation
    {
        $result = (int) $this->run('claim', [
            $this->reservationKey($token),
            self::EXPIRATIONS_KEY,
        ], [$token, $userId, now()->getTimestamp()]);

        return match ($result) {
            1 => $this->find($token) ?? throw ReservationException::notFound(),
            -2 => throw ReservationException::notOwner(),
            -3 => throw ReservationException::alreadyProcessing(),
            -4 => throw ReservationException::expired(),
            default => throw ReservationException::notFound(),
        };
    }

    public function unclaim(string $token): bool
    {
        return (int) $this->run('unclaim', [
            $this->reservationKey($token),
            self::EXPIRATIONS_KEY,
        ], [$token]) === 1;
    }

    public function finalize(Reservation $reservation): bool
    {
        return (int) $this->run('finalize', [
            $this->reservationKey($reservation->token),
            $this->heldKey($reservation->eventId),
            self::EXPIRATIONS_KEY,
        ], [$reservation->token]) === 1;
    }

    /**
     * @param  int|null  $onlyIfExpiredAt  se informado, só libera reservas "held" vencidas até este instante
     */
    public function release(string $token, int $eventId, ?int $onlyIfExpiredAt = null): bool
    {
        return (int) $this->run('release', [
            $this->reservationKey($token),
            $this->stockKey($eventId),
            $this->heldKey($eventId),
            self::EXPIRATIONS_KEY,
        ], [$token, $onlyIfExpiredAt ?? '']) === 1;
    }

    /**
     * @return list<string> tokens cujo prazo já venceu
     */
    public function expiredTokens(int $now, int $limit = 200): array
    {
        return Redis::zrangebyscore(self::EXPIRATIONS_KEY, '-inf', (string) $now, ['limit' => [0, $limit]]);
    }

    public function eventIdOf(string $token): ?int
    {
        $id = Redis::hget($this->reservationKey($token), 'event_id');

        return $id === null || $id === false ? null : (int) $id;
    }

    public function forgetStock(int $eventId): void
    {
        Redis::del($this->stockKey($eventId));
    }

    /**
     * @param  list<string>  $keys
     * @param  list<int|string>  $args
     */
    private function run(string $script, array $keys, array $args): mixed
    {
        $this->scripts[$script] ??= (string) file_get_contents(__DIR__."/lua/{$script}.lua");

        return Redis::eval($this->scripts[$script], count($keys), ...$keys, ...$args);
    }
}
