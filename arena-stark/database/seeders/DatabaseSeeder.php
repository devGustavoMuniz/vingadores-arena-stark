<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Idempotente: o entrypoint do container roda db:seed a cada subida.
        User::query()->firstOrNew(['email' => 'test@example.com'])
            ->forceFill([
                'name' => 'Test User',
                'password' => 'password',
                'email_verified_at' => now(),
            ])->save();

        $this->call(EventSeeder::class);
    }
}
