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
function storeNotificationForBulkActions(User $user, ?string $readAt = null): string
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

// ---------------------------------------------------------------------
// PATCH /notifications/read-all
// ---------------------------------------------------------------------

it('гость не может пометить все уведомления прочитанными', function () {
    $this->patchJson('/api/notifications/read-all')->assertUnauthorized();
});

it('помечает прочитанными все непрочитанные уведомления пользователя', function () {
    $me = User::factory()->create();
    $first = storeNotificationForBulkActions($me);
    $second = storeNotificationForBulkActions($me);

    Sanctum::actingAs($me);

    $this->patchJson('/api/notifications/read-all')
        ->assertOk()
        ->assertJson(['updated' => 2]);

    expect(DB::table('notifications')->where('id', $first)->value('read_at'))->not->toBeNull()
        ->and(DB::table('notifications')->where('id', $second)->value('read_at'))->not->toBeNull()
        ->and($this->getJson('/api/notifications?status=unread')->assertOk()->json('data'))
        ->toHaveCount(0);
});

it('не меняет уведомления других пользователей и уже прочитанные', function () {
    $me = User::factory()->create();
    $other = User::factory()->create();
    $alreadyReadAt = '2026-01-01 10:00:00';
    $mineRead = storeNotificationForBulkActions($me, $alreadyReadAt);
    $foreign = storeNotificationForBulkActions($other);

    Sanctum::actingAs($me);

    $this->patchJson('/api/notifications/read-all')
        ->assertOk()
        ->assertJson(['updated' => 0]);

    expect((string) DB::table('notifications')->where('id', $mineRead)->value('read_at'))
        ->toBe($alreadyReadAt)
        ->and(DB::table('notifications')->where('id', $foreign)->value('read_at'))->toBeNull();
});

// ---------------------------------------------------------------------
// DELETE /notifications
// ---------------------------------------------------------------------

it('гость не может удалить все уведомления', function () {
    $this->deleteJson('/api/notifications')->assertUnauthorized();
});

it('удаляет все уведомления пользователя и не трогает чужие', function () {
    $me = User::factory()->create();
    $other = User::factory()->create();
    storeNotificationForBulkActions($me);
    storeNotificationForBulkActions($me);
    $foreign = storeNotificationForBulkActions($other);

    Sanctum::actingAs($me);

    $this->deleteJson('/api/notifications')
        ->assertOk()
        ->assertJson(['deleted' => 2]);

    expect($this->getJson('/api/notifications')->assertOk()->json('data'))->toHaveCount(0)
        ->and(DB::table('notifications')->where('id', $foreign)->exists())->toBeTrue()
        ->and(DB::table('notifications')->where('notifiable_id', $me->id)->exists())->toBeFalse();
});

it('повторное удаление возвращает ноль', function () {
    $me = User::factory()->create();
    storeNotificationForBulkActions($me);

    Sanctum::actingAs($me);

    $this->deleteJson('/api/notifications')
        ->assertOk()
        ->assertJson(['deleted' => 1]);

    $this->deleteJson('/api/notifications')
        ->assertOk()
        ->assertJson(['deleted' => 0]);
});
