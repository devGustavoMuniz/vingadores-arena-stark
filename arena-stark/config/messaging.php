<?php

use App\Notifications\Handlers\OrderNotificationHandler;
use App\Orders\ReadModel\OrderHistory;
use App\Orders\Saga\RefundRequestedHandler;

return [
    // nome => handler. Cada um roda no seu container: `php artisan stream:consume <nome>`
    'consumers' => [
        'notifications' => OrderNotificationHandler::class,
        'order-history' => OrderHistory::class,
        'refunds' => RefundRequestedHandler::class,
    ],
];
