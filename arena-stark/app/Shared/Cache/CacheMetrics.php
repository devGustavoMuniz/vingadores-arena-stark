<?php

namespace App\Shared\Cache;

use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Contadores de hit/miss no Redis (alimentam o painel de cache e o benchmark).
 * Métrica nunca pode derrubar a request: falhas são ignoradas.
 */
class CacheMetrics
{
    private const PREFIX = 'metrics:cache:';

    public function record(string $name, string $status): void
    {
        try {
            Redis::hincrby(self::PREFIX.$name, strtolower($status), 1);
        } catch (Throwable) {
            // Redis fora: seguimos sem métrica.
        }
    }

    /** @return array<string, array<string, int>> */
    public function snapshot(array $names): array
    {
        $result = [];
        foreach ($names as $name) {
            try {
                $result[$name] = array_map('intval', Redis::hgetall(self::PREFIX.$name) ?: []);
            } catch (Throwable) {
                $result[$name] = [];
            }
        }

        return $result;
    }

    public function reset(array $names): void
    {
        foreach ($names as $name) {
            Redis::del(self::PREFIX.$name);
        }
    }
}
