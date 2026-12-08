<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Shared\Resilience\DatabaseHealth;
use App\Shared\Resilience\RedisHealth;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Throwable;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$user, $databaseDown] = $this->resolveUser($request);

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
                // Permissões calculadas no backend: o front só decide o que mostrar,
                // quem barra de verdade é o middleware can:view-painel.
                'can' => [
                    'painel' => (bool) $user?->can('view-painel'),
                ],
            ],
            // Aviso de modo degradado em TODAS as páginas da loja quando o MySQL está
            // fora ou o Redis caiu (e o estoque ainda não foi reconciliado). Não dá para
            // depender só do catálogo: com o cache em failover (Redis -> MySQL) ele
            // continua sendo servido normalmente e não se considera degradado.
            'infraDegraded' => fn () => $databaseDown || app(RedisHealth::class)->degradedSince() !== null,
            'flash' => fn () => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * O usuário logado vem do MySQL (a sessão só guarda o id). Com o MySQL fora,
     * tratamos a visita como anônima em vez de derrubar a página: o catálogo
     * continua sendo servido do cache (ADR-0009).
     *
     * @return array{0: ?User, 1: bool}
     */
    private function resolveUser(Request $request): array
    {
        try {
            return [$request->user(), false];
        } catch (Throwable $e) {
            if (! DatabaseHealth::isConnectionFailure($e)) {
                throw $e;
            }

            return [null, true];
        }
    }
}
