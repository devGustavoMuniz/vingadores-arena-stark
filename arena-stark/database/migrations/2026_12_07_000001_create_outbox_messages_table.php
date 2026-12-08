<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Transactional Outbox: o evento é gravado NA MESMA transação que muda o
        // pedido; um relay separado publica no broker depois. Assim nunca existe
        // "pedido salvo sem evento" nem "evento publicado de pedido que deu rollback".
        Schema::create('outbox_messages', function (Blueprint $table) {
            $table->id();
            $table->uuid('message_id')->unique();
            $table->string('stream', 100);
            $table->string('type', 100);
            $table->string('aggregate_type', 50);
            $table->string('aggregate_id', 64);
            $table->json('payload');
            $table->string('correlation_id', 64)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('published_at')->nullable();

            $table->index(['published_at', 'id']);
        });

        // Idempotência dos consumidores: (consumidor, mensagem) só é processado 1 vez.
        Schema::create('processed_messages', function (Blueprint $table) {
            $table->id();
            $table->string('consumer', 100);
            $table->uuid('message_id');
            $table->timestamp('processed_at')->useCurrent();

            $table->unique(['consumer', 'message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_messages');
        Schema::dropIfExists('outbox_messages');
    }
};
