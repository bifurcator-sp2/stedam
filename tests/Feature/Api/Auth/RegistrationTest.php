<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'sanctum.stateful' => ['localhost'],
        // По умолчанию мастер-код выключен; тест ниже включает его.
        'registration.wildcard' => null,
    ]);
    $this->withHeader('Referer', 'http://localhost');
});

it('registers a user when wildcard is disabled', function () {
    $this->postJson('/api/register', [
        'name' => 'New User',
        'email' => 'new@example.com',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ])->assertNoContent();

    expect(User::where('email', 'new@example.com')->exists())->toBeTrue();
});

it('blocks public registration when wildcard is enabled', function () {
    config(['registration.wildcard' => '777777']);

    $this->postJson('/api/register', [
        'name' => 'New User',
        'email' => 'new@example.com',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ])->assertStatus(422);

    expect(User::where('email', 'new@example.com')->exists())->toBeFalse();
});
