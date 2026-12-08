<?php

namespace App\Shared\Outbox;

use App\Shared\Observability\CorrelationId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Grava um evento de domínio na tabela outbox_messages.
 * DEVE ser chamado dentro da mesma DB::transaction da mudança de estado.
 */
class Outbox
{
    public const ORDERS_STREAM = 'stream:orders';

    public function __construct(private readonly CorrelationId $correlationId) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(string $type, string $aggregateType, string $aggregateId, array $payload, string $stream = self::ORDERS_STREAM): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Outbox::record precisa rodar dentro de uma transação.');
        }

        $messageId = (string) Str::uuid();

        DB::table('outbox_messages')->insert([
            'message_id' => $messageId,
            'stream' => $stream,
            'type' => $type,
            'aggregate_type' => $aggregateType,
            'aggregate_id' => $aggregateId,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'correlation_id' => $this->correlationId->get(),
            'created_at' => now(),
        ]);

        return $messageId;
    }
}
