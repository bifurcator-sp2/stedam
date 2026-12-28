<?php

declare(strict_types=1);

use App\Application\RequestedActions\Actions\CreateRequestedActionAction;
use App\Application\RequestedActions\Actions\HandleApprovedAction;
use App\Application\RequestedActions\Actions\RegisterApprovalAction;
use App\Application\RequestedActions\Actions\SendRequestNotificationsAction;
use App\Domain\RequestedActions\Entities\RequestedAction as RequestedActionEntity;
use App\Domain\RequestedActions\Enums\ApprovalResult;
use App\Domain\RequestedActions\ValueObjects\UserId;
use App\Models\User;
use App\Notifications\RequestedActions\RequestedActionNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

const TIS_ALIAS = 'TeacherInviteStudent';

function tisUser(string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);

    /** @var User $user */
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

/**
 * @return array{teacher: User, student: User}
 */
function tisPair(): array
{
    return [
        'teacher' => tisUser('teacher'),
        'student' => tisUser('student'),
    ];
}

/**
 * @param  array{teacher: User, student: User}  $pair
 * @return array<string, mixed>
 */
function tisArguments(array $pair): array
{
    return [
        'action' => TIS_ALIAS,
        'student_id' => $pair['student']->id,
        'approve' => true,
    ];
}

/**
 * @param  array{teacher: User, student: User}  $pair
 */
function tisCreate(array $pair): RequestedActionEntity
{
    /** @var CreateRequestedActionAction $action */
    $action = app(CreateRequestedActionAction::class);

    return $action->execute(
        new UserId($pair['teacher']->id),
        tisArguments($pair),
        TIS_ALIAS,
    );
}

function tisToPending(): void
{
    app(SendRequestNotificationsAction::class)->execute(100);
}

function tisRow(int $id): ?object
{
    return DB::connection()->selectOne(
        'SELECT id, status, complete, payload, error_code FROM requested_actions
          WHERE id = ? AND complete = false
          UNION ALL
          SELECT id, status, complete, payload, error_code FROM requested_actions
          WHERE id = ? AND complete = true
          LIMIT 1',
        [$id, $id],
    );
}

it('handler зарегистрирован и отдаёт форму приглашения только преподавателю', function () {
    $pair = tisPair();
    Sanctum::actingAs($pair['teacher']);

    $this->getJson('/api/request-action/form?action='.TIS_ALIAS.'&student_id='.$pair['student']->id)
        ->assertOk()
        ->assertJsonPath('title.type', 'string')
        ->assertJsonPath('text.value', 'Вы действительно хотите пригласить $user стать вашим учеником?')
        ->assertJsonPath('user', ['id' => $pair['student']->id, 'name' => $pair['student']->name])
        ->assertJsonPath('approve.type', 'boolean');

    Sanctum::actingAs($pair['student']);

    $this->getJson('/api/request-action/form?action='.TIS_ALIAS.'&student_id='.$pair['student']->id)
        ->assertStatus(422)
        ->assertJsonPath('code', 'REQUESTED_ACTION_INVALID');
});

it('пригласить можно только пользователя с ролью student', function () {
    $teacher = tisUser('teacher');
    $notStudent = tisUser('teacher');

    Sanctum::actingAs($teacher);

    $this->getJson('/api/request-action/form?action='.TIS_ALIAS.'&student_id='.$notStudent->id)
        ->assertStatus(422)
        ->assertJsonPath('code', 'REQUESTED_ACTION_INVALID');

    $this->postJson('/api/request-action/request', [
        'action' => TIS_ALIAS,
        'student_id' => $notStudent->id,
        'approve' => true,
    ])->assertStatus(422)->assertJsonPath('code', 'REQUESTED_ACTION_INVALID');

    expect(DB::connection()->table('requested_actions')->count())->toBe(0);
});

it('POST создаёт агрегат с consumers = [student_id]', function () {
    $pair = tisPair();
    Sanctum::actingAs($pair['teacher']);

    $response = $this->postJson('/api/request-action/request', tisArguments($pair))
        ->assertCreated()
        ->assertJsonPath('status', 'created')
        ->assertJsonPath('handler', TIS_ALIAS);

    $row = tisRow($response->json('id'));
    $payload = json_decode((string) $row->payload, true);

    expect($payload['teacher_id'])->toBe($pair['teacher']->id)
        ->and($payload['student_id'])->toBe($pair['student']->id)
        ->and($payload['consumers'])->toBe([$pair['student']->id]);
});

it('повторное приглашение идемпотентно', function () {
    $pair = tisPair();

    $first = tisCreate($pair);
    $second = tisCreate($pair);

    expect($second->id()?->value)->toBe($first->id()?->value)
        ->and(DB::connection()->table('requested_actions')->count())->toBe(1);
});

it('приглашение самому себе отклоняется', function () {
    $teacher = tisUser('teacher');

    Sanctum::actingAs($teacher);

    $this->postJson('/api/request-action/request', [
        'action' => TIS_ALIAS,
        'student_id' => $teacher->id,
        'approve' => true,
    ])->assertStatus(422)->assertJsonPath('code', 'REQUESTED_ACTION_INVALID');
});

