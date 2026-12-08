<?php

use App\Inventory\Exceptions\ReservationException;
use App\Inventory\Models\Event;
use App\Inventory\Reservations\ConcurrentBuyers;
use App\Inventory\Reservations\RedisReservationStore;
use App\Inventory\Services\InventoryService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function () {
    Redis::flushdb();
    $this->inventory = app(InventoryService::class);
    $this->store = app(RedisReservationStore::class);
});

describe('estoque', function () {
    it('lê o estoque do Redis e o reconstrói do MySQL quando a chave não existe', function () {
        $event = Event::factory()->create(['available_tickets' => 50]);

        expect(Redis::exists($this->store->stockKey($event->id)))->toBe(0)
            ->and($this->inventory->getAvailableStock($event->id))->toBe(50)
            ->and((int) Redis::get($this->store->stockKey($event->id)))->toBe(50);
    });

    it('reflete a reserva imediatamente no estoque exibido (mesma chave)', function () {
        $event = Event::factory()->create(['available_tickets' => 10]);

        $this->inventory->reserve($event->id, User::factory()->create()->id);

        expect($this->inventory->getAvailableStock($event->id))->toBe(9);
    });

    it('reconstrói descontando as reservas abertas (Redis reiniciado no meio da venda)', function () {
        $event = Event::factory()->create(['available_tickets' => 10]);
        $this->inventory->reserve($event->id, User::factory()->create()->id);
        $this->inventory->reserve($event->id, User::factory()->create()->id);

        Redis::del($this->store->stockKey($event->id)); // simula perda da chave

        expect($this->inventory->getAvailableStock($event->id))->toBe(8);
    });
});

describe('reserva', function () {
    it('reserva mesmo sem aquecimento prévio da chave (antes negava a venda)', function () {
        $event = Event::factory()->create(['available_tickets' => 3]);

        $reservation = $this->inventory->reserve($event->id, User::factory()->create()->id);

        expect($reservation->token)->toBeString()->not->toBeEmpty()
            ->and($this->inventory->getAvailableStock($event->id))->toBe(2);
    });

    it('recusa quando esgotado', function () {
        $event = Event::factory()->create(['available_tickets' => 1]);
        $this->inventory->reserve($event->id, User::factory()->create()->id);

        $this->inventory->reserve($event->id, User::factory()->create()->id);
    })->throws(ReservationException::class, 'esgotados');

    it('recusa evento cancelado', function () {
        $event = Event::factory()->create(['available_tickets' => 5, 'status' => 'cancelled']);

        $this->inventory->reserve($event->id, User::factory()->create()->id);
    })->throws(ReservationException::class, 'não está disponível');

    it('não permite que outro usuário tranque ou destrua a reserva', function () {
        $event = Event::factory()->create(['available_tickets' => 5]);
        $owner = User::factory()->create();
        $reservation = $this->inventory->reserve($event->id, $owner->id);

        expect(fn () => $this->inventory->claim($reservation->token, User::factory()->create()->id))
            ->toThrow(ReservationException::class, 'outro usuário');

        // a reserva continua intacta para o dono
        expect($this->inventory->claim($reservation->token, $owner->id)->eventId)->toBe($event->id);
    });

    it('não permite dois checkouts simultâneos da mesma reserva', function () {
        $event = Event::factory()->create(['available_tickets' => 5]);
        $user = User::factory()->create();
        $reservation = $this->inventory->reserve($event->id, $user->id);

        $this->inventory->claim($reservation->token, $user->id);
        $this->inventory->claim($reservation->token, $user->id);
    })->throws(ReservationException::class, 'pagamento em andamento');
});

