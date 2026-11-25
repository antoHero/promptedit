<?php

use App\Models\User;
use Database\Seeders\ReviewAccountsSeeder;
use Illuminate\Support\Facades\Hash;

function pfSeedConfig(array $overrides = []): void
{
    config(['services.review_accounts' => array_merge([
        'admin_email' => 'admin@example.com', 'admin_password' => 'admin-password-123',
        'user_email' => 'user@example.com', 'user_password' => 'user-password-1234',
    ], $overrides)]);
}

test('the seeder creates a verified admin and a verified ordinary user', function () {
    pfSeedConfig();

    $this->seed(ReviewAccountsSeeder::class);

    $admin = User::where('email', 'admin@example.com')->sole();
    $user = User::where('email', 'user@example.com')->sole();

    expect($admin->is_admin)->toBeTrue()
        ->and($user->is_admin)->toBeFalse()
        ->and($admin->email_verified_at)->not->toBeNull()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(Hash::check('admin-password-123', $admin->password))->toBeTrue()
        ->and(Hash::check('user-password-1234', $user->password))->toBeTrue();
});

test('running the seeder again resets passwords without creating duplicates', function () {
    pfSeedConfig();
    $this->seed(ReviewAccountsSeeder::class);

    pfSeedConfig(['admin_password' => 'a-different-password-1']);
    $this->seed(ReviewAccountsSeeder::class);

    expect(User::count())->toBe(2)
        ->and(Hash::check('a-different-password-1', User::where('email', 'admin@example.com')->sole()->password))->toBeTrue();
});

test('the seeder refuses a missing or short password', function (string $key, ?string $value) {
    pfSeedConfig([$key => $value]);

    $this->seed(ReviewAccountsSeeder::class);
})->throws(RuntimeException::class)->with([
    'no admin password' => ['admin_password', null],
    'short admin password' => ['admin_password', 'short'],
    'no user password' => ['user_password', null],
]);

test('the seeded accounts can sign in and only the admin can open the report', function () {
    pfSeedConfig();
    $this->seed(ReviewAccountsSeeder::class);

    $this->post('/login', ['email' => 'user@example.com', 'password' => 'user-password-1234']);
    $this->assertAuthenticated();
    $this->get('/generations')->assertOk();
    $this->get('/admin/report')->assertForbidden();

    $this->post('/logout');

    $this->post('/login', ['email' => 'admin@example.com', 'password' => 'admin-password-123']);
    $this->get('/admin/report')->assertOk();
});

test('sign-up is disabled', function () {
    $this->get('/register')->assertNotFound();
    $this->post('/register', ['name' => 'X', 'email' => 'x@example.com', 'password' => 'password-12345', 'password_confirmation' => 'password-12345'])
        ->assertNotFound();
});
