<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\RequestedActions\RequestedActionNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Записать в БД database-уведомление получателю.
 *
 * @return string id уведомления
 */
function storeNotificationForSingleDelete(User $user, ?string $readAt = null): string
{
    $id = (string) Str::uuid();

    $user->notifications()->create([
        'id' => $id,
        'type' => RequestedActionNotification::class,
        'data' => ['type' => 'request', 'title' => 'Запрос'],
        'read_at' => $readAt,
    ]);

    return $id;
}

it('гость не может удалить уведомление', function () {
    $this->deleteJson('/api/notifications/'.Str::uuid())->assertUnauthorized();
});

it('удаляет своё уведомление по id', function () {
    $me = User::factory()->create();
    $target = storeNotificationForSingleDelete($me);
    $remaining = storeNotificationForSingleDelete($me);

    Sanctum::actingAs($me);

    $this->deleteJson('/api/notifications/'.$target)
        ->assertOk()
        ->assertJson(['deleted' => 1]);

    expect(DB::table('notifications')->where('id', $target)->exists())->toBeFalse()
        ->and(DB::table('notifications')->where('id', $remaining)->exists())->toBeTrue()
        ->and($this->getJson('/api/notifications')->assertOk()->json('data'))
        ->toHaveCount(1)
        ->and($this->getJson('/api/notifications')->assertOk()->json('data.0.id'))->toBe($remaining);
});

it('удаляет прочитанное уведомление', function () {
    $me = User::factory()->create();
    $target = storeNotificationForSingleDelete($me, '2026-01-01 10:00:00');

    Sanctum::actingAs($me);

    $this->deleteJson('/api/notifications/'.$target)
        ->assertOk()
        ->assertJson(['deleted' => 1]);

    expect(DB::table('notifications')->where('id', $target)->exists())->toBeFalse();
});

it('не удаляет чужое уведомление', function () {
    $me = User::factory()->create();
    $other = User::factory()->create();
    $foreign = storeNotificationForSingleDelete($other);

    Sanctum::actingAs($me);

    $this->deleteJson('/api/notifications/'.$foreign)
        ->assertOk()
        ->assertJson(['deleted' => 0]);

    expect(DB::table('notifications')->where('id', $foreign)->exists())->toBeTrue();
});

it('несуществующий и повторно удалённый id дают ноль', function () {
    $me = User::factory()->create();
    $target = storeNotificationForSingleDelete($me);

    Sanctum::actingAs($me);

    $this->deleteJson('/api/notifications/'.Str::uuid())
        ->assertOk()
        ->assertJson(['deleted' => 0]);

    $this->deleteJson('/api/notifications/'.$target)
        ->assertOk()
        ->assertJson(['deleted' => 1]);

    $this->deleteJson('/api/notifications/'.$target)
        ->assertOk()
        ->assertJson(['deleted' => 0]);
});

it('отклоняет не-UUID идентификатор', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->deleteJson('/api/notifications/not-a-uuid')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('notification_id');
});