describe('ciclo de vida', function () {
    it('venda: emite ingresso no MySQL e finaliza sem mexer no estoque do Redis', function () {
        $event = Event::factory()->create(['available_tickets' => 5]);
        $user = User::factory()->create();
        $reservation = $this->inventory->claim($this->inventory->reserve($event->id, $user->id)->token, $user->id);

        $ticket = $this->inventory->issueTicket($reservation);
        $this->inventory->finalize($reservation);

        expect($ticket->status)->toBe('sold')
            ->and($event->fresh()->available_tickets)->toBe(4)
            ->and($this->inventory->getAvailableStock($event->id))->toBe(4)
            ->and($this->store->held($event->id))->toBe(0)
            ->and($this->inventory->findReservation($reservation->token))->toBeNull();
    });

    it('compensação: libera o ingresso uma única vez (idempotente)', function () {
        $event = Event::factory()->create(['available_tickets' => 5]);
        $reservation = $this->inventory->reserve($event->id, User::factory()->create()->id);

        expect($this->inventory->release($reservation))->toBeTrue()
            ->and($this->inventory->release($reservation))->toBeFalse()
            ->and($this->inventory->getAvailableStock($event->id))->toBe(5);
    });

    it('reaper devolve ao estoque só as reservas vencidas', function () {
        $event = Event::factory()->create(['available_tickets' => 5]);
        $user = User::factory()->create();
        $this->inventory->reserve($event->id, $user->id);

        $this->travel(config('inventory.reservation_ttl') - 5)->seconds();
        $this->inventory->reserve($event->id, $user->id);
        expect($this->inventory->getAvailableStock($event->id))->toBe(3);

        $this->travel(10)->seconds(); // só a primeira venceu
        expect($this->inventory->releaseExpired())->toBe(1)
            ->and($this->inventory->getAvailableStock($event->id))->toBe(4);
    });

    it('reaper não libera reserva com pagamento em andamento (claimed)', function () {
        $event = Event::factory()->create(['available_tickets' => 5]);
        $user = User::factory()->create();
        $token = $this->inventory->reserve($event->id, $user->id)->token;
        $this->inventory->claim($token, $user->id);

        $this->travel(config('inventory.reservation_ttl') + 1)->seconds();

        expect($this->inventory->releaseExpired())->toBe(0)
            ->and($this->inventory->getAvailableStock($event->id))->toBe(4);
    });

    it('unclaim devolve a reserva ao prazo original para nova tentativa', function () {
        $event = Event::factory()->create(['available_tickets' => 5]);
        $user = User::factory()->create();
        $token = $this->inventory->reserve($event->id, $user->id)->token;
        $this->inventory->claim($token, $user->id);

        $this->inventory->unclaim($token);

        expect($this->inventory->claim($token, $user->id)->token)->toBe($token);
    });

    it('recusa confirmar reserva vencida', function () {
        $event = Event::factory()->create(['available_tickets' => 5]);
        $user = User::factory()->create();
        $token = $this->inventory->reserve($event->id, $user->id)->token;

        $this->travel(config('inventory.reservation_ttl') + 1)->seconds();

        $this->inventory->claim($token, $user->id);
    })->throws(ReservationException::class, 'expirou');

    it('MySQL é a última defesa: não emite ingresso sem estoque no banco', function () {
        $event = Event::factory()->create(['available_tickets' => 1]);
        $user = User::factory()->create();
        $reservation = $this->inventory->reserve($event->id, $user->id);
        $event->forceFill(['available_tickets' => 0])->saveQuietly(); // Redis e MySQL divergiram

        $this->inventory->issueTicket($reservation);
    })->throws(ReservationException::class, 'esgotados');
});

describe('concorrência real', function () {
    it('200 compradores simultâneos para 50 ingressos: exatamente 50 reservas, zero overselling', function () {
        $event = Event::factory()->create(['available_tickets' => 50]);
        $this->inventory->getAvailableStock($event->id); // aquece a chave antes da largada

        $result = app(ConcurrentBuyers::class)->run($event->id, 200);

        expect($result['reserved'])->toBe(50)
            ->and($result['sold_out'])->toBe(150)
            ->and((int) Redis::get($this->store->stockKey($event->id)))->toBe(0)
            ->and($this->store->held($event->id))->toBe(50);
    });
})->skip(fn () => ! function_exists('pcntl_fork'), 'requer pcntl');
