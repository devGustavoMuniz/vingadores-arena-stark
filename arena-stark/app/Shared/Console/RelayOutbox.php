<?php

namespace App\Shared\Console;

use App\Shared\Outbox\OutboxRelay;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class RelayOutbox extends Command
{
    protected $signature = 'outbox:relay {--loop : roda continuamente} {--sleep=250 : pausa em ms quando não há mensagens} {--error-sleep=2000 : pausa em ms depois de uma falha}';

    protected $description = 'Publica no Redis Streams as mensagens pendentes do outbox';

    private bool $running = true;

    public function handle(OutboxRelay $relay): int
    {
        $this->trap([SIGTERM, SIGINT], fn () => $this->running = false);

        do {
            try {
                $published = $relay->relayBatch();
            } catch (Throwable $e) {
                // MySQL fora: espera e tenta de novo, sem derrubar o worker.
                $this->error($e->getMessage());
                $published = 0;

                // Descarta a conexão. Se o MySQL cair no meio da transação, o rollback
                // também falha e o PDO fica marcado com "transação aberta": sem isto,
                // toda rodada seguinte morria em "There is already an active
                // transaction" e o relay ficava preso mesmo depois de o MySQL voltar.
                DB::purge();
                usleep((int) $this->option('error-sleep') * 1000);
            }

            if (! $this->option('loop')) {
                $this->info("Publicadas: {$published}");

                return self::SUCCESS;
            }

            if ($published === 0) {
                usleep((int) $this->option('sleep') * 1000);
            }
        } while ($this->running);

        return self::SUCCESS;
    }
}
