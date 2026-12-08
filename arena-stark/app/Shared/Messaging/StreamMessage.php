<?php

namespace App\Shared\Messaging;

/**
 * Mensagem lida de um Redis Stream (envelope publicado pelo OutboxRelay).
 */
final readonly class StreamMessage
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $streamId,
        public string $messageId,
        public string $type,
        public string $aggregateId,
        public array $payload,
        public ?string $correlationId,
        public string $occurredAt,
    ) {}

    /**
     * @param  array<string, string>  $fields
     */
    public static function fromFields(string $streamId, array $fields): self
    {
        return new self(
            streamId: $streamId,
            messageId: $fields['message_id'] ?? $streamId,
            type: $fields['type'] ?? 'unknown',
            aggregateId: $fields['aggregate_id'] ?? '',
            payload: json_decode($fields['payload'] ?? '{}', true) ?: [],
            correlationId: ($fields['correlation_id'] ?? '') ?: null,
            occurredAt: $fields['occurred_at'] ?? '',
        );
    }
}
