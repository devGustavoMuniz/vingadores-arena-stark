<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // id público do pedido e Idempotency-Key enviada ao payment-service
            $table->uuid('uuid')->nullable()->unique()->after('id');
            $table->string('payment_id', 36)->nullable()->after('reservation_token');
            $table->string('failure_reason', 50)->nullable()->after('payment_id');
            $table->timestamp('expires_at')->nullable()->after('failure_reason');
            // 1 pedido por reserva: um duplo clique / retry reaproveita o mesmo pedido
            $table->unique('reservation_token');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['reservation_token']);
            $table->dropUnique(['uuid']);
            $table->dropColumn(['uuid', 'payment_id', 'failure_reason', 'expires_at']);
        });
    }
};
