<?php

declare(strict_types=1);

use App\Models\Country;
use App\Models\CountryTranslation;
use App\Models\User;
use App\Models\UserData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function userDomainsApiUser(string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);

    /** @var User $user */
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function userDomainsApiDomainId(User $user, string $type): int
{
    return (int) DB::table('learn_domains')
        ->where('user_id', $user->id)
        ->where('type', $type)
        ->value('id');
}

function userDomainsApiCreatePlan(int $domainId, int $ownerId, int $courseId): int
{
    return DB::table('plane_schedules')->insertGetId([
        'user_id' => $ownerId,
        'teacher_id' => null,
        'date_from' => now(),
        'duration' => 1,
        'date_to' => now()->addHour(),
        'object' => 'course',
        'object_id' => $courseId,
        'learn_domain_id' => $domainId,
        'rules' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function userDomainsApiEnroll(int $planId, int $studentId): int
{
    return DB::table('plane_schedules_users')->insertGetId([
        'plane_schedule_id' => $planId,
        'user_id' => $studentId,
        'scheduler_id' => $studentId,
        'completion' => 0,
        'grade' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * @param array<string, mixed> $attributes
 */
function userDomainsApiSetProfile(User $user, array $attributes): void
{
    UserData::query()->updateOrCreate(
        ['user_id' => $user->id],
        $attributes,
    );
}

it('гость не имеет доступа к /learn-domains/my', function () {
    $this->getJson('/api/learn-domains/my')->assertUnauthorized();
});

it('отдаёт personal-домен и null/пустой список остальных категорий', function () {
    $user = userDomainsApiUser('student');

    // personal-домен обязан пересоздаться, если его вдруг нет в БД.
    DB::table('learn_domains')
        ->where('user_id', $user->id)
        ->where('type', 'personal')
        ->delete();

    Sanctum::actingAs($user);

    $this->getJson('/api/learn-domains/my')
        ->assertOk()
        ->assertJsonPath('personal.type', 'personal')
        ->assertJsonPath('personal.user_id', $user->id)
        ->assertJsonPath('teacher', null)
        ->assertJsonPath('enrolled', []);

    expect(DB::table('learn_domains')
        ->where('user_id', $user->id)
        ->where('type', 'personal')
        ->exists())->toBeTrue();
});

it('отдаёт group.teacher-домен учителя в отдельном ключе', function () {
    $teacher = userDomainsApiUser('teacher');

    // Учительский домен также обеспечивается идемпотентно при отсутствии.
    DB::table('learn_domains')
        ->where('user_id', $teacher->id)
        ->where('type', 'group.teacher')
        ->delete();

    Sanctum::actingAs($teacher);

    $this->getJson('/api/learn-domains/my')
        ->assertOk()
        ->assertJsonPath('personal.type', 'personal')
        ->assertJsonPath('personal.user_id', $teacher->id)
        ->assertJsonPath('teacher.type', 'group.teacher')
        ->assertJsonPath('teacher.user_id', $teacher->id)
        ->assertJsonPath('enrolled', []);
});

it('отдаёт в enrolled только домены активных записей текущего пользователя', function () {
    $student = userDomainsApiUser('student');
    $otherStudent = userDomainsApiUser('student');

    $includedOwner = userDomainsApiUser('teacher');
    $removedEnrollmentOwner = userDomainsApiUser('teacher');
    $deletedPlanOwner = userDomainsApiUser('teacher');
    $foreignOwner = userDomainsApiUser('teacher');

    $includedDomainId = userDomainsApiDomainId($includedOwner, 'group.teacher');
    $removedEnrollmentDomainId = userDomainsApiDomainId($removedEnrollmentOwner, 'group.teacher');
    $deletedPlanDomainId = userDomainsApiDomainId($deletedPlanOwner, 'group.teacher');
    $foreignDomainId = userDomainsApiDomainId($foreignOwner, 'group.teacher');

    $includedPlan = userDomainsApiCreatePlan($includedDomainId, $includedOwner->id, 101);
    userDomainsApiEnroll($includedPlan, $student->id);

    $removedEnrollmentPlan = userDomainsApiCreatePlan(
        $removedEnrollmentDomainId,
        $removedEnrollmentOwner->id,
        102,
    );
    $removedEnrollment = userDomainsApiEnroll($removedEnrollmentPlan, $student->id);
    DB::table('plane_schedules_users')
        ->where('id', $removedEnrollment)
        ->update(['deleted_at' => now()]);

    $deletedPlan = userDomainsApiCreatePlan($deletedPlanDomainId, $deletedPlanOwner->id, 103);
    userDomainsApiEnroll($deletedPlan, $student->id);
    DB::table('plane_schedules')
        ->where('id', $deletedPlan)
        ->update(['deleted_at' => now()]);

    $foreignPlan = userDomainsApiCreatePlan($foreignDomainId, $foreignOwner->id, 104);
    userDomainsApiEnroll($foreignPlan, $otherStudent->id);

    Sanctum::actingAs($student);

    $response = $this->getJson('/api/learn-domains/my')
        ->assertOk()
        ->assertJsonPath('personal.type', 'personal')
        ->assertJsonPath('teacher', null)
        ->assertJsonCount(1, 'enrolled')
        ->assertJsonPath('enrolled.0.id', $includedDomainId)
        ->assertJsonPath('enrolled.0.user_id', $includedOwner->id)
        ->assertJsonPath('enrolled.0.type', 'group.teacher');

    expect(array_column($response->json('enrolled'), 'id'))
        ->not->toContain($removedEnrollmentDomainId)
        ->not->toContain($deletedPlanDomainId)
        ->not->toContain($foreignDomainId);
});

it('отдаёт title teacher-домена в enrolled как ФИО, город и страну преподавателя', function () {
    $student = userDomainsApiUser('student');
    $teacher = userDomainsApiUser('teacher');

    $country = Country::create([
        'iso2' => 'CN',
        'iso3' => 'CHN',
        'is_active' => true,
    ]);
    CountryTranslation::create([
        'country_id' => $country->id,
        'locale' => 'ru',
        'name' => 'Китай',
    ]);

    userDomainsApiSetProfile($teacher, [
        'last_name' => 'Бурова',
        'first_name' => 'Ева',
        'middle_name' => 'Изабеллаовна',
        'city' => ['name' => 'Пекин'],
        'country_id' => $country->id,
    ]);

    $domainId = userDomainsApiDomainId($teacher, 'group.teacher');
    $planId = userDomainsApiCreatePlan($domainId, $teacher->id, 201);
    userDomainsApiEnroll($planId, $student->id);

    Sanctum::actingAs($student);

    $this->getJson('/api/learn-domains/my')
        ->assertOk()
        ->assertJsonCount(1, 'enrolled')
        ->assertJsonPath('enrolled.0.id', $domainId)
        ->assertJsonPath('enrolled.0.title', 'Бурова Ева Изабеллаовна, Пекин, Китай');
});

it('в title teacher-домена пропускает незаполненные город и страну', function () {
    $student = userDomainsApiUser('student');
    $teacher = userDomainsApiUser('teacher');

    userDomainsApiSetProfile($teacher, [
        'last_name' => 'Иванов',
        'first_name' => 'Иван',
        'middle_name' => 'Иванович',
    ]);

    $domainId = userDomainsApiDomainId($teacher, 'group.teacher');
    $planId = userDomainsApiCreatePlan($domainId, $teacher->id, 202);
    userDomainsApiEnroll($planId, $student->id);

    Sanctum::actingAs($student);

    $this->getJson('/api/learn-domains/my')
        ->assertOk()
        ->assertJsonPath('enrolled.0.title', 'Иванов Иван Иванович');
});
