<?php

declare(strict_types=1);

use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use Tests\Support\SchedulingScene;

it('учитель создаёт план в своём групповом домене и получает date_to', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-17 00:00:00'),
    );

    $moscow = new DateTimeZone('Europe/Moscow');

    expect($plan->id())->not->toBeNull()
        ->and($plan->userId()->value)->toBe(5)
        ->and($plan->teacherId()?->value)->toBe(5)
        ->and($plan->duration())->toBe(3)
        ->and($plan->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))->toBe('2026-12-17 11:00')
        ->and($scene->enrollments->enrollments)->toBe([])
        ->and($scene->learns->all())->toBe([])
        ->and($scene->transaction->calls)->toBe(1);
});

it('self-enrollment создаёт personal-план, запись ученика и первый Learn', function () {
    $scene = new SchedulingScene();
    $personal = $scene->addPersonalDomain(9);
    $scene->addCourse(10, [101, 102, 103]);

    $plan = $scene->selfEnrollAction()->execute(
        new UserId(9),
        10,
        $scene->moscow('2026-12-21 00:00:00'),
    );

    $enrollments = array_values($scene->enrollments->enrollments);
    $learns = $scene->learns->all();
    $learn = $learns[0];
    $moscow = new DateTimeZone('Europe/Moscow');

    expect($plan->userId()->value)->toBe(9)
        ->and($plan->teacherId())->toBeNull()
        ->and($enrollments)->toHaveCount(1)
        ->and($enrollments[0]->userId()->value)->toBe(9)
        ->and($enrollments[0]->schedulerId()->value)->toBe(9)
        ->and($learns)->toHaveCount(1)
        ->and($learn->status())->toBe(LearnStatus::Scheduled)
        ->and($learn->lessonId()->value)->toBe(101)
        ->and($learn->learnDomainId())->toBe($personal->id()->value)
        ->and($learn->planeScheduleId())->toBe($plan->id()->value)
        ->and($learn->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 08:00');
});

it('self-enrollment платформенного курса ставит teacher_id автора курса', function () {
    $scene = new SchedulingScene();
    $scene->addPersonalDomain(9);
    $scene->addCourse(10, [101, 102], platform: true, userId: 5);

    $plan = $scene->selfEnrollAction()->execute(
        new UserId(9),
        10,
        $scene->moscow('2026-12-21 00:00:00'),
    );

    expect($plan->userId()->value)->toBe(9)
        ->and($plan->teacherId()?->value)->toBe(5);
});

it('групповой план платформенного курса ставит teacher_id автора курса', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102], platform: true, userId: 7);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );

    expect($plan->userId()->value)->toBe(5)
        ->and($plan->teacherId()?->value)->toBe(7);
});

it('self-enrollment платформенного курса разрешает сегодня и запрещает вчера', function () {
    $scene = new SchedulingScene();
    $scene->addPersonalDomain(9);
    $scene->addCourse(10, [101], platform: true, userId: 5);

    // Вчерашняя дата относительно локального дня домена запрещена.
    expect(fn () => $scene->selfEnrollAction()->execute(
        new UserId(9),
        10,
        $scene->moscow('2026-12-16 00:00:00'),
    ))->toThrow(InvalidPlan::class);

    expect($scene->plans->plans)->toBe([]);

    // Сегодняшняя дата допустима, даже если текущий момент уже прошёл.
    $plan = $scene->selfEnrollAction()->execute(
        new UserId(9),
        10,
        $scene->moscow('2026-12-17 00:00:00'),
    );

    expect($plan->userId()->value)->toBe(9)
        ->and(count($scene->plans->plans))->toBe(1);
});

