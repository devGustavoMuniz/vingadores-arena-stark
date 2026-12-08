<?php

use App\Http\Middleware\AssignCorrelationId;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PerformanceHeaders;
use App\Shared\Resilience\DatabaseHealth;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Comandos dos contextos (fora de app/Console, que é o padrão do Laravel)
    ->withCommands([
        __DIR__.'/../app/Inventory/Console',
        __DIR__.'/../app/Orders/Console',
        __DIR__.'/../app/Shared/Console',
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // Primeiro de todos: todo log da request já sai com correlation_id.
        $middleware->prepend(AssignCorrelationId::class);
        $middleware->api(append: [PerformanceHeaders::class]);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            PerformanceHeaders::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // MySQL fora: erro controlado em vez de tela 500. O catálogo continua no ar
        // (cache); o que depende do banco (compra, minhas compras, login) avisa e
        // devolve o usuário para a vitrine. Bug de SQL comum continua sendo 500.
        $exceptions->render(function (QueryException $e, Request $request) {
            if (! DatabaseHealth::isConnectionFailure($e)) {
                return null;
            }

            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['error' => 'database_unavailable'], 503);
            }

            $message = 'Estamos com instabilidade no banco de dados: compras e login estão '
                .'indisponíveis por alguns instantes. O catálogo continua no ar.';

            // Já está na vitrine (e nem ela abriu)? Responde 503 sem redirecionar em loop.
            if ($request->is('events')) {
                return response($message, 503);
            }

            return redirect('/events')->with('error', $message);
        });
    })->create();
