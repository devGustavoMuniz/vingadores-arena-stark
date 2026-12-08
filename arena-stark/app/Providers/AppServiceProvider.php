<?php

namespace App\Providers;

use App\Inventory\Reservations\RedisReservationStore;
use App\Inventory\Services\InventoryService;
use App\Models\User;
use App\Orders\Payments\HttpPaymentGateway;
use App\Orders\Payments\PaymentGateway;
use App\Shared\Cache\CacheStatus;
use App\Shared\Observability\CorrelationId;
use App\Shared\Resilience\CircuitBreaker;
use Carbon\CarbonImmutable;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     * Binds the modular context services as singletons in the DI container.
     */
    public function register(): void
    {
        // Estado por request (header X-Cache, correlation-id); "scoped" é reiniciado a cada request/job.
        $this->app->scoped(CacheStatus::class);
        $this->app->scoped(CorrelationId::class);

        $this->app->singleton(RedisReservationStore::class);
        $this->app->singleton(InventoryService::class);

        // Orders -> payment-service: HTTP com timeout + retry + circuit breaker (estado no Redis)
        $this->app->bind(PaymentGateway::class, function ($app) {
            $breaker = config('services_internal.payment.breaker');

            return new HttpPaymentGateway(
                new CircuitBreaker('payment', $breaker['failures'], $breaker['window'], $breaker['open_seconds']),
                $app->make(CorrelationId::class),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // Painel operacional: só perfil admin. O mesmo Gate protege as rotas
        // (middleware can:view-painel) e decide se o link aparece no header.
        Gate::define('view-painel', fn (User $user): bool => $user->isAdmin());

        // Sessão no store "failover" do cache: Redis normalmente (rápido) e MySQL
        // se o Redis cair (login continua funcionando). Ver ADR-0009.
        Session::extend('failover', fn ($app) => new CacheBasedSessionHandler(
            clone $app['cache']->store('failover'),
            (int) $app['config']['session.lifetime'],
        ));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