it('self-enrollment платформенного курса сегодня возможно без свободных слотов на сегодня', function () {
    $scene = new SchedulingScene();
    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            [
                'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
                'windows' => [['from' => '08:00', 'to' => '14:00']],
            ],
        ],
        'limits' => ['max_lessons_per_day' => 6],
        'availability_mode' => 'windows',
        'periodical' => ['enabled' => false],
    ]);
    $personal = $scene->domains->add(LearnDomain::createPersonal(
        new UserId(9),
        new DomainTitle('Личное обучение'),
        new Timezone('Europe/Moscow'),
        $scene->clock->now(),
        $rules,
    ));
    $scene->addCourse(20, [201, 202, 203, 204, 205, 206]);
    $scene->addCourse(10, [101], platform: true, userId: 5);

    // Первый план занимает все 6 слотов личного домена на сегодня.
    $scene->createPlanAction()->execute(
        new UserId(9),
        $personal->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-17 00:00:00'),
    );

    $plan = $scene->selfEnrollAction()->execute(
        new UserId(9),
        10,
        $scene->moscow('2026-12-17 00:00:00'),
    );

    $moscow = new DateTimeZone('Europe/Moscow');
    $planId = $plan->id() ?? throw new LogicException('Saved plan must have an id');
    $learn = $scene->learns->listScheduledUnstarted($planId)[0];

    expect($plan->dateFrom()->setTimezone($moscow)->format('Y-m-d'))->toBe('2026-12-17')
        ->and($learn->lessonId()->value)->toBe(101)
        ->and($learn->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-18 08:00');
});

it('self-enrollment сам создаёт personal-домен и правило по умолчанию', function () {
    $scene = new SchedulingScene();
    $scene->addCourse(10, [101, 102, 103]);

    $plan = $scene->selfEnrollAction()->execute(
        new UserId(9),
        10,
        $scene->moscow('2026-12-21 00:00:00'),
    );

    $personal = $scene->domains->findPersonalByUser(new UserId(9));

    expect($personal)->not->toBeNull()
        ->and($personal->rules()->maxLessonsPerDay())->toBe(6)
        ->and($plan->learnDomainId()->value)->toBe($personal->id()->value)
        ->and(count($scene->learns->all()))->toBe(1);
});

it('запись в будущий групповой план идемпотентно создаёт первый Learn', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );

    $first = $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));
    $second = $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $moscow = new DateTimeZone('Europe/Moscow');
    $learn = $scene->learns->all()[0];

    expect($second->id()->equals($first->id()))->toBeTrue()
        ->and(count($scene->enrollments->enrollments))->toBe(1)
        ->and($scene->learns->all())->toHaveCount(1)
        ->and($scene->learns->scheduleCalls)->toBe(1)
        ->and($learn->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 08:00');
});

it('при записи в идущий курс выдаёт только первый блок, а не весь курс', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);

    $lessons = range(101, 115);
    $scene->addCourse(10, $lessons);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-16 00:00:00'),
    );

    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $learns = $scene->learns->all();

    expect($learns)->toHaveCount(1)
        ->and($learns[0]->lessonId()->value)->toBe(101)
        ->and($learns[0]->scheduleDate())->not->toBeNull();
});

it('задания не входят в длительность плана, но входят в первый блок', function () {
    $scene = new SchedulingScene();
    $personal = $scene->addPersonalDomain(9);
    $scene->addCourse(
        10,
        [100, 101, 102, 103],
        assignmentLessonIds: [100, 102],
    );

    $plan = $scene->selfEnrollAction()->execute(
        new UserId(9),
        10,
        $scene->moscow('2026-12-21 00:00:00'),
    );

    $learns = $scene->learns->all();
    $byLesson = [];
    foreach ($learns as $learn) {
        $byLesson[$learn->lessonId()->value] = $learn;
    }

    // Длительность — только два занятия (101 и 103), а не четыре урока.
    expect($plan->duration())->toBe(2)
        ->and($learns)->toHaveCount(2)
        ->and($byLesson[100]->status())->toBe(LearnStatus::Created)
        ->and($byLesson[100]->scheduleDate())->toBeNull()
        ->and($byLesson[100]->planeScheduleId())->toBe($plan->id()->value)
        ->and($byLesson[101]->status())->toBe(LearnStatus::Scheduled)
        ->and($scene->learns->assignCalls)->toBe(1)
        ->and($scene->learns->scheduleCalls)->toBe(1);
});

