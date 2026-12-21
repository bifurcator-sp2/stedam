<?php

declare(strict_types=1);

use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use Tests\Support\SchedulingScene;

it('ручной урок одного курса вытесняет автоматический урок другого и сохраняет date_to', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $moscow = new DateTimeZone('Europe/Moscow');
    $scene->addCourse(10, [101, 102]);
    $scene->addCourse(20, [201, 202]);

    $planA = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
    );
    $planB = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-21 08:00:00'),
    );

    $rules = PlanRules::fromArray([
        'version' => 1,
        'manualSchedules' => [
            '20:1' => '2026-12-21T08:00:00+03:00',
        ],
    ]);

    $scene->changeRulesAction()->execute(new UserId(5), $planB->id(), $rules);

    $schedules = $scene->calculator->planAll($domain);
    $plannedA = $schedules[$planA->id()->value];
    $plannedB = $schedules[$planB->id()->value];

    $starts = static fn (array $occurrences): array => array_map(
        static fn ($occurrence): string => $occurrence->interval->start
            ->setTimezone($moscow)
            ->format('Y-m-d H:i'),
        $occurrences,
    );

    expect($starts($plannedA->occurrences()))
        ->toBe(['2026-12-21 09:00', '2026-12-21 10:00'])
        ->and($starts($plannedB->occurrences()))
        ->toBe(['2026-12-21 08:00', '2026-12-21 11:00'])
        ->and($plannedB->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 12:00');

    $savedA = $scene->plans->findById($planA->id());

    expect($savedA?->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 11:00');
});

it('учитывает manualSchedules при создании плана и пересчитывает существующий фон', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $moscow = new DateTimeZone('Europe/Moscow');
    $scene->addCourse(10, [101, 102]);
    $scene->addCourse(20, [201, 202]);

    $planA = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
    );

    $planB = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-21 08:00:00'),
        PlanRules::fromArray([
            'version' => 1,
            'manualSchedules' => [
                '20:1' => '2026-12-21T08:00:00+03:00',
            ],
        ]),
    );

    expect($planB->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 12:00');

    $savedA = $scene->plans->findById($planA->id());

    expect($savedA?->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 11:00');
});

it('ручная постановка перекрывает доступность домена, но сохраняет порядок уроков', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $moscow = new DateTimeZone('Europe/Moscow');
    $scene->addCourse(10, [101, 102, 103]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
    );

    $scene->changeRulesAction()->execute(
        new UserId(5),
        $plan->id(),
        PlanRules::fromArray([
            'version' => 1,
            'manualSchedules' => [
                '10:2' => '2026-12-27T18:00:00+03:00',
            ],
        ]),
    );

    $planned = $scene->calculator->planAll($domain)[$plan->id()->value];

    $starts = array_map(
        static fn ($occurrence): string => $occurrence->interval->start
            ->setTimezone($moscow)
            ->format('Y-m-d H:i'),
        $planned->occurrences(),
    );

    // Второй урок (воскресенье 18:00) стоит вне доступности домена.
    // Первый урок остаётся до него, а третий переносится после него,
    // чтобы естественный порядок уроков сохранился.
    expect($starts)->toBe([
        '2026-12-21 08:00',
        '2026-12-27 18:00',
        '2026-12-28 08:00',
    ])->and($planned->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-28 09:00');
});

it('переносит следующие уроки курса после ручного урока', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $moscow = new DateTimeZone('Europe/Moscow');
    $scene->addCourse(10, [101, 102, 103, 104]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
    );

    $scene->changeRulesAction()->execute(
        new UserId(5),
        $plan->id(),
        PlanRules::fromArray([
            'version' => 1,
            'aggregation' => ['size' => 2],
            'manualSchedules' => [
                '10:2' => '2026-12-24T09:00:00+03:00',
            ],
        ]),
    );

    $planned = $scene->calculator->planAll($domain)[$plan->id()->value];

    $starts = array_map(
        static fn ($occurrence): string => $occurrence->interval->start
            ->setTimezone($moscow)
            ->format('Y-m-d H:i'),
        $planned->occurrences(),
    );

    // Урок 1 — до ручного, уроки 3–4 — после ручного; блок не пересекает
    // ручную постановку.
    expect($starts)->toBe([
        '2026-12-21 08:00',
        '2026-12-24 09:00',
        '2026-12-24 10:00',
        '2026-12-24 11:00',
    ]);
});

