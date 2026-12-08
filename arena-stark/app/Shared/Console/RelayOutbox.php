<?php

namespace App\Shared\Console;

use App\Shared\Outbox\OutboxRelay;
use Illuminate\Console\Command;
use Throwable;

class RelayOutbox extends Command
{
    protected $signature = 'outbox:relay {--loop : roda continuamente} {--sleep=250 : pausa em ms quando não há mensagens}';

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
                sleep(2);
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
