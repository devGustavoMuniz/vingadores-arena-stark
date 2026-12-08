<?php

declare(strict_types=1);

namespace Payment;

use PDO;
use Throwable;

/**
 * Roteador HTTP mínimo (sem framework, de propósito: o serviço é pequeno e
 * sobe em milissegundos). Contrato completo em openapi.yaml.
 */
final class App
{
    private PaymentService $payments;

    private Chaos $chaos;

    /** @var callable(int): void */
    private $sleeper;

    public function __construct(PDO $pdo, ?callable $sleeper = null)
    {
        $this->payments = new PaymentService($pdo);
        $this->chaos = new Chaos($pdo);
        $this->sleeper = $sleeper ?? static fn (int $s) => sleep($s);
    }

    /**
     * @param  array<string, string>  $headers  nomes em minúsculas
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    public function handle(string $method, string $path, array $headers, string $body): array
    {
        $correlationId = $headers['x-correlation-id'] ?? PaymentService::uuid();
        $responseHeaders = ['X-Correlation-Id' => $correlationId];
        $path = '/'.trim(preg_replace('#^/api/payments#', '', $path) ?? $path, '/');

        try {
            [$status, $payload, $extra] = $this->route($method, $path, $headers, $body, $correlationId);
        } catch (Throwable $e) {
            Logger::log('error', 'payment.unhandled', ['error' => $e->getMessage()], $correlationId);
            [$status, $payload, $extra] = [500, ['error' => 'internal_error'], []];
        }

        Logger::log('info', 'http.request', ['method' => $method, 'path' => $path, 'status' => $status], $correlationId);

        return [$status, $payload, $responseHeaders + $extra];
    }

    /**
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    private function route(string $method, string $path, array $headers, string $body, string $correlationId): array
    {
        if ($method === 'GET' && $path === '/health') {
            return [200, ['status' => 'ok', 'chaos_mode' => $this->chaos->mode()], []];
        }

        if ($method === 'PUT' && $path === '/admin/chaos') {
            $mode = (string) (json_decode($body, true)['mode'] ?? '');
            if (! in_array($mode, Chaos::MODES, true)) {
                return [422, ['error' => 'invalid_mode', 'allowed' => Chaos::MODES], []];
            }
            $this->chaos->set($mode);
            Logger::log('warning', 'payment.chaos_mode_changed', ['mode' => $mode], $correlationId);

            return [200, ['chaos_mode' => $mode], []];
        }

        // As rotas de negócio respeitam o modo de caos.
        $mode = $this->chaos->mode();
        if ($mode === 'error') {
            return [503, ['error' => 'service_unavailable'], ['Retry-After' => '5']];
        }
        if ($mode === 'slow') {
            ($this->sleeper)(5);
        }

        if ($method === 'POST' && $path === '/payments') {
            return $this->charge($headers, $body, $correlationId);
        }

        if ($method === 'POST' && preg_match('#^/payments/([\w-]+)/refund$#', $path, $m)) {
            $payment = $this->payments->refund($m[1]);
            Logger::log('info', 'payment.refunded', ['payment_id' => $m[1]], $correlationId);

            return $payment ? [200, $payment, []] : [404, ['error' => 'not_found'], []];
        }

        if ($method === 'GET' && preg_match('#^/payments/([\w-]+)$#', $path, $m)) {
            $payment = $this->payments->find($m[1]);

            return $payment ? [200, $payment, []] : [404, ['error' => 'not_found'], []];
        }

        return [404, ['error' => 'route_not_found'], []];
    }

    /**
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    private function charge(array $headers, string $body, string $correlationId): array
    {
        $key = $headers['idempotency-key'] ?? '';
        $input = json_decode($body, true);

        if ($key === '') {
            return [400, ['error' => 'idempotency_key_required'], []];
        }
        if (! is_array($input) || empty($input['order_id']) || ! isset($input['amount_cents']) || (int) $input['amount_cents'] <= 0) {
            return [422, ['error' => 'invalid_payload'], []];
        }

        $result = $this->payments->charge($key, $input, $correlationId);
        $payment = $result['payment'];

        Logger::log('info', 'payment.'.$payment['status'], [
            'payment_id' => $payment['id'],
            'order_id' => $payment['order_id'],
            'replayed' => $result['replayed'],
        ], $correlationId);

        return [
            $result['replayed'] ? 200 : 201,
            $payment,
            $result['replayed'] ? ['Idempotent-Replayed' => 'true'] : [],
        ];
    }
}
