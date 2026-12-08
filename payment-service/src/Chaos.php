<?php

declare(strict_types=1);

namespace Payment;

use PDO;

/**
 * Modos de falha para a demo e o teste do caos (trocáveis em tempo real):
 *  - normal : responde normalmente
 *  - slow   : demora 5s (estoura o timeout do cliente -> retry -> circuit breaker)
 *  - error  : responde 503 (falha técnica)
 */
final class Chaos
{
    public const MODES = ['normal', 'slow', 'error'];

    public function __construct(private readonly PDO $pdo) {}

    public function mode(): string
    {
        $stmt = $this->pdo->query("SELECT value FROM settings WHERE name = 'chaos_mode'");
        $value = $stmt ? $stmt->fetchColumn() : false;

        return is_string($value) ? $value : 'normal';
    }

    public function set(string $mode): void
    {
        $this->pdo->prepare("DELETE FROM settings WHERE name = 'chaos_mode'")->execute();
        $this->pdo->prepare("INSERT INTO settings (name, value) VALUES ('chaos_mode', :mode)")->execute(['mode' => $mode]);
    }
}
