<?php

namespace App\Shared\Resilience;

use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Circuit breaker com estado no Redis (compartilhado por todos os workers PHP-FPM:
 * se um processo descobre que o payment caiu, todos param de insistir).
 *
 *   FECHADO  --(N falhas em janela de W s)-->  ABERTO
 *   ABERTO   --(após T s)-->                   MEIO-ABERTO (deixa passar 1 chamada de teste)
 *   MEIO-ABERTO --sucesso--> FECHADO   |   --falha--> ABERTO de novo
 *
 * Com o circuito aberto, a chamada falha NA HORA (sem esperar timeout), o que
 * protege o usuário (resposta rápida) e o serviço caído (não recebe mais carga).
 */
class CircuitBreaker
{
    public function __construct(
        private readonly string $name,
        private readonly int $failureThreshold = 3,
        private readonly int $windowSeconds = 30,
        private readonly int $openSeconds = 15,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @param  Closure(Throwable): bool|null  $countsAsFailure  decide se a exceção é falha técnica (padrão: todas)
     * @return T
     */
    public function call(Closure $operation, ?Closure $countsAsFailure = null): mixed
    {
        $this->guard();

        try {
            $result = $operation();
        } catch (Throwable $e) {
            if ($countsAsFailure === null || $countsAsFailure($e)) {
                $this->recordFailure($e);
            }
            throw $e;
        }

        $this->recordSuccess();

        return $result;
    }

    public function state(): string
    {
        try {
            $openedUntil = (int) Redis::get($this->key('open_until'));
        } catch (Throwable) {
            return 'unknown';
        }

        if ($openedUntil === 0) {
            return 'closed';
        }

        return $openedUntil > now()->getTimestamp() ? 'open' : 'half_open';
    }

    public function reset(): void
    {
        Redis::del($this->key('open_until'), $this->key('failures'), $this->key('trial'));
    }

    private function guard(): void
    {
        try {
            $openUntil = (int) Redis::get($this->key('open_until'));

            if ($openUntil === 0) {
                return; // fechado
            }

            $now = now()->getTimestamp();
            if ($openUntil > $now) {
                throw new CircuitOpenException($this->name, $openUntil - $now);
            }

            // Meio-aberto: só UMA chamada de teste por vez (SET NX com TTL curto).
            if (! Redis::set($this->key('trial'), '1', 'EX', 10, 'NX')) {
                throw new CircuitOpenException($this->name, 1);
            }
        } catch (CircuitOpenException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Redis fora: o breaker "falha aberto" (deixa a chamada seguir) em vez de
            // bloquear tudo; timeouts e retries continuam protegendo.
            Log::warning('circuit_breaker.state_unavailable', ['circuit' => $this->name, 'error' => $e->getMessage()]);
        }
    }

    private function recordFailure(Throwable $e): void
    {
        try {
            $failures = Redis::incr($this->key('failures'));
            if ($failures === 1) {
                Redis::expire($this->key('failures'), $this->windowSeconds);
            }

            $wasHalfOpen = $this->state() === 'half_open';

            if ($wasHalfOpen || $failures >= $this->failureThreshold) {
                Redis::set($this->key('open_until'), now()->getTimestamp() + $this->openSeconds);
                Redis::del($this->key('failures'), $this->key('trial'));
                Log::warning('circuit_breaker.opened', [
                    'circuit' => $this->name,
                    'failures' => $failures,
                    'open_for_seconds' => $this->openSeconds,
                    'error' => $e->getMessage(),
                ]);
            }
        } catch (Throwable) {
            // sem Redis não há estado para registrar
        }
    }

    private function recordSuccess(): void
    {
        try {
            if (Redis::get($this->key('open_until')) !== null) {
                Log::info('circuit_breaker.closed', ['circuit' => $this->name]);
            }
            Redis::del($this->key('open_until'), $this->key('failures'), $this->key('trial'));
        } catch (Throwable) {
        }
    }

    private function key(string $suffix): string
    {
        return "circuit:{$this->name}:{$suffix}";
    }
}
