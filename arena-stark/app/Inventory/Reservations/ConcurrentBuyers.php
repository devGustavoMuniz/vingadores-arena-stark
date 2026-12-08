<?php

namespace App\Inventory\Reservations;

use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Simula N compradores disputando o mesmo evento NO MESMO INSTANTE, cada um em
 * um processo separado (pcntl_fork), todos batendo no Redis em paralelo.
 * Usado no teste de overselling e no comando `inventory:stress` (demo ao vivo).
 */
class ConcurrentBuyers
{
    public function __construct(private readonly RedisReservationStore $store) {}

    /**
     * Fecha TODAS as conexões Redis (default, cache...) antes de um fork: se um filho
     * herdar o socket do pai, as respostas de processos diferentes se misturam.
     */
    public static function purgeAllRedisConnections(): void
    {
        foreach (array_keys(config('database.redis')) as $name) {
            if (! in_array($name, ['client', 'options'], true)) {
                Redis::purge($name);
            }
        }
    }

    /**
     * @return array{reserved: int, sold_out: int, missing_stock: int, tokens: list<string>, duration_ms: float}
     */
    public function run(int $eventId, int $buyers, int $ttlSeconds = 60): array
    {
        if (! function_exists('pcntl_fork')) {
            throw new RuntimeException('Extensão pcntl indisponível.');
        }

        $resultsKey = 'stress:results:'.Str::random(8);

        // Cada filho precisa da PRÓPRIA conexão: compartilhar o socket do pai embaralha
        // as respostas. Fechamos a do pai antes do fork; cada processo abre a sua.
        self::purgeAllRedisConnections();

        $startAt = microtime(true) + 0.5; // "largada" sincronizada
        $pids = [];

        for ($i = 0; $i < $buyers; $i++) {
            $pid = pcntl_fork();

            if ($pid === -1) {
                throw new RuntimeException('Falha no fork.');
            }

            if ($pid === 0) {
                while (microtime(true) < $startAt) {
                    usleep(200);
                }
                $token = 'stress-'.Str::random(20);
                $result = $this->store->reserve($token, $eventId, 900000 + $i, now()->addSeconds($ttlSeconds));
                Redis::rpush($resultsKey, "{$result}:{$token}");
                // SIGKILL: sai sem rodar destrutores/shutdown handlers herdados do pai.
                posix_kill(posix_getpid(), SIGKILL);
            }

            $pids[] = $pid;
        }

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $duration = (microtime(true) - $startAt) * 1000;
        $rows = Redis::lrange($resultsKey, 0, -1);
        Redis::del($resultsKey);

        $counts = ['1' => 0, '0' => 0, '-1' => 0];
        $tokens = [];
        foreach ($rows as $row) {
            [$result, $token] = explode(':', $row, 2);
            $counts[$result] = ($counts[$result] ?? 0) + 1;
            if ($result === '1') {
                $tokens[] = $token;
            }
        }

        return [
            'reserved' => $counts['1'],
            'sold_out' => $counts['0'],
            'missing_stock' => $counts['-1'],
            'tokens' => $tokens,
            'duration_ms' => round($duration, 1),
        ];
    }
}
