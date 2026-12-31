<?php

declare(strict_types=1);

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Scheduling\Services\DomainScheduleCalculator;
use App\Application\Shared\Clock;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId as DomainUserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Entities\PlaneScheduleUser;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Models\Learn;
use App\Models\LearnDomain;
use App\Models\LearnGrade;
use App\Models\LearnStatus;
use App\Models\Lesson;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Fakes\FakeCourseCatalog;
use Tests\Support\FrozenClock;

uses(RefreshDatabase::class);

/**
 * Создать прохождение-занятие для теста ленты.
 */
function studentLearnsCreateLearn(
    User $student,
    Lesson $lesson,
    LearnDomain $domain,
    PlaneSchedule $plan,
    DateTimeImmutable $start,
    string $status,
    ?DateTimeImmutable $statusDate = null,
): Learn {
    return Learn::query()->create([
        'user_id' => $student->id,
        'lesson_id' => $lesson->id,
        'learn_domain_id' => $domain->id,
        'plane_schedule_id' => $plan->id()?->value,
        'status' => $status,
        'status_date' => $statusDate ?? $start,
        'schedule_date' => $start,
        'started_at' => $status === 'in_progress' ? $start : null,
        'archived_at' => null,
    ]);
}

function studentLearnsCreateStatus(Learn $learn, string $status, DateTimeImmutable $statusDate): void
{
    LearnStatus::query()->create([
        'learn_id' => $learn->id,
        'lesson_id' => $learn->lesson_id,
        'status' => $status,
        'status_date' => $statusDate,
    ]);
}

function studentLearnsCreateGrade(Learn $learn, ?float $preGrade, ?float $grade): void
{
    LearnGrade::query()->create([
        'learn_id' => $learn->id,
        'status' => $grade !== null ? 'graded' : 'pre_graded',
        'pre_grade' => $preGrade,
        'grade' => $grade,
    ]);
}

