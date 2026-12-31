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

/**
 * Настройки пера в том виде, в каком их сохраняет UserDataForm.vue:
 * толщина дробная (R = penSize / 2), плюс новые поля поведения пера
 * (focal / penAngle / hardness / tiltEnabled).
 *
 * @return array<string, mixed>
 */
function penInkPayload(): array
{
    return [
        'penSize' => 0.8,
        'eraserSize' => 30,
        'bg' => 'grid',
        'bgOpacity' => 0.8,
        'bgScale' => 1.25,
        'bgColor' => '#93c5fd',
        'pressureEnabled' => true,
        'smoothingEnabled' => true,
        'smoothing' => 20,
        'stabilizer' => 0,
        'pscale' => 1.2,
        'focal' => 0.5,
        'penAngle' => 60,
        'tiltEnabled' => true,
        'hardness' => 45,
        'penOnly' => true,
    ];
}

it('сохраняет дробные настройки пера и отдаёт их обратно', function () {
    $me = User::factory()->create();
    Sanctum::actingAs($me);

    $this->putJson('/api/user-data', ['settings' => ['ink' => penInkPayload()]])
        ->assertSuccessful()
        ->assertJsonPath('settings.ink.penSize', 0.8)
        ->assertJsonPath('settings.ink.focal', 0.5)
        ->assertJsonPath('settings.ink.penAngle', 60)
        ->assertJsonPath('settings.ink.hardness', 45)
        ->assertJsonPath('settings.ink.tiltEnabled', true);

    expect($this->getJson('/api/user-data')->assertOk()->json('settings.ink'))
        ->toMatchArray(penInkPayload());
});

it('не принимает настройки пера вне диапазонов', function () {
    $me = User::factory()->create();
    Sanctum::actingAs($me);

    $ink = penInkPayload();
    $ink['penSize'] = 25;
    $ink['focal'] = 4;
    $ink['penAngle'] = 181;
    $ink['hardness'] = 101;
    $ink['tiltEnabled'] = 'yes';

    $this->putJson('/api/user-data', ['settings' => ['ink' => $ink]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'settings.ink.penSize',
            'settings.ink.focal',
            'settings.ink.penAngle',
            'settings.ink.hardness',
            'settings.ink.tiltEnabled',
        ]);
});

it('гость не может сохранить настройки пера', function () {
    $this->putJson('/api/user-data', ['settings' => ['ink' => penInkPayload()]])
        ->assertUnauthorized();
});
