<?php

use App\Inventory\Models\Event;
use App\Inventory\Services\InventoryService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function () {
    Redis::flushdb();
    // payment-service simulado na fronteira HTTP (o resto do fluxo é real)
    config(['services_internal.payment.url' => 'http://payment.test']);
    Http::fake(['payment.test/payments' => Http::response([
        'id' => 'pay-1', 'order_id' => 'x', 'amount_cents' => 1, 'status' => 'approved', 'reason' => null, 'created_at' => now()->toIso8601String(),
    ], 201)]);
});

/** Extrai o token da URL de redirecionamento /orders/confirm/{token}. */
function reservationTokenFrom($response): string
{
    $location = $response->headers->get('Location');
    expect($location)->toContain('/orders/confirm/');

    return basename(parse_url($location, PHP_URL_PATH));
}

describe('Listagem de eventos', function () {
    it('lista os eventos ativos em /events', function () {
        Event::factory()->count(3)->create(['status' => 'active', 'available_tickets' => 10]);
        Event::factory()->create(['status' => 'cancelled', 'available_tickets' => 0]);

        $this->get('/events')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('events/index')
                ->has('events', 3)
                ->where('degraded', false)
            );
    });

    it('mostra detalhes em /events/{id}', function () {
        $event = Event::factory()->create(['status' => 'active', 'available_tickets' => 50]);

        $this->get("/events/{$event->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('events/show')
                ->where('event.id', $event->id)
                ->where('event.available_tickets', 50)
                ->where('event.is_available', true)
            );
    });

    it('retorna 404 para evento inexistente', function () {
        $this->get('/events/9999')->assertNotFound();
    });
});

describe('Fluxo de compra (ponta a ponta)', function () {
    it('reserva → confirma → sucesso, usando o token real do redirect', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create(['available_tickets' => 5, 'price' => 100.00, 'status' => 'active']);

        $reserve = $this->actingAs($user)->post('/orders/reserve', ['event_id' => $event->id]);
        $reserve->assertSessionHas('success');
        $token = reservationTokenFrom($reserve);

        $this->get("/orders/confirm/{$token}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('orders/confirm')->where('event.id', $event->id));

        $this->post("/orders/confirm/{$token}")->assertRedirectContains('/orders/success/');

        $this->assertDatabaseHas('orders', [
            'user_id' => $user->id,
            'event_id' => $event->id,
            'status' => 'confirmed',
            'reservation_token' => $token,
        ]);
        expect($event->fresh()->available_tickets)->toBe(4)
            ->and(app(InventoryService::class)->getAvailableStock($event->id))->toBe(4);
    });

    it('o estoque exibido na listagem cai assim que alguém reserva', function () {
        $event = Event::factory()->create(['available_tickets' => 10, 'status' => 'active']);
        $this->get('/events'); // aquece o cache do catálogo

        $this->actingAs(User::factory()->create())->post('/orders/reserve', ['event_id' => $event->id]);

        $this->get('/events')->assertInertia(fn ($page) => $page->where('events.0.available_tickets', 9));
    });

    it('falha a reserva quando o evento está esgotado', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create(['available_tickets' => 0, 'status' => 'active']);

        $this->actingAs($user)
            ->post('/orders/reserve', ['event_id' => $event->id])
            ->assertRedirect()
            ->assertSessionHas('error');
    });

    it('exige login para reservar', function () {
        $event = Event::factory()->create(['available_tickets' => 10]);

        $this->post('/orders/reserve', ['event_id' => $event->id])->assertRedirect('/login');
    });

    it('rejeita confirmação com token inválido', function () {
        $this->actingAs(User::factory()->create())
            ->post('/orders/confirm/invalid-token-xyz')
            ->assertRedirect('/events')
            ->assertSessionHas('error');
    });

    it('outro usuário não consegue usar nem destruir a reserva alheia', function () {
        $owner = User::factory()->create();
        $event = Event::factory()->create(['available_tickets' => 5, 'status' => 'active']);
        $token = reservationTokenFrom($this->actingAs($owner)->post('/orders/reserve', ['event_id' => $event->id]));

        $this->actingAs(User::factory()->create())
            ->post("/orders/confirm/{$token}")
            ->assertSessionHas('error');

        $this->actingAs($owner)->post("/orders/confirm/{$token}")->assertRedirectContains('/orders/success/');
    });
});