it('отдаёт четыре набора занятий ученика с ограничением и сортировкой', function () {
    $setupNow = new DateTimeImmutable('2026-12-31 00:00:00 UTC');
    $this->app->instance(Clock::class, new FrozenClock($setupNow));

    $catalog = new FakeCourseCatalog;
    $catalog->addCourse(42, range(101, 130));
    $this->app->instance(CourseCatalogPortInterface::class, $catalog);

    $student = User::factory()->create();
    $teacher = User::factory()->create();

    $personal = LearnDomain::query()
        ->where('user_id', $student->id)
        ->where('type', 'personal')
        ->firstOrFail();
    $personal->update(['timezone' => 'Europe/Moscow']);

    $plan = app(PlaneScheduleRepositoryInterface::class)->save(PlaneSchedule::create(
        userId: new DomainUserId($student->id),
        teacherId: null,
        dateFrom: new DateTimeImmutable('2026-12-31 00:00:00 UTC'),
        duration: 30,
        dateTo: new DateTimeImmutable('2027-03-01 00:00:00 UTC'),
        object: PlanObject::course(42),
        learnDomainId: new LearnDomainId($personal->id),
        rules: PlanRules::none(),
        now: new DateTimeImmutable('2026-12-31 00:00:00 UTC'),
    ));

    app(PlaneScheduleUserRepositoryInterface::class)->save(
        PlaneScheduleUser::enroll(
            $plan->id(),
            new DomainUserId($student->id),
            new DomainUserId($student->id),
            new DateTimeImmutable('2026-12-31 00:00:00 UTC'),
        ),
    );

    $domain = app(LearnDomainRepositoryInterface::class)->findById(
        new LearnDomainId($personal->id),
    );

    $occurrences = app(DomainScheduleCalculator::class)
        ->planForPlan($domain, $plan)
        ->occurrences();

    expect($occurrences)->toHaveCount(30);

    $nowOccurrence = $occurrences[4];
    $now = $nowOccurrence->interval->start->modify('+15 minutes');
    $this->app->instance(Clock::class, new FrozenClock($now));
    app()->setLocale('ru');

    $lessons = [];
    foreach (range(0, 15) as $index) {
        $lessons[$index] = Lesson::query()->create([
            'user_id' => $teacher->id,
            'title' => 'Урок '.$occurrences[$index]->lessonId,
            'locale' => 'ru',
            'published' => true,
        ]);
    }

    // Просроченные: обычное scheduled и начатое, но не завершённое.
    $outdatedScheduled = studentLearnsCreateLearn(
        $student,
        $lessons[0],
        $personal,
        $plan,
        $occurrences[0]->interval->start,
        'scheduled',
    );
    $outdatedInProgress = studentLearnsCreateLearn(
        $student,
        $lessons[3],
        $personal,
        $plan,
        $occurrences[3]->interval->start,
        'in_progress',
    );

    // Оценки/сданные: sorted by learn_statuses.status_date, свежие первее.
    $done = studentLearnsCreateLearn(
        $student,
        $lessons[1],
        $personal,
        $plan,
        $occurrences[1]->interval->start,
        'done',
        $now->modify('-2 hours'),
    );
    studentLearnsCreateStatus($done, 'done', $now->modify('-2 hours'));
    studentLearnsCreateGrade($done, 0.4, null);

    $graded = studentLearnsCreateLearn(
        $student,
        $lessons[2],
        $personal,
        $plan,
        $occurrences[2]->interval->start,
        'graded',
        $now->modify('-10 minutes'),
    );
    studentLearnsCreateStatus($graded, 'graded', $now->modify('-10 minutes'));
    studentLearnsCreateGrade($graded, 0.6, 0.8);

    // Идёт прямо сейчас (плановый интервал покрывает now).
    $current = studentLearnsCreateLearn(
        $student,
        $lessons[4],
        $personal,
        $plan,
        $nowOccurrence->interval->start,
        'scheduled',
    );

    // Другой ученик того же плана не должен попадать в ленту.
    $otherStudent = User::factory()->create();
    app(PlaneScheduleUserRepositoryInterface::class)->save(
        PlaneScheduleUser::enroll(
            $plan->id(),
            new DomainUserId($otherStudent->id),
            new DomainUserId($student->id),
            $now,
        ),
    );
    studentLearnsCreateLearn(
        $otherStudent,
        $lessons[4],
        $personal,
        $plan,
        $nowOccurrence->interval->start,
        'scheduled',
    );

    // 11 будущих занятий: в incoming должны попасть только 10 ближайших.
    $incomingIds = [];
    foreach (range(5, 15) as $index) {
        $incomingIds[] = studentLearnsCreateLearn(
            $student,
            $lessons[$index],
            $personal,
            $plan,
            $occurrences[$index]->interval->start,
            'scheduled',
        )->id;
    }

    $expectedNowRelative = CarbonImmutable::instance($nowOccurrence->interval->start)
        ->locale('ru')
        ->diffForHumans($now, [
            'syntax' => CarbonInterface::DIFF_RELATIVE_TO_NOW,
            'parts' => 1,
        ]);
    $expectedIncomingRelative = CarbonImmutable::instance($occurrences[5]->interval->start)
        ->locale('ru')
        ->diffForHumans($now, [
            'syntax' => CarbonInterface::DIFF_RELATIVE_TO_NOW,
            'parts' => 1,
        ]);

    Sanctum::actingAs($student);

    $response = $this->withHeader('Accept-Language', 'ru')
        ->getJson('/api/schedule/today');

    $response->assertOk()
        ->assertJsonCount(10, 'learns.incoming')
        ->assertJsonCount(10, 'learns.outdated')
        ->assertJsonCount(2, 'learns.grades')
        ->assertJsonCount(1, 'learns.now')
        ->assertJsonPath('learns.outdated.0.id', $current->id)
        ->assertJsonPath('learns.now.0.id', $current->id)
        ->assertJsonPath('learns.now.0.relative_time', $expectedNowRelative)
        ->assertJsonPath('learns.incoming.0.id', $incomingIds[0])
        ->assertJsonPath('learns.incoming.0.relative_time', $expectedIncomingRelative)
        ->assertJsonPath('learns.incoming.9.id', $incomingIds[9])
        ->assertJsonPath('learns.grades.0.id', $graded->id)
        ->assertJsonPath('learns.grades.0.grade', 0.8)
        ->assertJsonPath('learns.grades.0.pre_grade', 0.6)
        ->assertJsonPath('learns.grades.1.id', $done->id)
        ->assertJsonPath('learns.grades.1.grade', null)
        ->assertJsonPath('learns.grades.1.pre_grade', 0.4)
        ->assertJsonPath('learns.incoming.0.grade', null)
        ->assertJsonPath('learns.incoming.0.pre_grade', null)
        ->assertJsonPath('current_time', 'четверг, 31 декабря 2026 г.');

    $outdatedIds = array_column($response->json('learns.outdated'), 'id');

    expect($outdatedIds)
        ->toContain($outdatedScheduled->id, $outdatedInProgress->id)
        ->not->toContain($done->id, $graded->id);
});