it('запрещает ручные постановки, нарушающие порядок уроков', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
    );

    expect(fn () => $scene->changeRulesAction()->execute(
        new UserId(5),
        $plan->id(),
        PlanRules::fromArray([
            'version' => 1,
            'manualSchedules' => [
                '10:1' => '2026-12-21T12:00:00+03:00',
                '10:2' => '2026-12-21T10:00:00+03:00',
            ],
        ]),
    ))->toThrow(InvalidScheduleConstraint::class);
});

it('падает, если предыдущие уроки не помещаются до ручного урока', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
    );

    expect(fn () => $scene->changeRulesAction()->execute(
        new UserId(5),
        $plan->id(),
        PlanRules::fromArray([
            'version' => 1,
            'manualSchedules' => [
                '10:3' => '2026-12-21T09:00:00+03:00',
            ],
        ]),
    ))->toThrow(InvalidPlan::class);
});

it('запрещает две ручные постановки в один слот', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101]);
    $scene->addCourse(20, [201]);

    $planA = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
    );
    $planB = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-21 08:00:00'),
    );

    $scene->changeRulesAction()->execute(
        new UserId(5),
        $planA->id(),
        PlanRules::fromArray([
            'version' => 1,
            'manualSchedules' => [
                '10:1' => '2026-12-21T09:00:00+03:00',
            ],
        ]),
    );

    expect(fn () => $scene->changeRulesAction()->execute(
        new UserId(5),
        $planB->id(),
        PlanRules::fromArray([
            'version' => 1,
            'manualSchedules' => [
                '20:1' => '2026-12-21T09:00:00+03:00',
            ],
        ]),
    ))->toThrow(InvalidScheduleConstraint::class);
});

it('запрещает двум ручным урокам одного плана занимать один слот', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
    );

    expect(fn () => $scene->changeRulesAction()->execute(
        new UserId(5),
        $plan->id(),
        PlanRules::fromArray([
            'version' => 1,
            'manualSchedules' => [
                '10:1' => '2026-12-21T09:00:00+03:00',
                '10:2' => '2026-12-21T09:00:00+03:00',
            ],
        ]),
    ))->toThrow(InvalidScheduleConstraint::class);
});

it('отвергает ручные постановки до начала плана, несуществующего урока и чужого курса', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
    );

    expect(fn () => $scene->changeRulesAction()->execute(
        new UserId(5),
        $plan->id(),
        PlanRules::fromArray([
            'version' => 1,
            'manualSchedules' => [
                '10:1' => '2026-12-20T08:00:00+03:00',
            ],
        ]),
    ))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => $scene->changeRulesAction()->execute(
        new UserId(5),
        $plan->id(),
        PlanRules::fromArray([
            'version' => 1,
            'manualSchedules' => [
                '10:2' => '2026-12-22T08:00:00+03:00',
            ],
        ]),
    ))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => $scene->changeRulesAction()->execute(
        new UserId(5),
        $plan->id(),
        PlanRules::fromArray([
            'version' => 1,
            'manualSchedules' => [
                '11:1' => '2026-12-22T08:00:00+03:00',
            ],
        ]),
    ))->toThrow(InvalidScheduleConstraint::class);

    expect($scene->plans->findById($plan->id())?->rules()->manualSchedules()->isEmpty())
        ->toBeTrue();
});

