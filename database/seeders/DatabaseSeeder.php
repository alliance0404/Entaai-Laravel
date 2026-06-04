<?php

namespace Database\Seeders;

use App\Models\Device;
use App\Models\DeviceProduct;
use App\Models\Plan;
use App\Models\TokenBalance;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $superAdminEmails = collect(preg_split('/[;,]/', (string) env('SUPER_ADMIN_EMAILS', '')))
            ->map(fn ($item) => strtolower(trim((string) $item)))
            ->filter();
        $superAdminPassword = (string) env('SUPER_ADMIN_PASSWORD', '');
        $superAdminName = (string) env('SUPER_ADMIN_NAME', 'Super Admin');

        foreach ($superAdminEmails as $email) {
            $user = User::where('email', $email)->first();
            if ($user) {
                if (!$user->isSuperAdmin()) {
                    $user->role = User::ROLE_SUPER_ADMIN;
                    $user->save();
                }
            } elseif ($superAdminPassword !== '') {
                $user = User::create([
                    'name' => $superAdminName,
                    'email' => $email,
                    'password' => Hash::make($superAdminPassword),
                    'role' => User::ROLE_SUPER_ADMIN,
                ]);
            }

            if ($user) {
                if (!$user->devices()->exists()) {
                    Device::create([
                        'user_id' => $user->id,
                        'name' => 'Default Device',
                        'platform' => 'web',
                        'device_identifier' => null,
                        'last_seen_at' => now(),
                    ]);
                }

                TokenBalance::firstOrCreate(
                    ['user_id' => $user->id],
                    [
                        'text_tokens' => (int) config('billing.default_text_tokens'),
                        'audio_tokens' => (int) config('billing.default_audio_tokens'),
                    ]
                );
            }
        }

        $admin = User::updateOrCreate(
            ['email' => 'admin@entaai.net'],
            [
                'name' => 'Super Admin',
                'password' => Hash::make('password123'),
                'role' => User::ROLE_SUPER_ADMIN,
            ]
        );

        if (!$admin->devices()->exists()) {
            Device::create([
                'user_id' => $admin->id,
                'name' => 'Default Device',
                'platform' => 'web',
                'device_identifier' => null,
                'last_seen_at' => now(),
            ]);
        }

        TokenBalance::firstOrCreate(
            ['user_id' => $admin->id],
            [
                'text_tokens' => (int) config('billing.default_text_tokens'),
                'audio_tokens' => (int) config('billing.default_audio_tokens'),
            ]
        );

        User::updateOrCreate(
            ['email' => 'demo@example.com'],
            [
                'name' => 'Demo User',
                'password' => Hash::make('password123'),
                'role' => User::ROLE_USER,
            ]
        );

        Plan::updateOrCreate(
            ['name' => 'Starter'],
            [
                'description' => 'Starter plan for testing.',
                'price' => 0,
                'text_tokens' => 2000,
                'audio_tokens' => 1000,
                'features' => ['Basic agent access', 'Community support'],
                'is_active' => true,
                'is_free' => true,
                'is_default' => true,
            ]
        );

        Plan::updateOrCreate(
            ['name' => 'Pro'],
            [
                'description' => 'Higher limits for production use.',
                'price' => 49,
                'text_tokens' => 50000,
                'audio_tokens' => 20000,
                'features' => ['Priority support', 'Advanced workflows'],
                'is_active' => true,
                'is_free' => false,
                'is_default' => false,
            ]
        );

        DeviceProduct::updateOrCreate(
            ['name' => 'Desk Assistant Hub'],
            [
                'description' => 'Dedicated device for front desk agents.',
                'price' => 299,
                'image_url' => 'https://via.placeholder.com/320x220?text=Desk+Assistant',
                'stock' => 12,
            ]
        );

        DeviceProduct::updateOrCreate(
            ['name' => 'Lobby Kiosk'],
            [
                'description' => 'Self-service kiosk for guest inquiries.',
                'price' => 499,
                'image_url' => 'https://via.placeholder.com/320x220?text=Lobby+Kiosk',
                'stock' => 6,
            ]
        );
    }
}
