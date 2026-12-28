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
use App\Notifications\Scheduling\ScheduleNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

const STPS_ALIAS = 'StudentToPlaneSchedule';

function stpsUser(string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);

    /** @var User $user */
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function stpsTeacherDomain(User $teacher): int
{
    $id = DB::table('learn_domains')
        ->where('user_id', $teacher->id)
        ->where('type', 'group.teacher')
        ->value('id');

    if ($id !== null) {
        return (int) $id;
    }

    return (int) DB::table('learn_domains')->insertGetId([
        'user_id' => $teacher->id,
        'type' => 'group.teacher',
        'timezone' => 'UTC',
        'title' => 'Групповой домен',
        'rules' => json_encode(['version' => 1, 'limits' => ['max_minutes_per_day' => 720]]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function stpsCourse(User $teacher, string $title = 'Курс', int $lessons = 1): int
{
    $courseId = (int) DB::table('courses')->insertGetId([
        'user_id' => $teacher->id,
        'title' => $title,
        'description' => 'Описание',
        'locale' => 'ru',
        'published' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $themeId = (int) DB::table('course_themes')->insertGetId([
        'course_id' => $courseId,
        'title' => 'Тема',
        'order' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    for ($i = 1; $i <= $lessons; $i++) {
        $lessonId = (int) DB::table('lessons')->insertGetId([
            'user_id' => $teacher->id,
            'title' => "Урок {$i}",
            'locale' => 'ru',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('course_theme_lessons')->insert([
            'theme_id' => $themeId,
            'lesson_id' => $lessonId,
            'order' => $i,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    return $courseId;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function stpsPlan(User $teacher, int $courseId, array $overrides = []): int
{
    return (int) DB::table('plane_schedules')->insertGetId([
        'user_id' => $teacher->id,
        'teacher_id' => $teacher->id,
        'date_from' => now()->subDay(),
        'duration' => 1,
        'date_to' => now()->addMonth(),
        'object' => 'course',
        'object_id' => $courseId,
        'learn_domain_id' => stpsTeacherDomain($teacher),
        'rules' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
        ...$overrides,
    ]);
}

function stpsArguments(int $planId): array
{
    return [
        'action' => STPS_ALIAS,
        'plane_schedule_id' => $planId,
        'approve' => true,
    ];
}

function stpsCreate(User $student, int $planId): RequestedActionEntity
{
    /** @var CreateRequestedActionAction $action */
    $action = app(CreateRequestedActionAction::class);

    return $action->execute(new UserId($student->id), stpsArguments($planId), STPS_ALIAS);
}

function stpsRow(int $id): ?object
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

function stpsApproveAndHandle(int $actionId, int $teacherId): void
{
    app(RegisterApprovalAction::class)->execute(
        $actionId,
        new UserId($teacherId),
        ['approve' => true],
    );

    app(HandleApprovedAction::class)->execute($actionId);
}

it('создаёт заявку StudentToPlaneSchedule с данными плана и преподавателя', function () {
    $teacher = stpsUser('teacher');
    $student = stpsUser('student');
    $courseId = stpsCourse($teacher);
    $planId = stpsPlan($teacher, $courseId);

    Sanctum::actingAs($student);

    $this->getJson('/api/request-action/form?action='.STPS_ALIAS.'&plane_schedule_id='.$planId)
        ->assertOk()
        ->assertJsonPath('title.type', 'string')
        ->assertJsonPath('text.value', 'Вы действительно хотите запросить запись на курс у преподавателя $user?')
        ->assertJsonPath('user', ['id' => $teacher->id, 'name' => $teacher->name])
        ->assertJsonPath('approve.type', 'boolean');

    $response = $this->postJson('/api/request-action/request', stpsArguments($planId))
        ->assertCreated()
        ->assertJsonPath('handler', STPS_ALIAS)
        ->assertJsonPath('status', 'created');

    $payload = json_decode((string) stpsRow($response->json('id'))->payload, true);

    expect($payload['student_id'])->toBe($student->id)
        ->and($payload['teacher_id'])->toBe($teacher->id)
        ->and($payload['plane_schedule_id'])->toBe($planId)
        ->and($payload['course_id'])->toBe($courseId)
        ->and($payload['consumers'])->toBe([$teacher->id]);
});

it('отклоняет отсутствующий/неподходящий план и не создаёт заявку', function () {
    $student = stpsUser('student');
    $teacher = stpsUser('teacher');

    Sanctum::actingAs($student);

    $this->postJson('/api/request-action/request', [
        'action' => STPS_ALIAS,
        'approve' => true,
    ])->assertStatus(422)->assertJsonPath('code', 'REQUESTED_ACTION_INVALID');

    $this->postJson('/api/request-action/request', [
        'action' => STPS_ALIAS,
        'plane_schedule_id' => 999999,
        'approve' => true,
    ])->assertStatus(422)->assertJsonPath('code', 'REQUESTED_ACTION_INVALID');

    $courseId = stpsCourse($teacher);
    $personalDomainId = DB::table('learn_domains')
        ->where('user_id', $teacher->id)
        ->where('type', 'personal')
        ->value('id');

    if ($personalDomainId === null) {
        $personalDomainId = DB::table('learn_domains')->insertGetId([
            'user_id' => $teacher->id,
            'type' => 'personal',
            'timezone' => 'UTC',
            'title' => 'Личный домен',
            'rules' => json_encode(['version' => 1, 'limits' => ['max_minutes_per_day' => 720]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $personalPlanId = stpsPlan($teacher, $courseId, [
        'learn_domain_id' => (int) $personalDomainId,
    ]);

    $this->postJson('/api/request-action/request', stpsArguments($personalPlanId))
        ->assertStatus(422)
        ->assertJsonPath('code', 'REQUESTED_ACTION_INVALID');

    expect(DB::table('requested_actions')->count())->toBe(0);
});

it('повторная заявка на тот же план идемпотентна, другая активная заявка — 409', function () {
    $teacher = stpsUser('teacher');
    $student = stpsUser('student');
    $courseId = stpsCourse($teacher);
    $planId = stpsPlan($teacher, $courseId);

    $first = stpsCreate($student, $planId);
    $second = stpsCreate($student, $planId);

    expect($second->id()?->value)->toBe($first->id()?->value)
        ->and(DB::table('requested_actions')->count())->toBe(1);

    Sanctum::actingAs($student);

    $this->getJson('/api/request-action/form?action='.STPS_ALIAS.'&plane_schedule_id='.$planId)
        ->assertStatus(409)
        ->assertJsonPath('code', 'REQUESTED_ACTION_ALREADY_EXISTS');
});

it('одобрение и handle записывают на план, создают связь ученика и рассылают уведомления', function () {
    Notification::fake();

    $teacher = stpsUser('teacher');
    $student = stpsUser('student');
    $courseId = stpsCourse($teacher);
    $planId = stpsPlan($teacher, $courseId);

    $created = stpsCreate($student, $planId);
    app(SendRequestNotificationsAction::class)->execute(100);

    Notification::assertSentTo(
        $teacher,
        RequestedActionNotification::class,
        fn (RequestedActionNotification $n) => $n->payload['type'] === 'request'
            && $n->payload['requested_action_id'] === $created->id()->value
            && $n->payload['plane_schedule_id'] === $planId
            && $n->payload['user'] === ['id' => $student->id, 'name' => $student->name],
    );

    stpsApproveAndHandle($created->id()->value, $teacher->id);

    expect(stpsRow($created->id()->value)->status)->toBe('done')
        ->and(DB::table('plane_schedules_users')
            ->where('plane_schedule_id', $planId)
            ->where('user_id', $student->id)
            ->whereNull('deleted_at')
            ->exists())->toBeTrue()
        ->and(DB::table('user_relations')
            ->where('parent_user_id', $teacher->id)
            ->where('child_user_id', $student->id)
            ->where('relation', 'teacher')
            ->exists())->toBeTrue()
        ->and(DB::table('learns')
            ->where('user_id', $student->id)
            ->where('plane_schedule_id', $planId)
            ->count())->toBeGreaterThan(0);

    // Штатное уведомление о записи на курс.
    Notification::assertSentTo(
        $student,
        ScheduleNotification::class,
        fn (ScheduleNotification $n) => ($n->payload['type'] ?? null) === 'StudentEnrolled'
            && ($n->payload['plan_id'] ?? null) === $planId
            && ($n->payload['user'] ?? null) === ['id' => $teacher->id, 'name' => $teacher->name],
    );

    Notification::assertSentTo(
        $student,
        RequestedActionNotification::class,
        fn (RequestedActionNotification $n) => $n->payload['type'] === 'approved',
    );

    Notification::assertSentTo(
        $student,
        RequestedActionNotification::class,
        fn (RequestedActionNotification $n) => $n->payload['type'] === 'done'
            && $n->payload['text'] === 'Теперь вы ученик $user.',
    );

    Notification::assertSentTo(
        $teacher,
        RequestedActionNotification::class,
        fn (RequestedActionNotification $n) => $n->payload['type'] === 'done'
            && $n->payload['text'] === '$user стал вашим учеником.',
    );
});

it('если ученик уже учится у преподавателя, связь не дублируется и уведомление — о записи на курс', function () {
    Notification::fake();

    $teacher = stpsUser('teacher');
    $student = stpsUser('student');
    $courseId = stpsCourse($teacher);
    $planId = stpsPlan($teacher, $courseId);

    DB::table('user_relations')->insert([
        'parent_user_id' => $teacher->id,
        'child_user_id' => $student->id,
        'relation' => 'teacher',
        'created_at' => now()->subDays(30),
        'updated_at' => now()->subDays(30),
    ]);

    $created = stpsCreate($student, $planId);
    app(SendRequestNotificationsAction::class)->execute(100);
    stpsApproveAndHandle($created->id()->value, $teacher->id);

    expect(stpsRow($created->id()->value)->status)->toBe('done')
        ->and(DB::table('user_relations')
            ->where('parent_user_id', $teacher->id)
            ->where('child_user_id', $student->id)
            ->where('relation', 'teacher')
            ->count())->toBe(1)
        ->and(DB::table('plane_schedules_users')
            ->where('plane_schedule_id', $planId)
            ->where('user_id', $student->id)
            ->whereNull('deleted_at')
            ->exists())->toBeTrue();

    Notification::assertSentTo(
        $student,
        RequestedActionNotification::class,
        fn (RequestedActionNotification $n) => $n->payload['type'] === 'done'
            && $n->payload['text'] === 'Преподаватель $user записал вас на курс.',
    );

    Notification::assertSentTo(
        $teacher,
        RequestedActionNotification::class,
        fn (RequestedActionNotification $n) => $n->payload['type'] === 'done'
            && $n->payload['text'] === '$user записан на курс.',
    );

    Notification::assertSentTo(
        $student,
        ScheduleNotification::class,
        fn (ScheduleNotification $n) => ($n->payload['type'] ?? null) === 'StudentEnrolled',
    );
});

it('преподаватель может отклонить заявку, тогда запись не создаётся', function () {
    $teacher = stpsUser('teacher');
    $student = stpsUser('student');
    $courseId = stpsCourse($teacher);
    $planId = stpsPlan($teacher, $courseId);

    $created = stpsCreate($student, $planId);
    app(SendRequestNotificationsAction::class)->execute(100);

    $result = app(RegisterApprovalAction::class)->execute(
        $created->id()->value,
        new UserId($teacher->id),
        ['approve' => false],
    );

    expect($result)->toBe(ApprovalResult::DECLINED)
        ->and(stpsRow($created->id()->value)->status)->toBe('rejected')
        ->and(DB::table('plane_schedules_users')
            ->where('plane_schedule_id', $planId)
            ->where('user_id', $student->id)
            ->exists())->toBeFalse()
        ->and(DB::table('user_relations')
            ->where('parent_user_id', $teacher->id)
            ->where('child_user_id', $student->id)
            ->exists())->toBeFalse();
});
