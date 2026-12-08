<?php

namespace App\Shared\Console;

use App\Shared\Messaging\StreamConsumer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ConsumeStream extends Command
{
    protected $signature = 'stream:consume {consumer : notifications | order-history | refunds}
                            {--once : processa o que houver e sai}
                            {--block=1000 : espera máxima (ms) por novas mensagens (menor que o read_timeout do Redis)}';

    protected $description = 'Consome um Redis Stream com consumer group (pelo menos uma vez + idempotência)';

    private bool $running = true;

    public function handle(StreamConsumer $consumer): int
    {
        $class = config('messaging.consumers.'.$this->argument('consumer'));

        if ($class === null) {
            $this->error('Consumidor desconhecido.');

            return self::FAILURE;
        }

        $handler = app($class);
        $name = gethostname() ?: 'local';
        $this->trap([SIGTERM, SIGINT], fn () => $this->running = false);

        do {
            try {
                $processed = $consumer->poll($handler, $name, $this->option('once') ? 0 : (int) $this->option('block'));
                if ($processed > 0) {
                    $this->line("[{$handler->group()}] processadas: {$processed}");
                }
            } catch (Throwable $e) {
                // Redis/MySQL fora: espera e tenta de novo (as mensagens continuam no stream).
                $this->error($e->getMessage());
                DB::purge();
                sleep(2);
            }
        } while (! $this->option('once') && $this->running);

        return self::SUCCESS;
    }
}
