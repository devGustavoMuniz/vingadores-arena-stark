<?php

namespace App\Shared\Resilience;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Predis\Connection\ConnectionException;
use Throwable;

/**
 * Detecta "Redis fora" e marca que, quando ele voltar, o estoque precisa ser
 * reconciliado com o MySQL (vendas feitas em modo degradado não passaram pelo Redis).
 * A marca fica no cache em ARQUIVO — de propósito, não no Redis.
 */
class RedisHealth
{
    private const FLAG = 'inventory:redis_degraded_since';

    public static function isConnectionFailure(Throwable $e): bool
    {
        if ($e instanceof \RedisException || $e instanceof ConnectionException) {
            return true;
        }

        return (bool) preg_match('/connection refused|getaddrinfo|went away|timed out|connection lost|no route to host/i', $e->getMessage());
    }

    public function markDegraded(Throwable $e): void
    {
        if (! Cache::store('file')->has(self::FLAG)) {
            Cache::store('file')->forever(self::FLAG, now()->toIso8601String());
            Log::error('redis.unavailable_degraded_mode', ['error' => $e->getMessage()]);
        }
    }

    public function degradedSince(): ?string
    {
        return Cache::store('file')->get(self::FLAG);
    }

    public function clear(): void
    {
        Cache::store('file')->forget(self::FLAG);
    }

    public function isUp(): bool
    {
        try {
            return (bool) Redis::ping();
        } catch (Throwable) {
            return false;
        }
    }
}