it('отдаёт слоты более раннему плану домена (приоритет по id)', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);
    $scene->addCourse(20, [201, 202, 203]);

    $first = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-17 00:00:00'),
    );
    $second = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-17 00:00:00'),
    );

    $moscow = new DateTimeZone('Europe/Moscow');

    // Первый план занял 08:00–10:00, второй начинает с 10:00.
    expect($first->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))->toBe('2026-12-17 10:00')
        ->and($second->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))->toBe('2026-12-17 13:00');
});

it('даёт ритмичному плану приоритет над более ранним неритмичным', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);
    $scene->addCourse(20, [201]);

    $first = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-17 00:00:00'),
    );

    $second = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-17 00:00:00'),
        rules: PlanRules::fromArray([
            'version' => 1,
            'weeklyRhythm' => ['TH' => [1]],
        ]),
    );

    $moscow = new DateTimeZone('Europe/Moscow');
    $savedFirst = $scene->plans->findById($first->id());
    $schedules = $scene->calculator->planAll($domain);

    $starts = static fn ($planned): array => array_map(
        static fn ($occurrence): string => $occurrence->interval->start
            ->setTimezone($moscow)
            ->format('Y-m-d H:i'),
        $planned->occurrences(),
    );

    // Четверг 17.12: ритмичный урок второго плана занимает 08:00, поэтому
    // более ранний неритмичный план уступает и идёт в 09:00–11:00.
    expect($starts($schedules[$second->id()->value]))->toBe(['2026-12-17 08:00'])
        ->and($starts($schedules[$first->id()->value]))->toBe([
            '2026-12-17 09:00',
            '2026-12-17 10:00',
        ])
        ->and($second->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-17 09:00')
        ->and($savedFirst?->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-17 11:00');
});

it('запрещает пересечение одинакового курса в одном домене', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103]);

    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-17 00:00:00'),
    );

    expect(fn () => $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-17 00:00:00'),
    ))->toThrow(InvalidPlan::class);

    expect(count($scene->plans->plans))->toBe(1);
});

it('не планирует неопубликованный курс', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(11, [1, 2], published: false);

    expect(fn () => $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(11),
        $scene->moscow('2026-12-17 00:00:00'),
    ))->toThrow(InvalidPlan::class);

    expect($scene->plans->plans)->toBe([])
        ->and($scene->transaction->calls)->toBe(0);
});

it('посторонний учитель не создаёт план в чужом домене', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103]);

    expect(fn () => $scene->createPlanAction()->execute(
        new UserId(8),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-17 00:00:00'),
    ))->toThrow(ScheduleAccessDenied::class);

    expect($scene->plans->plans)->toBe([]);
});

it('ученик не создаёт план в чужом personal-домене', function () {
    $scene = new SchedulingScene();
    $personal = $scene->addPersonalDomain(9);
    $scene->addCourse(10, [101, 102, 103]);

    expect(fn () => $scene->createPlanAction()->execute(
        new UserId(10),
        $personal->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-17 00:00:00'),
    ))->toThrow(ScheduleAccessDenied::class);

    expect($scene->plans->plans)->toBe([]);
});

it('формирует comments планировщика и при боевом расчёте плана', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        rules: PlanRules::fromArray([
            'version' => 1,
            'weeklyRhythm' => [
                'MO' => [3],
            ],
        ]),
    );

    $planned = $scene->calculator->planForPlan($domain, $plan);

    expect(implode(' ', $planned->comments()))
        ->toContain('Недельная ритмичность стартов агрегатов')
        ->toContain('Пн — 3');
});
