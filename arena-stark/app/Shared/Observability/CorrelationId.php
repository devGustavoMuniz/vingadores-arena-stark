<?php

namespace App\Shared\Observability;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Id que acompanha uma operação do usuário por TODOS os serviços:
 * request HTTP -> logs do monólito -> header para o payment-service ->
 * mensagem no outbox/stream -> logs dos consumidores.
 * Com ele, um `grep <id>` nos logs reconstrói a jornada inteira.
 */
class CorrelationId
{
    public const HEADER = 'X-Correlation-Id';

    private ?string $id = null;

    public function get(): string
    {
        return $this->id ??= $this->set((string) Str::uuid());
    }

    public function set(string $id): string
    {
        $this->id = $id;
        Log::shareContext(['correlation_id' => $id]);

        return $id;
    }
}
