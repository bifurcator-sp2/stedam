<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

// Контроллер логинит через web-сессию, поэтому запрос должен быть
// stateful для Sanctum — иначе StartSession не подключится.
beforeEach(function () {
    config([
        'sanctum.stateful' => ['localhost'],
        // В обычных тестах мастер-код выключен; конкретные тесты включают его.
        'registration.wildcard' => null,
    ]);
    $this->withHeader('Referer', 'http://localhost');
});

// ---------------------------------------------------------------------
// Запрос кода
// ---------------------------------------------------------------------

it('sends a code for an existing email without creating a user', function () {
    Notification::fake();

    $this->postJson('/api/auth/request-code', ['email' => 'new@example.com'])
        ->assertOk();

    expect(User::where('email', 'new@example.com')->exists())->toBeFalse();
    expect(Cache::get('login_code_new@example.com'))->toBeString()->toHaveLength(6);
    Notification::assertCount(1);
});

// ---------------------------------------------------------------------
// Вход по коду
// ---------------------------------------------------------------------

// ---------------------------------------------------------------------
// Мастер-код (REGISTRATION_WHILDCARD)
// ---------------------------------------------------------------------

it('does not send a code when wildcard is enabled', function () {
    Notification::fake();
    config(['registration.wildcard' => '777777']);

    $this->postJson('/api/auth/request-code', ['email' => 'new@example.com'])
        ->assertOk();

    Notification::assertNothingSent();
    expect(Cache::get('login_code_new@example.com'))->toBeNull();
});

it('accepts the wildcard code for an existing user', function () {
    config(['registration.wildcard' => '777777']);

    $user = User::factory()->unverified()->create(['email' => 'user@example.com']);

    $this->postJson('/api/auth/login-with-code', [
        'email' => 'user@example.com',
        'code' => '777777',
    ])->assertOk();

    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

it('accepts the wildcard code and creates a new user', function () {
    config(['registration.wildcard' => '777777']);

    $this->postJson('/api/auth/login-with-code', [
        'email' => 'new@example.com',
        'code' => '777777',
    ])->assertOk();

    $user = User::where('email', 'new@example.com')->first();

    expect($user)->not->toBeNull();
    expect($user->email_verified_at)->not->toBeNull();
});

it('rejects a normal cached code when wildcard is enabled', function () {
    config(['registration.wildcard' => '777777']);
    Cache::put('login_code_user@example.com', '123456', now()->addMinutes(15));

    $user = User::factory()->unverified()->create(['email' => 'user@example.com']);

    $this->postJson('/api/auth/login-with-code', [
        'email' => 'user@example.com',
        'code' => '123456',
    ])->assertStatus(422);

    expect($user->fresh()->email_verified_at)->toBeNull();
});

it('verifies email on first code login for an existing unverified user', function () {
    $user = User::factory()->unverified()->create(['email' => 'user@example.com']);
    Cache::put('login_code_user@example.com', '123456', now()->addMinutes(15));

    $this->postJson('/api/auth/login-with-code', [
        'email' => 'user@example.com',
        'code' => '123456',
    ])->assertOk();

    expect($user->fresh()->email_verified_at)->not->toBeNull();
    expect(Cache::get('login_code_user@example.com'))->toBeNull();
});

it('creates and verifies a new user on code login', function () {
    Cache::put('login_code_new@example.com', '654321', now()->addMinutes(15));

    $this->postJson('/api/auth/login-with-code', [
        'email' => 'new@example.com',
        'code' => '654321',
    ])->assertOk();

    $user = User::where('email', 'new@example.com')->first();

    expect($user)->not->toBeNull();
    expect($user->email_verified_at)->not->toBeNull();
});

it('does not touch an already verified email date', function () {
    $verifiedAt = now()->subDay()->startOfSecond();
    $user = User::factory()->create([
        'email' => 'verified@example.com',
        'email_verified_at' => $verifiedAt,
    ]);
    Cache::put('login_code_verified@example.com', '111111', now()->addMinutes(15));

    $this->postJson('/api/auth/login-with-code', [
        'email' => 'verified@example.com',
        'code' => '111111',
    ])->assertOk();

    expect($user->fresh()->email_verified_at->equalTo($verifiedAt))->toBeTrue();
});

it('rejects a wrong code and keeps the email unverified', function () {
    $user = User::factory()->unverified()->create(['email' => 'user@example.com']);
    Cache::put('login_code_user@example.com', '123456', now()->addMinutes(15));

    $this->postJson('/api/auth/login-with-code', [
        'email' => 'user@example.com',
        'code' => '000000',
    ])->assertStatus(422);

    expect($user->fresh()->email_verified_at)->toBeNull();
});

it('does not verify email on password login', function () {
    $user = User::factory()->unverified()->create([
        'email' => 'pass@example.com',
        'password' => 'secret-password',
    ]);

    $this->postJson('/api/login', [
        'email' => 'pass@example.com',
        'password' => 'secret-password',
    ])->assertNoContent();

    expect($user->fresh()->email_verified_at)->toBeNull();
});

it('throttles code login attempts', function () {
    Cache::put('login_code_throttle@example.com', '111111', now()->addMinutes(15));

    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/auth/login-with-code', [
            'email' => 'throttle@example.com',
            'code' => '000000',
        ])->assertStatus(422);
    }

    $this->postJson('/api/auth/login-with-code', [
        'email' => 'throttle@example.com',
        'code' => '000000',
    ])->assertStatus(429);
});
