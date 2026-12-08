<?php

namespace App\Shared\Cache;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Cache-aside com stale-while-revalidate e proteção contra stampede.
 *
 *  - FRESH (idade < fresh): devolve do cache.                          -> HIT
 *  - STALE (idade >= fresh): devolve o valor antigo NA HORA e agenda a
 *    recarga para depois da resposta (defer), com lock não-bloqueante
 *    para só 1 processo recarregar.                                   -> STALE
 *  - Ausente: só 1 request (lock) vai ao banco; as concorrentes esperam
 *    e reaproveitam o valor recém-gravado (sem "manada" no MySQL).   -> MISS / HIT
 *  - Recarga falhou (MySQL fora): mantém servindo o último valor bom e
 *    marca "degraded" para a UI avisar.
 *
 * Cada entrada é guardada como ['data' => ..., 'fresh_until' => ts, 'degraded' => bool]
 * com TTL rígido = max_age.
 */
class SwrCache
{
    public function __construct(
        private readonly CacheStatus $status,
        private readonly CacheMetrics $metrics,
    ) {}

    public function remember(string $name, string $key, int $fresh, int $maxAge, Closure $loader): CacheResult
    {
        $entry = Cache::get($key);

        if ($this->isEntry($entry)) {
            if ($entry['fresh_until'] >= now()->getTimestamp()) {
                return $this->result($name, 'HIT', $entry);
            }

            $this->refreshLater($key, $fresh, $maxAge, $loader, $entry);

            return $this->result($name, 'STALE', $entry);
        }

        // Cache frio: lock para que só uma request consulte o banco.
        // Quem não conseguir o lock em lock_wait segundos desiste e cai no fallback
        // (responder é melhor que esperar para sempre).
        $wait = (int) config('inventory.catalog.lock_wait', 5);

        return Cache::lock("lock:{$key}", $wait + 5)->block($wait, function () use ($name, $key, $fresh, $maxAge, $loader) {
            $entry = Cache::get($key);

            if ($this->isEntry($entry)) {
                return $this->result($name, 'HIT', $entry); // outra request preencheu enquanto esperávamos
            }

            return $this->result($name, 'MISS', $this->put($key, $fresh, $maxAge, $loader()));
        });
    }

    public function forget(string $key): void
    {
        Cache::forget($key);
    }

    private function refreshLater(string $key, int $fresh, int $maxAge, Closure $loader, array $stale): void
    {
        defer(function () use ($key, $fresh, $maxAge, $loader, $stale) {
            $lock = Cache::lock("refresh:{$key}", 30);

            if (! $lock->get()) {
                return; // outro processo já está recarregando
            }

            try {
                $this->put($key, $fresh, $maxAge, $loader());
            } catch (Throwable $e) {
                Log::warning('cache.refresh_failed', ['key' => $key, 'error' => $e->getMessage()]);
                // Mantém o último valor bom, marcado como degradado.
                Cache::put($key, ['degraded' => true] + $stale, $maxAge);
            } finally {
                $lock->release();
            }
        }, "swr:{$key}");
    }

    private function put(string $key, int $fresh, int $maxAge, mixed $data): array
    {
        $entry = [
            'data' => $data,
            'fresh_until' => now()->getTimestamp() + $fresh,
            'degraded' => false,
        ];

        Cache::put($key, $entry, $maxAge);

        return $entry;
    }

    private function isEntry(mixed $entry): bool
    {
        return is_array($entry) && array_key_exists('fresh_until', $entry);
    }

    private function result(string $name, string $status, array $entry): CacheResult
    {
        $this->status->record($name, $status);
        $this->metrics->record($name, $status);

        return new CacheResult($entry['data'], $status, (bool) ($entry['degraded'] ?? false));
    }
}
