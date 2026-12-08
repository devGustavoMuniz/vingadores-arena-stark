<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reservas do MODO DEGRADADO (Redis fora): mesmo ciclo de vida das reservas
        // do Redis, mas com SELECT ... FOR UPDATE no evento em vez de Lua.
        Schema::create('inventory_db_reservations', function (Blueprint $table) {
            $table->id();
            $table->string('token', 64)->unique();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('status', ['held', 'claimed'])->default('held');
            $table->dateTime('expires_at');
            $table->timestamps();

            $table->index(['event_id', 'status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_db_reservations');
    }
};
