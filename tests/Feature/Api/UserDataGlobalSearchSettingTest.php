<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('по умолчанию включает глобальный поиск на десктопе', function () {
    $me = User::factory()->create();
    Sanctum::actingAs($me);

    $this->getJson('/api/user-data')
        ->assertOk()
        ->assertJsonPath('settings.use_global_search_on_desktops', true);
});

it('сохраняет и отдаёт use_global_search_on_desktops', function () {
    $me = User::factory()->create();
    Sanctum::actingAs($me);

    $this->putJson('/api/user-data', [
        'settings' => [
            'use_global_search_on_desktops' => false,
            'ink' => ['penSize' => 1.5],
        ],
    ])
        ->assertSuccessful()
        ->assertJsonPath('settings.use_global_search_on_desktops', false)
        ->assertJsonPath('settings.ink.penSize', 1.5);

    expect($this->getJson('/api/user-data')->assertOk()->json('settings.use_global_search_on_desktops'))
        ->toBeFalse();
});

it('не принимает небулево значение use_global_search_on_desktops', function () {
    $me = User::factory()->create();
    Sanctum::actingAs($me);

    $this->putJson('/api/user-data', [
        'settings' => ['use_global_search_on_desktops' => 'yes'],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('settings.use_global_search_on_desktops');
});
