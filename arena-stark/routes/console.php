<?php

use Illuminate\Support\Facades\Schedule;

// Reaper de reservas expiradas (container "scheduler" roda `schedule:work`).
Schedule::command('inventory:release-expired')
    ->everyTenSeconds()
    ->withoutOverlapping();

// Fecha pedidos que ficaram pendentes (pagamento fora) depois que a reserva venceu.
Schedule::command('orders:expire-pending')
    ->everyMinute()
    ->withoutOverlapping();

// Redis voltou depois de cair? Reconcilia o estoque com o MySQL.
Schedule::command('inventory:recover')
    ->everyTenSeconds()
    ->withoutOverlapping();
