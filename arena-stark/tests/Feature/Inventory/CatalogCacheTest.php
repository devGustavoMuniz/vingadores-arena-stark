<?php

use App\Inventory\Models\Event;
use App\Inventory\Reservations\ConcurrentBuyers;
use App\Inventory\Services\CatalogService;
use App\Inventory\Services\InventoryService;
use App\Shared\Cache\CacheMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Mesmo store da produção: cache e locks no Redis (compartilhados entre processos).
    config(['cache.default' => 'redis']);
    Redis::flushdb();
    Cache::flush();
});

it('primeira request é MISS e vai ao MySQL; a segunda é HIT com zero consultas', function () {
    Event::factory()->count(3)->create(['status' => 'active']);

    $this->get('/events')->assertHeader('X-Cache', 'catalog=MISS');

    $this->get('/events')
        ->assertHeader('X-Cache', 'catalog=HIT')
        ->assertHeader('X-DB-Queries', '0');
});

it('catalog:forget esvazia o cache: a próxima visita volta a ser MISS', function () {
    $event = Event::factory()->create(['status' => 'active']);
    $this->get('/events');
    $this->get("/events/{$event->id}");
    $this->get('/events')->assertHeader('X-Cache', 'catalog=HIT');

    $this->artisan('catalog:forget')->assertSuccessful();

    $this->get('/events')->assertHeader('X-Cache', 'catalog=MISS');
    $this->get("/events/{$event->id}")->assertHeader('X-Cache', 'catalog=MISS');
    $this->get('/events')->assertHeader('X-Cache', 'catalog=HIT');
});

it('X-Cache-Bypass desliga o cache (linha de base do benchmark)', function () {
    Event::factory()->count(2)->create(['status' => 'active']);
    $this->get('/events');

    $response = $this->get('/events', ['X-Cache-Bypass' => '1'])->assertHeader('X-Cache', 'catalog=BYPASS');

    expect((int) $response->headers->get('X-DB-Queries'))->toBeGreaterThan(0);
});

it('alterar um evento invalida o cache do catálogo', function () {
    $event = Event::factory()->create(['status' => 'active', 'name' => 'Antigo']);
    $this->get('/events');

    $event->update(['name' => 'Novo']);

    $this->get('/events')
        ->assertHeader('X-Cache', 'catalog=MISS')
        ->assertInertia(fn ($page) => $page->where('events.0.name', 'Novo'));
});

it('depois do TTL "fresh" serve o valor antigo na hora (STALE) e recarrega em background', function () {
    $event = Event::factory()->create(['status' => 'active', 'name' => 'Antigo']);
    $this->get('/events');
    DB::table('events')->where('id', $event->id)->update(['name' => 'Novo']); // sem invalidar

    $this->travel(config('inventory.catalog.fresh_ttl') + 1)->seconds();

    $this->get('/events')
        ->assertHeader('X-Cache', 'catalog=STALE')
        ->assertInertia(fn ($page) => $page->where('events.0.name', 'Antigo'));

    // a recarga (defer) rodou ao fim da request anterior
    $this->get('/events')
        ->assertHeader('X-Cache', 'catalog=HIT')
        ->assertInertia(fn ($page) => $page->where('events.0.name', 'Novo'));
});

it('MySQL fora: continua servindo o último catálogo bom, marcado como degradado', function () {
    Event::factory()->create(['status' => 'active', 'name' => 'Show']);
    $this->get('/events');
    $this->travel(config('inventory.catalog.fresh_ttl') + 1)->seconds();

    // "derruba" o MySQL para o catálogo: toda consulta a events passa a falhar.
    // (DDL no SQLite é transacional: o RefreshDatabase desfaz ao fim do teste.)
    Schema::rename('events', 'events_offline');

    $this->get('/events')->assertOk(); // STALE + recarga falha em background
    $this->get('/events')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('events.0.name', 'Show')->where('degraded', true));
});

it('cache frio sob concorrência real: 20 processos, só 1 carga vai ao MySQL (lock anti-stampede)', function () {
    // folga para runners de CI lentos: nenhum processo deve desistir do lock por tempo
    config(['inventory.catalog.lock_wait' => 20]);
    Event::factory()->count(2)->create(['status' => 'active']);
    app(InventoryService::class)->stocks(Event::pluck('id')->all()); // estoque já aquecido
    Redis::del('test:catalog-loads');

    DB::listen(function ($q) {
        if (str_starts_with($q->sql, 'select * from "events"')) {
            Redis::incr('test:catalog-loads');
        }
    });

    ConcurrentBuyers::purgeAllRedisConnections(); // cada processo abre as suas conexões
    $pids = [];
    $startAt = microtime(true) + 0.3;
    for ($i = 0; $i < 20; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            while (microtime(true) < $startAt) {
                usleep(100);
            }
            app(CatalogService::class)->activeEvents();
            posix_kill(posix_getpid(), SIGKILL);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    expect((int) Redis::get('test:catalog-loads'))->toBe(1);
})->skip(fn () => ! function_exists('pcntl_fork'), 'requer pcntl');

it('contabiliza hits e misses para o painel', function () {
    Event::factory()->create(['status' => 'active']);

    $this->get('/events');
    $this->get('/events');
    $this->get('/events');

    expect(app(CacheMetrics::class)->snapshot(['catalog'])['catalog'])
        ->toMatchArray(['miss' => 1, 'hit' => 2]);
});
