<?php

namespace App\Shared\Outbox;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Lê mensagens ainda não publicadas do outbox e publica no Redis Streams (XADD).
 *
 * Entrega "pelo menos uma vez": se o relay cair DEPOIS do XADD e ANTES de marcar
 * published_at, a mensagem será publicada de novo na próxima rodada. Por isso
 * todo consumidor é idempotente (deduplica pelo message_id).
 */
class OutboxRelay
{
    /** Tamanho aproximado máximo do stream (XADD MAXLEN ~). */
    private const STREAM_MAX_LEN = 100_000;

    /**
     * @return int mensagens publicadas
     */
    public function relayBatch(int $limit = 100): int
    {
        return DB::transaction(function () use ($limit) {
            $query = DB::table('outbox_messages')
                ->whereNull('published_at')
                ->orderBy('id')
                ->limit($limit);

            // Vários relays em paralelo não pegam a mesma linha (MySQL 8+).
            if (DB::getDriverName() === 'mysql') {
                $query->lock('for update skip locked');
            }

            $published = 0;

            foreach ($query->get() as $message) {
                try {
                    Redis::xadd($message->stream, '*', [
                        'message_id' => $message->message_id,
                        'type' => $message->type,
                        'aggregate_type' => $message->aggregate_type,
                        'aggregate_id' => $message->aggregate_id,
                        'payload' => $message->payload,
                        'correlation_id' => (string) $message->correlation_id,
                        'occurred_at' => (string) $message->created_at,
                    ], self::STREAM_MAX_LEN, true);

                    DB::table('outbox_messages')->where('id', $message->id)->update([
                        'published_at' => now(),
                        'attempts' => $message->attempts + 1,
                    ]);
                    $published++;

                    Log::info('outbox.published', [
                        'message_id' => $message->message_id,
                        'type' => $message->type,
                        'correlation_id' => $message->correlation_id,
                    ]);
                } catch (Throwable $e) {
                    // Broker fora: a mensagem fica no outbox e sai na próxima rodada.
                    DB::table('outbox_messages')->where('id', $message->id)->update([
                        'attempts' => $message->attempts + 1,
                        'last_error' => mb_substr($e->getMessage(), 0, 1000),
                    ]);
                    Log::warning('outbox.publish_failed', ['message_id' => $message->message_id, 'error' => $e->getMessage()]);

                    break; // mantém a ordem: não publica as seguintes antes desta
                }
            }

            return $published;
        });
    }

    public function pendingCount(): int
    {
        return DB::table('outbox_messages')->whereNull('published_at')->count();
    }
}
