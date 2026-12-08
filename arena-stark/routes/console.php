<?php

use Illuminate\Support\Facades\Schedule;

/*
 * Mutex das tarefas agendadas no MySQL (store "database"), não no Redis.
 * Motivo: com o mutex no Redis, derrubar o Redis no meio de uma execução deixava
 * o mutex preso e a tarefa era pulada em silêncio por 24h (validade padrão do
 * withoutOverlapping). Foi assim que o reaper e o inventory:recover pararam
 * depois de um teste do caos — justamente as tarefas que consertam o Redis.
 * Além disso, o reaper precisa rodar DURANTE a queda do Redis (reservas do
 * fallback no MySQL também expiram).
 */
Schedule::useCache('database');

// Reaper de reservas expiradas (container "scheduler" roda `schedule:work`).
// withoutOverlapping(1): as tarefas levam milissegundos; se o processo morrer
// segurando o mutex, ele expira em 1 minuto em vez de 24h.
Schedule::command('inventory:release-expired')
    ->everyTenSeconds()
    ->withoutOverlapping(1);

// Fecha pedidos que ficaram pendentes (pagamento fora) depois que a reserva venceu.
Schedule::command('orders:expire-pending')
    ->everyMinute()
    ->withoutOverlapping(1);

// Redis voltou depois de cair? Reconcilia o estoque com o MySQL.
Schedule::command('inventory:recover')
    ->everyTenSeconds()
    ->withoutOverlapping(1);
