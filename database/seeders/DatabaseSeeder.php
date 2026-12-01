<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedAdmin();

        $this->call([
            CategorySeeder::class,
            ShowcaseSlotSeeder::class,
            AssistantFaqSeeder::class,
        ]);
    }

    /**
     * المدير الأول: بياناته من .env (ADMIN_SEED_PHONE / ADMIN_SEED_EMAIL / ADMIN_SEED_PASSWORD).
     * بلا كلمة سر تُولَّد كلمة عشوائية وتُطبع مرة واحدة، فلا توجد كلمة سر معروفة في الكود.
     */
    private function seedAdmin(): void
    {
        $credentials = config('security.seed_admin');
        $password = $credentials['password'] ?: null;
        if ($password === null) {
            $password = Str::password(16);
            $this->command?->warn("Admin password (generated, save it now): {$password}");
        }

        User::forceCreate([
            'first_name' => 'مدير',
            'last_name' => 'النظام',
            'phone' => $credentials['phone'],
            'email' => $credentials['email'],
            'password' => Hash::make($password),
            'role' => 'admin',
            'status' => 'active',
            'phone_verified_at' => now(),
        ]);
    }
}
