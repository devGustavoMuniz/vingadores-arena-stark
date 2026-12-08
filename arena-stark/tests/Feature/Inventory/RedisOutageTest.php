<?php

use App\Inventory\Exceptions\ReservationException;
use App\Inventory\Models\Event;
use App\Inventory\Reservations\DatabaseReservationStore;
use App\Inventory\Services\InventoryService;
use App\Models\User;
use App\Orders\Payments\PaymentGateway;
use App\Orders\Saga\PurchaseSaga;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\FakePaymentGateway;

uses(RefreshDatabase::class);

/**
 * "Derruba" o Redis: aponta as conexões para um host inexistente (falha de DNS
 * imediata). O RedisManager copia a config ao nascer, então é preciso recriá-lo.
 */
function pointRedisTo(string $host): void
{
    config([
        'database.redis.default.host' => $host,
        'database.redis.cache.host' => $host,
        'database.redis.default.max_retries' => 0,
        'database.redis.cache.max_retries' => 0,
    ]);
    app()->forgetInstance('redis');
    Redis::clearResolvedInstances();
    app('cache')->forgetDriver(['redis', 'failover']);
}

function takeRedisDown(): void
{
    pointRedisTo('redis-fora.invalid');
}

function bringRedisBack(string $host): void
{
    pointRedisTo($host);
}

beforeEach(function () {
    Redis::flushdb();
    Cache::store('file')->forget('inventory:redis_degraded_since');
    $this->redisHost = config('database.redis.default.host');
    $this->app->instance(PaymentGateway::class, new FakePaymentGateway);
    $this->inventory = app(InventoryService::class);
});

afterEach(function () {
    bringRedisBack($this->redisHost);
    Cache::store('file')->forget('inventory:redis_degraded_since');
});

it('Redis fora: a reserva cai para o MySQL (FOR UPDATE) e a compra completa funciona', function () {
    $event = Event::factory()->create(['available_tickets' => 3, 'status' => 'active']);
    $user = User::factory()->create();

    takeRedisDown();

    $reservation = $this->inventory->reserve($event->id, $user->id);
    expect(DatabaseReservationStore::owns($reservation->token))->toBeTrue()
        ->and($this->inventory->getAvailableStock($event->id))->toBe(2);

    $order = app(PurchaseSaga::class)->execute($reservation->token, $user->id, '4242424242424242');

    expect($order->status)->toBe('confirmed')
        ->and($event->fresh()->available_tickets)->toBe(2)
        ->and(DB::table('inventory_db_reservations')->count())->toBe(0)
        ->and(DB::table('outbox_messages')->where('type', 'order.confirmed')->count())->toBe(1); // sai quando o Redis voltar
});

it('Redis fora: continua sem overselling (estoque esgota pelo MySQL)', function () {
    $event = Event::factory()->create(['available_tickets' => 2, 'status' => 'active']);
    takeRedisDown();

    $this->inventory->reserve($event->id, User::factory()->create()->id);
    $this->inventory->reserve($event->id, User::factory()->create()->id);

    expect(fn () => $this->inventory->reserve($event->id, User::factory()->create()->id))
        ->toThrow(ReservationException::class, 'esgotados');
});

it('Redis volta: o estoque é reconciliado com o que foi vendido no modo degradado', function () {
    $event = Event::factory()->create(['available_tickets' => 10, 'status' => 'active']);
    $user = User::factory()->create();
    expect($this->inventory->getAvailableStock($event->id))->toBe(10); // Redis conhece "10"

    takeRedisDown();
    $token = $this->inventory->reserve($event->id, $user->id)->token;
    app(PurchaseSaga::class)->execute($token, $user->id, '4242424242424242'); // vendeu 1 no MySQL
    $this->inventory->reserve($event->id, User::factory()->create()->id);    // 1 reserva aberta no MySQL

    bringRedisBack($this->redisHost);
    expect((int) Redis::get("inventory:stock:{$event->id}"))->toBe(10); // Redis desatualizado

    expect($this->inventory->recoverFromDegradedMode())->toBe(1)
        ->and($this->inventory->getAvailableStock($event->id))->toBe(8) // 10 - 1 vendido - 1 reservado
        ->and($this->inventory->recoverFromDegradedMode())->toBeNull(); // marca limpa
});

it('Redis fora: o catálogo abre direto do MySQL, avisando que está degradado', function () {
    config(['cache.default' => 'redis']);
    Event::factory()->count(2)->create(['status' => 'active', 'available_tickets' => 5]);
    takeRedisDown();

    $this->get('/events')
        ->assertOk()
        ->assertHeader('X-Cache', 'catalog=FALLBACK')
        ->assertInertia(fn ($page) => $page->has('events', 2)->where('degraded', true)->where('events.0.available_tickets', 5));
});

it('Redis fora com cache em failover: o catálogo sai normal, mas o aviso de degradado aparece', function () {
    // Cenário real do compose: cache no store "failover" (Redis -> MySQL). O catálogo
    // é servido pelo cache do MySQL e NÃO se considera degradado; o aviso vem da marca
    // que o RedisHealth grava ao detectar a queda.
    Event::factory()->create(['status' => 'active', 'available_tickets' => 5]);
    $this->get('/events')->assertInertia(fn ($page) => $page->where('infraDegraded', false));

    takeRedisDown();
    $this->get('/events')->assertOk(); // a leitura do estoque ao vivo detecta a queda

    $this->get('/events')->assertInertia(fn ($page) => $page->where('infraDegraded', true));

    bringRedisBack($this->redisHost);
    $this->inventory->recoverFromDegradedMode();

    $this->get('/events')->assertInertia(fn ($page) => $page->where('infraDegraded', false));
});
