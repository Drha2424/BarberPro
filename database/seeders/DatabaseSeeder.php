<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed idempoten. Akun yang email-nya sudah ada tidak diubah dan tidak digandakan.
     */
    public function run(): void
    {
        User::unguarded(function () {
            User::query()->firstOrCreate(
                ['email' => 'test@example.com'],
                [
                    'name' => 'Test User',
                    'phone' => '081234567890',
                    'password' => 'password',
                    'role' => 'customer',
                ]
            );

            User::query()->firstOrCreate(
                ['email' => 'admin@barberpro.test'],
                [
                    'name' => 'Admin Bisma',
                    'phone' => '081298765432',
                    'password' => 'password',
                    'role' => 'admin',
                ]
            );
        });
    }
}
