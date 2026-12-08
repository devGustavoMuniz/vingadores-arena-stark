<?php

namespace App\Inventory\Reservations;

use App\Inventory\Exceptions\ReservationException;
use App\Inventory\Models\Event;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reservas no MySQL — usado SÓ quando o Redis está fora (modo degradado).
 *
 * A atomicidade vem do lock pessimista: SELECT ... FOR UPDATE na linha do evento
 * serializa as reservas concorrentes do mesmo evento. É mais lento que o Lua no
 * Redis (contenção de lock), mas mantém a garantia de não vender a mais.
 *
 * Disponível = events.available_tickets - reservas ativas nesta tabela.
 * Reservas que estavam no Redis quando ele caiu não aparecem aqui; se uma delas
 * for confirmada depois, a guarda do MySQL (available_tickets > 0) impede a
 * venda a mais e a SAGA estorna.
 */
class DatabaseReservationStore
{
    public const TOKEN_PREFIX = 'db_';

    public static function owns(string $token): bool
    {
        return str_starts_with($token, self::TOKEN_PREFIX);
    }

    public function reserve(int $eventId, int $userId, CarbonImmutable $expiresAt): Reservation
    {
        return DB::transaction(function () use ($eventId, $userId, $expiresAt) {
            $event = Event::query()->lockForUpdate()->findOrFail($eventId);

            if ($event->available_tickets - $this->activeCount($eventId) <= 0) {
                throw ReservationException::soldOut();
            }

            $token = self::TOKEN_PREFIX.Str::random(40);

            DB::table('inventory_db_reservations')->insert([
                'token' => $token,
                'event_id' => $eventId,
                'user_id' => $userId,
                'status' => 'held',
                'expires_at' => $expiresAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return new Reservation($token, $eventId, $userId, $expiresAt);
        });
    }

    public function activeCount(int $eventId): int
    {
        return DB::table('inventory_db_reservations')
            ->where('event_id', $eventId)
            ->where(fn ($q) => $q->where('status', 'claimed')->orWhere('expires_at', '>', now()))
            ->count();
    }

    /** @param list<int> $eventIds @return array<int, int> */
    public function activeCounts(array $eventIds): array
    {
        return DB::table('inventory_db_reservations')
            ->whereIn('event_id', $eventIds)
            ->where(fn ($q) => $q->where('status', 'claimed')->orWhere('expires_at', '>', now()))
            ->groupBy('event_id')
            ->pluck(DB::raw('count(*)'), 'event_id')
            ->map(fn ($c) => (int) $c)
            ->all();
    }

    public function find(string $token): ?Reservation
    {
        $row = DB::table('inventory_db_reservations')->where('token', $token)->first();

        return $row ? $this->toReservation($row) : null;
    }

    public function claim(string $token, int $userId): Reservation
    {
        return DB::transaction(function () use ($token, $userId) {
            $row = DB::table('inventory_db_reservations')->where('token', $token)->lockForUpdate()->first();

            match (true) {
                $row === null => throw ReservationException::notFound(),
                (int) $row->user_id !== $userId => throw ReservationException::notOwner(),
                $row->status !== 'held' => throw ReservationException::alreadyProcessing(),
                CarbonImmutable::parse($row->expires_at)->isPast() => throw ReservationException::expired(),
                default => null,
            };

            DB::table('inventory_db_reservations')->where('token', $token)->update(['status' => 'claimed', 'updated_at' => now()]);

            return $this->toReservation($row);
        });
    }

    public function unclaim(string $token): void
    {
        DB::table('inventory_db_reservations')->where('token', $token)->update(['status' => 'held', 'updated_at' => now()]);
    }

    /** Venda concluída ou compensação: a reserva deixa de existir. */
    public function remove(string $token): bool
    {
        return DB::table('inventory_db_reservations')->where('token', $token)->delete() > 0;
    }

    public function releaseExpired(): int
    {
        return DB::table('inventory_db_reservations')
            ->where('status', 'held')
            ->where('expires_at', '<=', now())
            ->delete();
    }

    private function toReservation(object $row): Reservation
    {
        return new Reservation(
            token: $row->token,
            eventId: (int) $row->event_id,
            userId: (int) $row->user_id,
            expiresAt: CarbonImmutable::parse($row->expires_at),
        );
    }
}
