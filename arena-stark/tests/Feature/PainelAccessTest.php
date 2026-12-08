<?php

use App\Inventory\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

/**
 * Perfis: o cliente compra, mas não vê nem usa o painel operacional (que tem os
 * botões de caos). O link some do header E a rota barra — esconder o link sem
 * barrar a rota não protegeria nada.
 */
it('nega o painel e os botões de caos ao perfil cliente', function () {
    Http::fake();
    $customer = User::factory()->create();

    expect($customer->role)->toBe(User::ROLE_CUSTOMER);

    $this->actingAs($customer)->get('/painel')->assertForbidden();
    $this->actingAs($customer)->post('/painel/chaos', ['mode' => 'error'])->assertForbidden();
    $this->actingAs($customer)->post('/painel/reset')->assertForbidden();

    // o modo de caos nunca chegou ao payment-service
    Http::assertNothingSent();
});

it('libera o painel ao perfil admin', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/painel')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('painel'));
});

it('mostra o link do painel no header só para admin', function (string $state, bool $canSee) {
    Event::factory()->create(['status' => 'active']);
    $user = $state === 'admin' ? User::factory()->admin()->create() : User::factory()->create();

    $this->actingAs($user)->get('/events')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.can.painel', $canSee));
})->with([
    'admin' => ['admin', true],
    'cliente' => ['customer', false],
]);

it('não deixa o cadastro escolher o próprio perfil', function () {
    $this->post(route('register.store'), [
        'name' => 'Espertinho',
        'email' => 'espertinho@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'role' => User::ROLE_ADMIN,
    ]);

    $user = User::query()->where('email', 'espertinho@example.com')->firstOrFail();

    expect($user->role)->toBe(User::ROLE_CUSTOMER)
        ->and($user->can('view-painel'))->toBeFalse();
});

it('cria o cliente de demonstração sem acesso ao painel', function () {
    $this->seed();

    expect(User::query()->where('email', 'cliente@example.com')->value('role'))->toBe(User::ROLE_CUSTOMER)
        ->and(User::query()->where('email', 'test@example.com')->value('role'))->toBe(User::ROLE_ADMIN);
});
