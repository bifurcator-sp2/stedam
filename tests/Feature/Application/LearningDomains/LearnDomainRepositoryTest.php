<?php

declare(strict_types=1);

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Domain\LearningDomains\Exceptions\DuplicateDomain;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Models\LearnDomain as LearnDomainModel;
use App\Models\PlaneSchedule as PlaneScheduleModel;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('создаёт personal-домен при создании пользователя', function () {
    $user = User::factory()->create();

    $domain = app(LearnDomainRepositoryInterface::class)
        ->findPersonalByUser(new UserId($user->id));

    expect($domain)->not->toBeNull()
        ->and($domain->type())->toBe(DomainType::Personal)
        ->and($domain->title()->value)->toBe(config('learning_domains.defaults.personal_title'))
        ->and($domain->rules()->maxMinutesPerDay())->toBe(720)
        ->and(DB::table('learn_domains')->where('id', $domain->id()->value)->value('rules'))->not->toBeNull();
});

it('создаёт group.teacher-домен при назначении роли teacher', function () {
    Role::create(['name' => 'teacher', 'guard_name' => 'web']);
    $user = User::factory()->create();
    $user->assignRole('teacher');

    $domain = app(LearnDomainRepositoryInterface::class)
        ->findTeacherGroupByUser(new UserId($user->id));

    expect($domain)->not->toBeNull()
        ->and($domain->type())->toBe(DomainType::GroupTeacher);
});

it('не даёт создать второй personal-домен и маппит конфликт в DuplicateDomain', function () {
    $user = User::factory()->create();

    expect(fn () => app(LearnDomainRepositoryInterface::class)->save(
        LearnDomain::createPersonal(
            new UserId($user->id),
            new DomainTitle('Ещё один'),
            new Timezone('UTC'),
            new DateTimeImmutable(),
        ),
    ))->toThrow(DuplicateDomain::class);
});

it('видит учебные планы домена, включая мягко удалённые', function () {
    $user = User::factory()->create();
    $domain = app(LearnDomainRepositoryInterface::class)
        ->findPersonalByUser(new UserId($user->id));

    $plan = PlaneScheduleModel::create([
        'user_id' => $user->id,
        'teacher_id' => null,
        'date_from' => now()->addDay(),
        'duration' => 1,
        'date_to' => now()->addDay()->addHour(),
        'object' => 'course',
        'object_id' => 1,
        'learn_domain_id' => $domain->id()->value,
        'rules' => [],
    ]);

    $repository = app(LearnDomainRepositoryInterface::class);
    expect($repository->hasPlaneSchedules($domain->id()))->toBeTrue();

    $plan->delete();
    expect($repository->hasPlaneSchedules($domain->id()))->toBeTrue();
});

it('бэкфилл создаёт домены существующим пользователям', function () {
    Role::create(['name' => 'teacher', 'guard_name' => 'web']);
    $student = User::factory()->create();
    $teacher = User::factory()->create();
    $teacher->assignRole('teacher');

    DB::table('learn_domains')->delete();

    $this->artisan('learn-domains:backfill')
        ->assertSuccessful();

    $studentDomain = app(LearnDomainRepositoryInterface::class)
        ->findPersonalByUser(new UserId($student->id));
    $teacherDomain = app(LearnDomainRepositoryInterface::class)
        ->findTeacherGroupByUser(new UserId($teacher->id));

    expect(LearnDomainModel::query()->where('user_id', $student->id)->where('type', DomainType::Personal->value)->exists())
        ->toBeTrue()
        ->and(LearnDomainModel::query()->where('user_id', $teacher->id)->where('type', DomainType::Personal->value)->exists())
        ->toBeTrue()
        ->and(LearnDomainModel::query()->where('user_id', $teacher->id)->where('type', DomainType::GroupTeacher->value)->exists())
        ->toBeTrue()
        ->and($studentDomain?->rules()->maxMinutesPerDay())->toBe(720)
        ->and($teacherDomain?->rules()->maxMinutesPerDay())->toBe(720);
});
