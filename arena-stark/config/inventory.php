<?php

return [
    // Prazo para o comprador concluir o pagamento depois de reservar.
    'reservation_ttl' => (int) env('INVENTORY_RESERVATION_TTL', 600),

    'catalog' => [
        // Liga/desliga o cache do catálogo (usado no benchmark com/sem cache).
        'cache_enabled' => (bool) env('CATALOG_CACHE_ENABLED', true),
        // Stale-while-revalidate: até "fresh_ttl" segundos serve direto; depois
        // serve o valor antigo e recalcula em background. "max_age" é o TTL
        // rígido e também o "último valor bom" servido se o MySQL cair.
        'fresh_ttl' => (int) env('CATALOG_FRESH_TTL', 60),
        'max_age' => (int) env('CATALOG_MAX_AGE', 86400),
        // Espera máxima (s) pelo lock anti-stampede com o cache frio.
        'lock_wait' => (int) env('CATALOG_LOCK_WAIT', 5),
        // Permite o header X-Cache-Bypass: 1 (benchmark). Nunca em produção.
        'allow_bypass' => (bool) env('CATALOG_ALLOW_BYPASS', env('APP_ENV') !== 'production'),
    ],
];
