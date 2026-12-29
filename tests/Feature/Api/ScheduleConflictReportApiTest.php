<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('доступен любому пользователю и возвращает локализованный отчёт', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $response = $this
        ->withHeader('Accept-Language', 'ru')
        ->postJson('/api/schedule/conflicts/analyze');

    $response->assertOk()->assertJson([
        'has_conflicts' => false,
        'message' => 'Пересечений в расписании нет.',
        'report' => '',
        'conflicts' => [],
    ]);

    $this->withHeader('Accept-Language', 'ru')
        ->getJson('/api/learn-domains/my')
        ->assertOk()
        ->assertJsonPath('personal.conflicts', []);
});

it('гость не может запустить анализ', function () {
    $this->postJson('/api/schedule/conflicts/analyze')->assertUnauthorized();
});
