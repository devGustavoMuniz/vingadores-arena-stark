<?php

declare(strict_types=1);

namespace Payment;

use PDO;

final class Database
{
    public static function connect(string $dsn, ?string $user = null, ?string $password = null): PDO
    {
        $pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 2,
        ]);

        return $pdo;
    }

    public static function migrate(PDO $pdo): void
    {
        $pdo->exec((string) file_get_contents(__DIR__.'/../database/schema.sql'));
    }
}
