<?php

use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Regressão: com o mutex no Redis e validade padrão de 24h, uma queda do Redis
 * no meio de uma execução deixou o reaper e o inventory:recover parados por
 * quase um dia (schedule:list mostrava "Has Mutex").
 */
function scheduledEvent(string $command): Event
{
    return collect(app(Schedule::class)->events())
        ->first(fn (Event $event) => str_contains($event->command, $command));
}

it('guarda o mutex das tarefas no MySQL e com validade de 1 minuto', function (string $command) {
    $event = scheduledEvent($command);

    expect($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(1)
        ->and($event->mutex)->toBeInstanceOf(CacheEventMutex::class)
        ->and($event->mutex->store)->toBe('database');
})->with(['inventory:release-expired', 'inventory:recover', 'orders:expire-pending']);

it('um mutex preso (processo morto) libera a tarefa depois de 1 minuto', function () {
    $event = scheduledEvent('inventory:recover');

    // simula o processo que morreu segurando o mutex
    expect($event->mutex->create($event))->toBeTrue();
    expect($event->filtersPass(app()))->toBeFalse(); // pulada: ainda "rodando"

    $this->travel(61)->seconds();

    expect($event->filtersPass(app()))->toBeTrue(); // volta a rodar sozinha
});
