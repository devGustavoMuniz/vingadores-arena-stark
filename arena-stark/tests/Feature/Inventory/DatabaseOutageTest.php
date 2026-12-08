<?php

use App\Inventory\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/**
 * "Derruba" o MySQL: a conexão padrão passa a apontar para uma porta fechada
 * (Connection refused imediato). Ao final, volta para o SQLite do teste — o
 * RefreshDatabase faz o rollback na conexão padrão.
 */
function takeDatabaseDown(): void
{
    config(['database.connections.mysql_down' => [
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'port' => 1,
        'database' => 'arena_stark',
        'username' => 'x',
        'password' => 'x',
        'options' => [PDO::ATTR_TIMEOUT => 1],
    ]]);
    DB::setDefaultConnection('mysql_down');
    Auth::forgetGuards(); // o próximo request busca o usuário no banco de novo
}

beforeEach(function () {
    config(['cache.default' => 'redis']);
    Redis::flushdb();
    Cache::flush();
    $this->originalConnection = DB::getDefaultConnection();
});

afterEach(function () {
    DB::setDefaultConnection($this->originalConnection);
});

it('MySQL fora com usuário logado: a vitrine abre do cache, como anônima e com aviso', function () {
    $event = Event::factory()->create(['status' => 'active', 'available_tickets' => 5]);
    $user = User::factory()->create();
    $session = [Auth::guard()->getName() => $user->id];

    // aquece o cache do catálogo com o banco no ar
    $this->withSession($session)->get('/events')->assertOk();
    $this->withSession($session)->get("/events/{$event->id}")->assertOk();

    takeDatabaseDown();

    $this->withSession($session)->get('/events')
        ->assertOk()
        ->assertHeader('X-Cache', 'catalog=HIT')
        ->assertInertia(fn ($page) => $page
            ->has('events', 1)
            ->where('auth.user', null)
            ->where('infraDegraded', true));

    $this->withSession($session)->get("/events/{$event->id}")->assertOk();
});

it('MySQL fora: a compra falha de forma controlada, sem tela 500', function () {
    $event = Event::factory()->create(['status' => 'active', 'available_tickets' => 5]);
    $user = User::factory()->create();

    takeDatabaseDown();

    $this->withSession([Auth::guard()->getName() => $user->id])
        ->post('/orders/reserve', ['event_id' => $event->id])
        ->assertRedirect('/events')
        ->assertSessionHas('error', fn (string $msg) => str_contains($msg, 'instabilidade no banco'));
});

it('MySQL fora: a API responde 503 em JSON', function () {
    takeDatabaseDown();

    $this->getJson('/api/catalog/events/999')
        ->assertStatus(503)
        ->assertJson(['error' => 'database_unavailable']);
});

it('erro de SQL comum (não é queda) continua sendo 500', function () {
    Route::middleware('web')->get('/_sql-bug', fn () => DB::select('select * from tabela_que_nao_existe'));

    $this->get('/_sql-bug')->assertStatus(500);
});
