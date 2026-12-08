<?php

declare(strict_types=1);

namespace Payment\Tests;

use Payment\App;
use Payment\Database;
use Payment\Logger;
use PDO;
use PHPUnit\Framework\TestCase;

final class AppTest extends TestCase
{
    private App $app;

    private PDO $pdo;

    private int $slept = 0;

    protected function setUp(): void
    {
        Logger::$stream = fopen('php://memory', 'w');
        $this->pdo = Database::connect('sqlite::memory:');
        Database::migrate($this->pdo);
        $this->app = new App($this->pdo, fn (int $s) => $this->slept += $s);
    }

    private function charge(string $key, array $body, array $headers = []): array
    {
        return $this->app->handle('POST', '/payments', ['idempotency-key' => $key] + $headers, json_encode($body));
    }

    public function test_aprova_pagamento_com_cartao_valido(): void
    {
        [$status, $payment] = $this->charge('order-1', ['order_id' => 'order-1', 'amount_cents' => 28000]);

        self::assertSame(201, $status);
        self::assertSame('approved', $payment['status']);
        self::assertSame(28000, $payment['amount_cents']);
    }

    public function test_recusa_cartao_terminado_em_0002(): void
    {
        [$status, $payment] = $this->charge('order-2', [
            'order_id' => 'order-2', 'amount_cents' => 1000, 'card_number' => '4000 0000 0000 0002',
        ]);

        self::assertSame(201, $status);
        self::assertSame('declined', $payment['status']);
        self::assertSame('card_declined', $payment['reason']);
    }

    public function test_mesma_idempotency_key_nao_cobra_duas_vezes(): void
    {
        [, $first] = $this->charge('order-3', ['order_id' => 'order-3', 'amount_cents' => 5000]);
        [$status, $second, $headers] = $this->charge('order-3', ['order_id' => 'order-3', 'amount_cents' => 5000]);

        self::assertSame(200, $status);
        self::assertSame($first['id'], $second['id']);
        self::assertSame('true', $headers['Idempotent-Replayed']);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn());
    }

    public function test_exige_idempotency_key(): void
    {
        [$status] = $this->app->handle('POST', '/payments', [], json_encode(['order_id' => 'x', 'amount_cents' => 1]));

        self::assertSame(400, $status);
    }

    public function test_valida_payload(): void
    {
        [$status] = $this->charge('k', ['order_id' => 'x', 'amount_cents' => 0]);

        self::assertSame(422, $status);
    }

    public function test_estorno_e_idempotente(): void
    {
        [, $payment] = $this->charge('order-4', ['order_id' => 'order-4', 'amount_cents' => 5000]);

        [$s1, $r1] = $this->app->handle('POST', "/payments/{$payment['id']}/refund", [], '');
        [$s2, $r2] = $this->app->handle('POST', "/payments/{$payment['id']}/refund", [], '');

        self::assertSame([200, 200], [$s1, $s2]);
        self::assertSame('refunded', $r1['status']);
        self::assertSame($r1['refunded_at'], $r2['refunded_at']);
    }

    public function test_modo_caos_error_responde_503_mas_health_continua_ok(): void
    {
        $this->app->handle('PUT', '/admin/chaos', [], json_encode(['mode' => 'error']));

        [$status] = $this->charge('order-5', ['order_id' => 'order-5', 'amount_cents' => 100]);
        [$health, $body] = $this->app->handle('GET', '/health', [], '');

        self::assertSame(503, $status);
        self::assertSame(200, $health);
        self::assertSame('error', $body['chaos_mode']);
    }

    public function test_modo_caos_slow_atrasa_a_resposta(): void
    {
        $this->app->handle('PUT', '/admin/chaos', [], json_encode(['mode' => 'slow']));

        $this->charge('order-6', ['order_id' => 'order-6', 'amount_cents' => 100]);

        self::assertSame(5, $this->slept);
    }

    public function test_propaga_correlation_id_e_aceita_prefixo_do_gateway(): void
    {
        [$status, , $headers] = $this->app->handle('GET', '/api/payments/health', ['x-correlation-id' => 'abc-123'], '');

        self::assertSame(200, $status);
        self::assertSame('abc-123', $headers['X-Correlation-Id']);
    }
}
