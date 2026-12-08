<?php

return [
    'payment' => [
        // Endereço interno (rede do Compose). O navegador nunca fala direto com ele:
        // de fora, o acesso é pelo API Gateway em /api/payments.
        'url' => env('PAYMENT_SERVICE_URL', 'http://payment:8080'),
        'connect_timeout' => (float) env('PAYMENT_CONNECT_TIMEOUT', 1),
        'timeout' => (float) env('PAYMENT_TIMEOUT', 2),
        'retries' => (int) env('PAYMENT_RETRIES', 2),
        'retry_base_ms' => (int) env('PAYMENT_RETRY_BASE_MS', 150),
        'breaker' => [
            'failures' => (int) env('PAYMENT_BREAKER_FAILURES', 3),
            'window' => (int) env('PAYMENT_BREAKER_WINDOW', 30),
            'open_seconds' => (int) env('PAYMENT_BREAKER_OPEN_SECONDS', 15),
        ],
    ],
];