it('не сдвигает остальные ритмичные уроки при ручном переносе', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $moscow = new DateTimeZone('Europe/Moscow');
    $scene->addCourse(10, [101, 102, 103, 104, 105, 106, 107, 108, 109, 110]);

    $baseRules = PlanRules::fromArray([
        'version' => 1,
        'limits' => [
            'max_lessons_per_day' => 3,
            'max_lessons_per_week' => 5,
        ],
        'aggregation' => ['size' => 2, 'min_days_between' => 1],
        'weeklyRhythm' => [
            'MO' => [3, 4],
            'WE' => [1, 2],
            'FR' => [1, 2],
        ],
    ]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2027-01-01 08:00:00'),
        rules: $baseRules,
    );

    $scene->changeRulesAction()->execute(
        new UserId(5),
        $plan->id(),
        PlanRules::fromArray([
            'version' => 1,
            'limits' => [
                'max_lessons_per_day' => 3,
                'max_lessons_per_week' => 5,
            ],
            'aggregation' => ['size' => 2, 'min_days_between' => 1],
            'weeklyRhythm' => [
                'MO' => [3, 4],
                'WE' => [1, 2],
                'FR' => [1, 2],
            ],
            'manualSchedules' => [
                '10:5' => '2027-01-04T12:00:00+03:00',
                '10:6' => '2027-01-04T13:00:00+03:00',
            ],
        ]),
    );

    $planned = $scene->calculator->planAll($domain)[$plan->id()->value];

    $starts = array_map(
        static fn ($occurrence): string => $occurrence->interval->start
            ->setTimezone($moscow)
            ->format('Y-m-d H:i'),
        $planned->occurrences(),
    );

    // В понедельник остаются автоматические уроки 3–4 и добавляются
    // ручные 5–6 сверх лимита в 3 урока в день. Остальные ритмичные уроки
    // не сдвигаются: 7-й остаётся в пятницу, 8–9 — в следующий понедельник.
    expect($starts)->toBe([
        '2027-01-01 08:00',
        '2027-01-01 09:00',
        '2027-01-04 10:00',
        '2027-01-04 11:00',
        '2027-01-04 12:00',
        '2027-01-04 13:00',
        '2027-01-08 08:00',
        '2027-01-11 10:00',
        '2027-01-11 11:00',
        '2027-01-13 08:00',
    ])->and(implode(' ', $planned->comments()))
        ->toContain('ручной коррекцией автоматического расписания')
        ->toContain('заменяет только своё автоматическое вхождение');
});

it('при недельной ритмичности ручной урок добавляется, не убирая ритмичный урок дня', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $moscow = new DateTimeZone('Europe/Moscow');
    $scene->addCourse(10, [101, 102, 103, 104, 105, 106]);

    $baseRules = PlanRules::fromArray([
        'version' => 1,
        'weeklyRhythm' => [
            'MO' => [3, 4],
            'WE' => [1, 2],
            'FR' => [3],
        ],
    ]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 15:00:00'),
        rules: $baseRules,
    );

    $scene->changeRulesAction()->execute(
        new UserId(5),
        $plan->id(),
        PlanRules::fromArray([
            'version' => 1,
            'weeklyRhythm' => [
                'MO' => [3, 4],
                'WE' => [1, 2],
                'FR' => [3],
            ],
            'manualSchedules' => [
                '10:2' => '2026-12-25T11:00:00+03:00',
            ],
        ]),
    );

    $planned = $scene->calculator->planAll($domain)[$plan->id()->value];

    $byLessonNumber = [];
    foreach ($planned->occurrences() as $index => $occurrence) {
        $byLessonNumber[$index + 1] = $occurrence->interval->start
            ->setTimezone($moscow)
            ->format('Y-m-d H:i');
    }

    // Урок 2 перенесён в пятницу 11:00. Ритмичный урок 3 остаётся в пятницу
    // 10:00, а остальные автоматические уроки не сдвигаются. В исходном
    // месте урока 2 в среду остаётся свободный слот.
    expect($byLessonNumber)->toBe([
        1 => '2026-12-23 08:00',
        2 => '2026-12-25 11:00',
        3 => '2026-12-25 10:00',
        4 => '2026-12-28 10:00',
        5 => '2026-12-28 11:00',
        6 => '2026-12-30 08:00',
    ]);
});
