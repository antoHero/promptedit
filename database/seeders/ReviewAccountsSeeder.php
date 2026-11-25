<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class ReviewAccountsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $config = config('services.review_accounts');

        $this->account('Admin Reviewer', $config['admin_email'], $config['admin_password'], 'SEED_ADMIN_PASSWORD', admin: true);
        $this->account('Test User', $config['user_email'], $config['user_password'], 'SEED_USER_PASSWORD', admin: false);
    }

    private function account(string $name, string $email, ?string $password, string $variable, bool $admin): void
    {
        if (! is_string($password) || strlen($password) < 12) {
            throw new RuntimeException("Set {$variable} (at least 12 characters) before seeding.");
        }

        // forceFill: `is_admin` and `email_verified_at` are deliberately not mass-assignable.
        User::query()->firstOrNew(['email' => $email])->forceFill([
            'name' => $name,
            'password' => Hash::make($password),
            'email_verified_at' => now(), // verification mail can't be sent, so accounts start verified
            'is_admin' => $admin,
        ])->save();
    }
}
