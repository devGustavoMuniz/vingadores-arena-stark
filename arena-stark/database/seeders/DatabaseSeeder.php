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
        // Dois perfis: admin (operação, vê o painel) e cliente (só compra).
        $accounts = [
            ['test@example.com', 'Test User', User::ROLE_ADMIN],
            ['cliente@example.com', 'Cliente Teste', User::ROLE_CUSTOMER],
        ];

        foreach ($accounts as [$email, $name, $role]) {
            User::query()->firstOrNew(['email' => $email])
                ->forceFill([
                    'name' => $name,
                    'role' => $role,
                    'password' => 'password',
                    'email_verified_at' => now(),
                ])->save();
        }

        $this->call(EventSeeder::class);
    }
}