it('считает current_time в таймзоне личного домена, включает все learns до done в outdated и не показывает занятия без записи', function () {
    $now = new DateTimeImmutable('2026-12-31 22:30:00 UTC');
    $this->app->instance(Clock::class, new FrozenClock($now));

    $student = User::factory()->create();
    $other = User::factory()->create();

    $personal = LearnDomain::query()
        ->where('user_id', $student->id)
        ->where('type', 'personal')
        ->firstOrFail();
    $personal->update(['timezone' => 'Asia/Vladivostok']);

    $otherDomain = LearnDomain::query()
        ->where('user_id', $other->id)
        ->where('type', 'personal')
        ->firstOrFail();

    $lesson = Lesson::query()->create([
        'user_id' => $other->id,
        'title' => 'Чужой курс',
        'locale' => 'ru',
        'published' => true,
    ]);

    $plan = app(PlaneScheduleRepositoryInterface::class)->save(PlaneSchedule::create(
        userId: new DomainUserId($other->id),
        teacherId: null,
        dateFrom: new DateTimeImmutable('2026-12-31 00:00:00 UTC'),
        duration: 1,
        dateTo: new DateTimeImmutable('2027-03-01 00:00:00 UTC'),
        object: PlanObject::course(99),
        learnDomainId: new LearnDomainId($otherDomain->id),
        rules: PlanRules::none(),
        now: $now,
    ));

    // У студента нет записи на этот план — занятие не должно попасть в ленту.
    Learn::query()->create([
        'user_id' => $student->id,
        'lesson_id' => $lesson->id,
        'learn_domain_id' => $otherDomain->id,
        'plane_schedule_id' => $plan->id()?->value,
        'status' => 'scheduled',
        'status_date' => $now,
        'schedule_date' => $now->modify('+1 hour'),
    ]);

    // Свой активный план студента: в outdated попадают все learns до done,
    // включая in_progress в будущем и created без schedule_date.
    $futureLesson = Lesson::query()->create([
        'user_id' => $other->id,
        'title' => 'Будущее in_progress',
        'locale' => 'ru',
        'published' => true,
    ]);
    $createdLesson = Lesson::query()->create([
        'user_id' => $other->id,
        'title' => 'Назначенное задание',
        'locale' => 'ru',
        'published' => true,
    ]);

    $studentPlan = app(PlaneScheduleRepositoryInterface::class)->save(PlaneSchedule::create(
        userId: new DomainUserId($student->id),
        teacherId: null,
        dateFrom: new DateTimeImmutable('2026-12-31 00:00:00 UTC'),
        duration: 2,
        dateTo: new DateTimeImmutable('2027-03-01 00:00:00 UTC'),
        object: PlanObject::course(77),
        learnDomainId: new LearnDomainId($personal->id),
        rules: PlanRules::none(),
        now: $now,
    ));

    app(PlaneScheduleUserRepositoryInterface::class)->save(
        PlaneScheduleUser::enroll(
            $studentPlan->id(),
            new DomainUserId($student->id),
            new DomainUserId($student->id),
            $now,
        ),
    );

    $futureInProgress = studentLearnsCreateLearn(
        $student,
        $futureLesson,
        $personal,
        $studentPlan,
        $now->modify('+1 day'),
        'in_progress',
    );

    $created = Learn::query()->create([
        'user_id' => $student->id,
        'lesson_id' => $createdLesson->id,
        'learn_domain_id' => $personal->id,
        'plane_schedule_id' => $studentPlan->id()?->value,
        'status' => 'created',
        'status_date' => $now,
        'schedule_date' => null,
        'started_at' => null,
    ]);

    Sanctum::actingAs($student);

    $response = $this->withHeader('Accept-Language', 'ru')
        ->getJson('/api/schedule/today');

    $response->assertOk()
        ->assertJsonCount(0, 'learns.incoming')
        ->assertJsonCount(2, 'learns.outdated')
        ->assertJsonCount(0, 'learns.grades')
        ->assertJsonCount(0, 'learns.now')
        ->assertJsonPath('current_time', 'пятница, 1 января 2027 г.');

    $outdated = collect($response->json('learns.outdated'))->keyBy('id');

    expect($outdated->keys()->all())->toContain($futureInProgress->id, $created->id)
        ->and($outdated[$created->id]['schedule_date'])->toBeNull()
        ->and($outdated[$created->id]['local_date'])->toBeNull()
        ->and($outdated[$created->id]['start_local'])->toBeNull()
        ->and($outdated[$created->id]['relative_time'])->toBe('сейчас');
});

it('гость не может получить ленту занятий', function () {
    $this->getJson('/api/schedule/today')->assertUnauthorized();
});
