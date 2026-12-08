<?php

namespace App\Shared\Messaging;

interface MessageHandler
{
    /** Nome do consumer group (cada grupo recebe TODAS as mensagens do stream). */
    public function group(): string;

    public function stream(): string;

    /** Deve ser idempotente: a mesma mensagem pode chegar mais de uma vez. */
    public function handle(StreamMessage $message): void;
}
