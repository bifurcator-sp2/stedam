<?php

declare(strict_types=1);

use App\Models\RequestedAction as RequestedActionModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function rqSearchUser(string $name): User
{
    return User::query()->create([
        'name' => $name,
        'email' => $name.uniqid().'@example.com',
        'password' => bcrypt('secret'),
    ]);
}

/**
 * Создаёт заявку через HTTP тем же путём, что и реальный инициатор.
 */
function rqSearchAction(User $student, User $teacher): RequestedActionModel
{
    test()->actingAs($student, 'sanctum')
        ->postJson('/api/request-action/request', [
            'action' => 'StudentToTeacher',
            'teacher_id' => $teacher->id,
            'approve' => true,
        ])
        ->assertCreated();

    return RequestedActionModel::query()->latest('id')->firstOrFail();
}

it('search matches consumer email only by full value', function () {
    $student = rqSearchUser('student');

    $exact = rqSearchUser('teacher');
    $exact->update(['email' => 'exact.consumer@example.com']);
    $similar = rqSearchUser('teacher');
    $similar->update(['email' => 'exact.consumer@example.com.school']);

    $exactAction = rqSearchAction($student, $exact);
    rqSearchAction($student, $similar);

    // Полный email получателя находит только его заявку.
    $found = $this->actingAs($student, 'sanctum')
        ->getJson('/api/requested-actions?search='.urlencode('exact.consumer@example.com'))
        ->assertOk();
    expect(array_column($found->json('data'), 'id'))->toBe([$exactAction->id]);

    // Подстрока email больше не матчится.
    $partial = $this->actingAs($student, 'sanctum')
        ->getJson('/api/requested-actions?search='.urlencode('exact.consumer@example'))
        ->assertOk();
    expect($partial->json('data'))->toBe([]);
});
