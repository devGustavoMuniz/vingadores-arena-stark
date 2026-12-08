<?php

declare(strict_types=1);

use Payment\App;
use Payment\Database;

spl_autoload_register(static function (string $class): void {
    $file = __DIR__.'/../src/'.str_replace(['Payment\\', '\\'], ['', '/'], $class).'.php';
    if (is_file($file)) {
        require $file;
    }
});

$pdo = Database::connect(
    getenv('PAYMENT_DB_DSN') ?: 'sqlite:/tmp/payments.sqlite',
    getenv('PAYMENT_DB_USER') ?: null,
    getenv('PAYMENT_DB_PASSWORD') ?: null,
);

$headers = [];
foreach ($_SERVER as $name => $value) {
    if (str_starts_with($name, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = (string) $value;
    }
}

[$status, $payload, $responseHeaders] = (new App($pdo))->handle(
    $_SERVER['REQUEST_METHOD'] ?? 'GET',
    parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/',
    $headers,
    (string) file_get_contents('php://input'),
);

http_response_code($status);
header('Content-Type: application/json');
foreach ($responseHeaders as $name => $value) {
    header("{$name}: {$value}");
}
echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
