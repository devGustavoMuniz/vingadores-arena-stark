<?php

namespace App\Http\Middleware;

use App\Shared\Cache\CacheStatus;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Expõe no response o que o cache fez e quantas consultas foram ao MySQL:
 *   X-Cache: catalog=HIT
 *   Server-Timing: db;desc="2 queries";dur=1.3, app;dur=12.4
 * Aparece no DevTools (aba Network > Timing) e é usado pelo benchmark k6.
 */
class PerformanceHeaders
{
    public function __construct(private readonly CacheStatus $status) {}

    public function handle(Request $request, Closure $next): Response
    {
        $start = microtime(true);
        $queries = 0;
        $dbTime = 0.0;

        DB::listen(function ($query) use (&$queries, &$dbTime) {
            $queries++;
            $dbTime += $query->time;
        });

        $response = $next($request);

        $cache = collect($this->status->all())
            ->map(fn (string $status, string $name) => "{$name}={$status}")
            ->implode(', ');

        if ($cache !== '') {
            $response->headers->set('X-Cache', $cache);
        }

        $response->headers->set('X-DB-Queries', (string) $queries);
        $response->headers->set('Server-Timing', sprintf(
            'db;desc="%d queries";dur=%.1f, app;dur=%.1f',
            $queries,
            $dbTime,
            (microtime(true) - $start) * 1000,
        ));

        return $response;
    }
}
