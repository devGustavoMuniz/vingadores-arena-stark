<?php

namespace Database\Seeders;

use App\Inventory\Models\Event;
use Illuminate\Database\Seeder;

/**
 * Catálogo maior para o benchmark (60 eventos ativos). Idempotente.
 *   docker compose exec app php artisan db:seed --class=BenchmarkSeeder
 */
class BenchmarkSeeder extends Seeder
{
    public function run(): void
    {
        $venues = ['Arena Stark, BH', 'Mineirão, BH', 'Allianz Parque, SP', 'Maracanã, RJ', 'Centro de Convenções, Lavras'];

        for ($i = 1; $i <= 60; $i++) {
            Event::firstOrCreate(['name' => "Evento de carga #{$i}"], [
                'description' => 'Evento gerado para o benchmark de cache do catálogo. '.str_repeat('Lorem ipsum dolor sit amet. ', 6),
                'venue' => $venues[$i % count($venues)],
                'starts_at' => now()->addDays(7 + $i),
                'total_tickets' => 1000,
                'available_tickets' => 1000,
                'price' => 50 + ($i % 10) * 25,
                'status' => 'active',
            ]);
        }
    }
}
