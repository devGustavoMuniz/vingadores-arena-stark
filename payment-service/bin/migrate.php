<?php

declare(strict_types=1);

// Cria o schema no banco próprio do serviço (roda na subida do container).
require __DIR__.'/../src/Database.php';

$attempts = 0;
while (true) {
    try {
        $pdo = Payment\Database::connect(
            getenv('PAYMENT_DB_DSN') ?: 'sqlite:/tmp/payments.sqlite',
            getenv('PAYMENT_DB_USER') ?: null,
            getenv('PAYMENT_DB_PASSWORD') ?: null,
        );
        Payment\Database::migrate($pdo);
        fwrite(STDERR, "payment-service: schema ok\n");
        break;
    } catch (Throwable $e) {
        if (++$attempts > 30) {
            throw $e;
        }
        fwrite(STDERR, "payment-service: aguardando banco ({$e->getMessage()})\n");
        sleep(2);
    }
}
