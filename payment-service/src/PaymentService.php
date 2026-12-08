<?php

declare(strict_types=1);

namespace Payment;

use PDO;
use PDOException;

/**
 * Regras do pagamento (simulado, como um gateway de cartão em modo teste):
 *  - cartão terminado em 0002 -> recusado ("cartão recusado")
 *  - cartão terminado em 9995 -> recusado ("saldo insuficiente")
 *  - qualquer outro           -> aprovado
 *
 * IDEMPOTÊNCIA: o cliente (Orders) manda um Idempotency-Key por pedido. Se a mesma
 * chave chegar de novo (retry depois de timeout, por exemplo), devolvemos o
 * MESMO resultado gravado, sem cobrar duas vezes.
 */
final class PaymentService
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * @param  array{order_id: string, amount_cents: int, card_number?: string}  $input
     * @return array{payment: array<string, mixed>, replayed: bool}
     */
    public function charge(string $idempotencyKey, array $input, ?string $correlationId): array
    {
        $existing = $this->findByKey($idempotencyKey);
        if ($existing !== null) {
            return ['payment' => $existing, 'replayed' => true];
        }

        $card = preg_replace('/\D/', '', (string) ($input['card_number'] ?? '4242424242424242'));
        [$status, $reason] = match (substr($card, -4)) {
            '0002' => ['declined', 'card_declined'],
            '9995' => ['declined', 'insufficient_funds'],
            default => ['approved', null],
        };

        $payment = [
            'id' => self::uuid(),
            'idempotency_key' => $idempotencyKey,
            'order_id' => (string) $input['order_id'],
            'amount_cents' => (int) $input['amount_cents'],
            'status' => $status,
            'reason' => $reason,
            'card_last4' => substr($card, -4),
            'correlation_id' => $correlationId,
            'created_at' => gmdate('c'),
            'refunded_at' => null,
        ];

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO payments (id, idempotency_key, order_id, amount_cents, status, reason, card_last4, correlation_id, created_at)
                 VALUES (:id, :idempotency_key, :order_id, :amount_cents, :status, :reason, :card_last4, :correlation_id, :created_at)'
            );
            $stmt->execute(array_diff_key($payment, ['refunded_at' => true]));
        } catch (PDOException $e) {
            // Duas requisições com a mesma chave ao mesmo tempo: a UNIQUE do banco
            // garante que só uma grava; a outra devolve o que foi gravado.
            $existing = $this->findByKey($idempotencyKey);
            if ($existing !== null) {
                return ['payment' => $existing, 'replayed' => true];
            }
            throw $e;
        }

        return ['payment' => $payment, 'replayed' => false];
    }

    /**
     * Estorno (compensação da SAGA). Idempotente: estornar de novo não muda nada.
     *
     * @return array<string, mixed>|null
     */
    public function refund(string $paymentId): ?array
    {
        $this->pdo->prepare(
            "UPDATE payments SET status = 'refunded', refunded_at = :now WHERE id = :id AND status = 'approved'"
        )->execute(['id' => $paymentId, 'now' => gmdate('c')]);

        return $this->find($paymentId);
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM payments WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch() ?: null;
    }

    /** @return array<string, mixed>|null */
    public function findByKey(string $key): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM payments WHERE idempotency_key = :key');
        $stmt->execute(['key' => $key]);

        return $stmt->fetch() ?: null;
    }

    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