it('форма и POST отклоняют уже существующего ученика', function () {
    $pair = tisPair();
    DB::table('user_relations')->insert([
        'parent_user_id' => $pair['teacher']->id,
        'child_user_id' => $pair['student']->id,
        'relation' => 'teacher',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Sanctum::actingAs($pair['teacher']);

    $this->getJson('/api/request-action/form?action='.TIS_ALIAS.'&student_id='.$pair['student']->id)
        ->assertStatus(409)
        ->assertJsonPath('code', 'ALREADY_TEACHER_OF_STUDENT')
        ->assertJsonPath('message', 'Пользователь $user уже является вашим учеником')
        ->assertJsonPath('user', ['id' => $pair['student']->id, 'name' => $pair['student']->name]);

    $this->postJson('/api/request-action/request', tisArguments($pair))
        ->assertStatus(409)
        ->assertJsonPath('code', 'ALREADY_TEACHER_OF_STUDENT');
});

it('форма отклоняет уже активное приглашение', function () {
    $pair = tisPair();
    tisCreate($pair);

    Sanctum::actingAs($pair['teacher']);

    $this->getJson('/api/request-action/form?action='.TIS_ALIAS.'&student_id='.$pair['student']->id)
        ->assertStatus(409)
        ->assertJsonPath('code', 'REQUESTED_ACTION_ALREADY_EXISTS')
        ->assertJsonPath('message', 'Вы уже пригласили $user стать вашим учеником. Дождитесь ответа.')
        ->assertJsonPath('user', ['id' => $pair['student']->id, 'name' => $pair['student']->name]);
});

it('ученик принимает приглашение: approved, затем handle создаёт связь', function () {
    $pair = tisPair();
    $created = tisCreate($pair);
    tisToPending();

    $result = app(RegisterApprovalAction::class)->execute(
        $created->id()->value,
        new UserId($pair['student']->id),
        ['approve' => true],
    );

    expect($result)->toBe(ApprovalResult::ACCEPTED)
        ->and(tisRow($created->id()->value)->status)->toBe('approved');

    app(HandleApprovedAction::class)->execute($created->id()->value);

    expect(tisRow($created->id()->value)->status)->toBe('done')
        ->and(DB::connection()->table('user_relations')
            ->where('parent_user_id', $pair['teacher']->id)
            ->where('child_user_id', $pair['student']->id)
            ->where('relation', 'teacher')
            ->exists())->toBeTrue();
});

it('ученик отклоняет приглашение: rejected и complete=true', function () {
    $pair = tisPair();
    $created = tisCreate($pair);
    tisToPending();

    $result = app(RegisterApprovalAction::class)->execute(
        $created->id()->value,
        new UserId($pair['student']->id),
        ['approve' => false],
    );

    expect($result)->toBe(ApprovalResult::DECLINED)
        ->and(tisRow($created->id()->value)->status)->toBe('rejected')
        ->and((bool) tisRow($created->id()->value)->complete)->toBeTrue();
});

it('голос пользователя вне consumers → 403 NOT_A_CONSUMER', function () {
    $pair = tisPair();
    $created = tisCreate($pair);
    tisToPending();

    Sanctum::actingAs($pair['teacher']);

    $this->postJson('/api/approve-action/approve', [
        'action' => TIS_ALIAS,
        'id' => $created->id()->value,
        'approve' => true,
    ])->assertForbidden()->assertJsonPath('code', 'NOT_A_CONSUMER');

    expect(tisRow($created->id()->value)->status)->toBe('pending');
});

it('форма принятия доступна ученику и содержит преподавателя', function () {
    $pair = tisPair();
    $created = tisCreate($pair);
    tisToPending();

    Sanctum::actingAs($pair['student']);

    $this->getJson('/api/approve-action/form?action='.TIS_ALIAS.'&id='.$created->id()->value)
        ->assertOk()
        ->assertJsonPath('title.value', 'Приглашение учителя.')
        ->assertJsonPath('user', ['id' => $pair['teacher']->id, 'name' => $pair['teacher']->name]);
});

it('уведомление о приглашении уходит ученику, а не преподавателю', function () {
    Notification::fake();

    $pair = tisPair();
    $created = tisCreate($pair);
    tisToPending();

    Notification::assertSentTo(
        $pair['student'],
        RequestedActionNotification::class,
        fn (RequestedActionNotification $n) => $n->payload['type'] === 'request'
            && $n->payload['requested_action_id'] === $created->id()->value
            && $n->payload['recipient_role'] === 'consumer'
            && $n->payload['user'] === ['id' => $pair['teacher']->id, 'name' => $pair['teacher']->name]
            && $n->via === ['database'],
    );
    Notification::assertNotSentTo($pair['teacher'], RequestedActionNotification::class);
});

it('после одобрения и handle уведомления получают обе стороны', function () {
    Notification::fake();

    $pair = tisPair();
    $created = tisCreate($pair);
    tisToPending();

    app(RegisterApprovalAction::class)->execute(
        $created->id()->value,
        new UserId($pair['student']->id),
        ['approve' => true],
    );
    app(HandleApprovedAction::class)->execute($created->id()->value);

    Notification::assertSentTo(
        $pair['teacher'],
        RequestedActionNotification::class,
        fn (RequestedActionNotification $n) => $n->payload['type'] === 'approved'
            && $n->payload['recipient_role'] === 'initiator',
    );
    Notification::assertSentTo(
        $pair['teacher'],
        RequestedActionNotification::class,
        fn (RequestedActionNotification $n) => $n->payload['type'] === 'done'
            && $n->payload['text'] === '$user стал вашим учеником.',
    );
    Notification::assertSentTo(
        $pair['student'],
        RequestedActionNotification::class,
        fn (RequestedActionNotification $n) => $n->payload['type'] === 'done'
            && $n->payload['text'] === 'Теперь вы ученик $user.',
    );
});
