<?php

namespace App\Shared\Messaging;

use App\Shared\Observability\CorrelationId;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Consumidor de Redis Streams com consumer group:
 *  - XREADGROUP entrega cada mensagem a UM consumidor do grupo;
 *  - só damos XACK depois de processar com sucesso;
 *  - se o processo cair antes do XACK, a mensagem fica "pendente" e é relida
 *    na próxima subida (lendo a partir do id 0) -> pelo menos uma vez;
 *  - mensagem que falha MAX_ATTEMPTS vezes vai para a DLQ ({stream}:dlq).
 */
class StreamConsumer
{
    public const MAX_ATTEMPTS = 5;

    public function __construct(private readonly CorrelationId $correlationId) {}

    /**
     * Processa uma rodada: primeiro as pendentes deste consumidor, depois as novas.
     *
     * @return int mensagens processadas com sucesso
     */
    public function poll(MessageHandler $handler, string $consumer, int $blockMs = 0, int $count = 50): int
    {
        $this->ensureGroup($handler);

        $processed = $this->consume($handler, $consumer, '0', $count, 0);

        return $processed + $this->consume($handler, $consumer, '>', $count, $blockMs);
    }

    public function ensureGroup(MessageHandler $handler): void
    {
        try {
            Redis::xgroup('CREATE', $handler->stream(), $handler->group(), '0', true);
        } catch (Throwable $e) {
            if (! str_contains($e->getMessage(), 'BUSYGROUP')) {
                throw $e;
            }
        }
    }

    private function consume(MessageHandler $handler, string $consumer, string $from, int $count, int $blockMs): int
    {
        // BLOCK mínimo de 1ms (0 = bloquear para sempre). Ao reler pendentes (id "0")
        // o Redis ignora o BLOCK e responde na hora.
        $response = Redis::xreadgroup($handler->group(), $consumer, [$handler->stream() => $from], $count, max(1, $blockMs));

        if (! is_array($response) || $response === []) {
            return 0;
        }

        // A chave do array vem com o prefixo do Redis; só existe 1 stream na leitura.
        $entries = reset($response) ?: [];
        $processed = 0;

        foreach ($entries as $streamId => $fields) {
            if (! is_array($fields)) {
                continue; // pendente já removido do stream (trim): só confirma
            }

            $message = StreamMessage::fromFields((string) $streamId, $fields);

            if ($message->correlationId) {
                $this->correlationId->set($message->correlationId);
            }

            try {
                $handler->handle($message);
                Redis::xack($handler->stream(), $handler->group(), [$streamId]);
                Redis::hdel($this->attemptsKey($handler), $streamId);
                $processed++;
            } catch (Throwable $e) {
                $this->onFailure($handler, $message, $e);
            }
        }

        return $processed;
    }

    private function onFailure(MessageHandler $handler, StreamMessage $message, Throwable $e): void
    {
        $attempts = Redis::hincrby($this->attemptsKey($handler), $message->streamId, 1);

        Log::warning('stream.handler_failed', [
            'group' => $handler->group(),
            'message_id' => $message->messageId,
            'type' => $message->type,
            'attempt' => $attempts,
            'error' => $e->getMessage(),
        ]);

        if ($attempts >= self::MAX_ATTEMPTS) {
            Redis::xadd($handler->stream().':dlq', '*', [
                'group' => $handler->group(),
                'message_id' => $message->messageId,
                'type' => $message->type,
                'payload' => json_encode($message->payload),
                'error' => mb_substr($e->getMessage(), 0, 500),
            ]);
            Redis::xack($handler->stream(), $handler->group(), [$message->streamId]);
            Redis::hdel($this->attemptsKey($handler), $message->streamId);
            Log::error('stream.dead_lettered', ['group' => $handler->group(), 'message_id' => $message->messageId]);
        }
    }

    private function attemptsKey(MessageHandler $handler): string
    {
        return "consumer:{$handler->group()}:attempts";
    }
}
