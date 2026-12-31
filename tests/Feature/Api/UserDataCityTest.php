<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'file-sets.temp_disk' => 'public',
        'file-sets.store_disk' => 's3_public',
        'file-sets.url_resolver' => 's3_public',
    ]);

    Storage::fake('public');
    Storage::fake('s3_public');
});

function userDataCityProviderCity(string $name = 'Казань'): array
{
    return [
        'name' => $name,
        'region' => 'Республика Татарстан (Татарстан)',
        'country_code' => 'RU',
        'source' => 'fias',
        'source_id' => '93b3df57-4c89-44df-ac42-96f05e9cd3b9',
        'source_id_type' => 'object_guid',
        'lat' => null,
        'lon' => null,
        'status' => 'verified',
        'raw' => $name,
        'resolved_at' => '2026-12-28T09:00:00Z',
    ];
}

it('сохраняет и возвращает город в JSON-схеме', function () {
    /** @var User $user */
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->putJson('/api/user-data', ['city' => userDataCityProviderCity()])
        ->assertCreated()
        ->assertJsonPath('city.name', 'Казань')
        ->assertJsonPath('city.region', 'Республика Татарстан (Татарстан)')
        ->assertJsonPath('city.country_code', 'RU')
        ->assertJsonPath('city.source', 'fias')
        ->assertJsonPath('city.source_id', '93b3df57-4c89-44df-ac42-96f05e9cd3b9')
        ->assertJsonPath('city.source_id_type', 'object_guid')
        ->assertJsonPath('city.status', 'verified');

    $this->getJson('/api/user-data')
        ->assertOk()
        ->assertJsonPath('city.name', 'Казань')
        ->assertJsonPath('city.source', 'fias');

    expect($user->userData()->first()?->city)->toBeArray()
        ->and($user->userData()->first()?->city_name)->toBe('Казань');
});

it('нормализует ручной город в единую схему', function () {
    /** @var User $user */
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->putJson('/api/user-data', [
        'city' => [
            'name' => 'Пекин',
            'country_code' => 'cn',
            'source' => 'user',
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('city.name', 'Пекин')
        ->assertJsonPath('city.country_code', 'CN')
        ->assertJsonPath('city.source', 'user')
        ->assertJsonPath('city.source_id', null)
        ->assertJsonPath('city.source_id_type', 'manual')
        ->assertJsonPath('city.status', 'unverified');
});

it('требует у города из провайдера идентификатор и его тип', function () {
    /** @var User $user */
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $city = userDataCityProviderCity();
    unset($city['source_id'], $city['source_id_type']);

    $this->putJson('/api/user-data', ['city' => $city])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['city.source_id', 'city.source_id_type']);
});

it('валидирует JSON-схему города', function () {
    /** @var User $user */
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->putJson('/api/user-data', ['city' => 'Пекин'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['city']);

    $this->putJson('/api/user-data', [
        'city' => array_merge(userDataCityProviderCity(), ['source' => 'unknown', 'lat' => 100]),
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['city.source', 'city.lat']);
});

it('город из провайдера получает resolved_at, если его не прислали', function () {
    /** @var User $user */
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $city = userDataCityProviderCity();
    unset($city['resolved_at']);

    $this->putJson('/api/user-data', ['city' => $city])
        ->assertCreated();

    expect($user->userData()->first()?->city['resolved_at'])->not->toBeNull();
});
