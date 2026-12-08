<?php

declare(strict_types=1);

namespace Payment;

/**
 * Log estruturado em JSON no stdout, sempre com correlation_id
 * (o mesmo id que nasceu na request do usuário no monólito).
 */
final class Logger
{
    /** @var resource|null */
    public static $stream = null;

    public static function log(string $level, string $message, array $context, ?string $correlationId): void
    {
        $line = json_encode([
            'ts' => gmdate('c'),
            'service' => 'payment-service',
            'level' => $level,
            'message' => $message,
            'correlation_id' => $correlationId,
            'context' => $context,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // php://stderr (e não STDERR): a constante não existe no servidor web embutido.
        self::$stream ??= fopen('php://stderr', 'w');
        fwrite(self::$stream, $line.PHP_EOL);
    }
}
