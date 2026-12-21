<?php

declare(strict_types=1);

use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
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
        ->and($personal->rules()->maxMinutesPerDay())->toBe(720)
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

it('догоняет все уроки идущего курса с date_from по сегодня', function () {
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

    $moscow = new DateTimeZone('Europe/Moscow');
    $learns = $scene->learns->all();

    // По умолчанию доступно 08:00–14:00 (6 слотов в день): 16.12 — 6 уроков,
    // 17.12 — 6 уроков; 18.12 (3 урока) ещё в будущем и не догоняется.
    expect($learns)->toHaveCount(12)
        ->and(array_map(static fn ($l): int => $l->lessonId()->value, $learns))
        ->toBe(array_slice($lessons, 0, 12))
        ->and($learns[0]->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-16 08:00')
        ->and($learns[5]->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-16 13:00')
        ->and($learns[6]->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-17 08:00')
        ->and($learns[11]->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-17 13:00');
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
