<?php

declare(strict_types=1);

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Jobs\Scheduling\AnalyzeUserScheduleConflictsJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

it('ставит задачи ученику и teacher_id по изменённому плану', function () {
    Queue::fake();

    $teacher = User::factory()->create();
    $student = User::factory()->create();

    $domain = app(LearnDomainRepositoryInterface::class)->save(
        LearnDomain::createTeacherGroup(
            new UserId($teacher->id),
            new DomainTitle('Группа'),
            new Timezone('UTC'),
            new DateTimeImmutable(),
        ),
    );

    $now = now();
    $planId = DB::table('plane_schedules')->insertGetId([
        'user_id' => $teacher->id,
        'teacher_id' => $teacher->id,
        'date_from' => $now->copy()->addDay(),
        'duration' => 1,
        'date_to' => $now->copy()->addDay()->addHour(),
        'object' => 'course',
        'object_id' => 1,
        'learn_domain_id' => $domain->id()->value,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    DB::table('plane_schedules_users')->insert([
        'plane_schedule_id' => $planId,
        'user_id' => $student->id,
        'scheduler_id' => $teacher->id,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $this->artisan('schedule:scan-conflicts', [
        '--since' => $now->copy()->subMinutes(5)->toIso8601String(),
    ])->assertSuccessful();

    Queue::assertPushed(AnalyzeUserScheduleConflictsJob::class, 2);
    Queue::assertPushed(
        AnalyzeUserScheduleConflictsJob::class,
        static fn (AnalyzeUserScheduleConflictsJob $job): bool => $job->userId === $teacher->id,
    );
    Queue::assertPushed(
        AnalyzeUserScheduleConflictsJob::class,
        static fn (AnalyzeUserScheduleConflictsJob $job): bool => $job->userId === $student->id,
    );
});

it('не повторяет задачи для уже обработанных изменений', function () {
    Queue::fake();

    $teacher = User::factory()->create();
    $student = User::factory()->create();

    $domain = app(LearnDomainRepositoryInterface::class)->save(
        LearnDomain::createTeacherGroup(
            new UserId($teacher->id),
            new DomainTitle('Группа'),
            new Timezone('UTC'),
            new DateTimeImmutable(),
        ),
    );

    $now = now();
    $planId = DB::table('plane_schedules')->insertGetId([
        'user_id' => $teacher->id,
        'teacher_id' => $teacher->id,
        'date_from' => $now->copy()->addDay(),
        'duration' => 1,
        'date_to' => $now->copy()->addDay()->addHour(),
        'object' => 'course',
        'object_id' => 1,
        'learn_domain_id' => $domain->id()->value,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    DB::table('plane_schedules_users')->insert([
        'plane_schedule_id' => $planId,
        'user_id' => $student->id,
        'scheduler_id' => $teacher->id,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $this->artisan('schedule:scan-conflicts', [
        '--since' => $now->copy()->subMinutes(5)->toIso8601String(),
    ])->assertSuccessful();

    $this->artisan('schedule:scan-conflicts')->assertSuccessful();

    expect(Queue::pushed(AnalyzeUserScheduleConflictsJob::class)->count())->toBe(2);
});
