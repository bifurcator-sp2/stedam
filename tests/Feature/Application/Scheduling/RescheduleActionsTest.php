<?php

declare(strict_types=1);

use App\Domain\Learn\ValueObjects\LearnQuestions;
use App\Domain\Learn\ValueObjects\SnapshotHash;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use Tests\Support\SchedulingScene;

it('сдвигает начало плана и переносит scheduled learns с уведомлением', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);
    $scene->access->parents[9] = [77];

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-17 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $shifted = $scene->shiftAction()->execute(
        new UserId(5),
        $plan->id(),
        $scene->moscow('2026-12-21 00:00:00'),
    );

    $moscow = new DateTimeZone('Europe/Moscow');
    $learns = $scene->learns->all();

    expect($shifted->dateFrom()->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 00:00')
        ->and($shifted->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 10:00')
        ->and($learns[0]->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 08:00')
        ->and($learns[1]->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 09:00')
        ->and($scene->learns->rescheduleCalls)->toBe(2)
        ->and($scene->notifications->recipientsOfType('PlaneScheduleChanged'))
        ->toBe([5, 9, 77])
        ->and($scene->notifications->payloadsOfType('PlaneScheduleChanged'))->toHaveCount(1);
});

it('не сдвигает начало, если по плану уже есть начатый Learn', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-17 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $learn = $scene->learns->all()[0];
    $learn->start(
        SnapshotHash::fromContent('snapshot'),
        LearnQuestions::empty(),
        $scene->clock->now(),
    );

    expect(fn () => $scene->shiftAction()->execute(
        new UserId(5),
        $plan->id(),
        $scene->moscow('2026-12-21 00:00:00'),
    ))->toThrow(InvalidPlan::class);

    $unchanged = $scene->plans->findById($plan->id());
    expect($unchanged->dateFrom()->getTimestamp())->toBe($plan->dateFrom()->getTimestamp())
        ->and($scene->notifications->sent)->toBe([]);
});

it('меняет правила плана: переносит scheduled, не трогает начатые, уведомляет', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-09 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $learns = $scene->learns->all();
    $learns[1]->start(
        SnapshotHash::fromContent('snapshot'),
        LearnQuestions::empty(),
        $scene->clock->now(),
    );

    $updated = $scene->changeRulesAction()->execute(
        new UserId(5),
        $plan->id(),
        PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_day' => 1],
        ]),
    );

    $moscow = new DateTimeZone('Europe/Moscow');
    $learns = $scene->learns->all();

    expect($updated->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-11 09:00')
        ->and($learns[0]->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-09 08:00')
        ->and($learns[1]->status()->value)->toBe('in_progress')
        ->and($learns[1]->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-09 09:00')
        ->and($learns[2]->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-11 08:00')
        ->and($scene->learns->rescheduleCalls)->toBe(1)
        ->and($scene->notifications->payloadsOfType('PlaneScheduleChanged'))->toHaveCount(1);
});

it('меняет правило домена и перепланирует learns', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-09 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $changed = $scene->updateRuleAction()->execute(
        new UserId(5),
        $domain->id(),
        ScheduleRules::fromArray([
            'version' => 1,
            'limits' => ['max_minutes_per_day' => 120],
        ]),
    );

    $moscow = new DateTimeZone('Europe/Moscow');
    $updated = $scene->plans->findById($plan->id());
    $learns = $scene->learns->all();

    expect($changed)->toBe([$plan->id()->value])
        ->and($updated->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-10 09:00')
        ->and($learns[2]->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-10 08:00')
        ->and($scene->notifications->payloadsOfType('PlaneScheduleChanged'))->toHaveCount(1);
});

it('запрещает правилу домена превышать 720 минут и править чужой домен', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addPersonalDomain(9);

    expect(fn () => $scene->updateRuleAction()->execute(
        new UserId(9),
        $domain->id(),
        ScheduleRules::fromArray([
            'version' => 1,
            'limits' => ['max_minutes_per_day' => 721],
        ]),
    ))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => $scene->updateRuleAction()->execute(
        new UserId(8),
        $domain->id(),
        ScheduleRules::defaultForDomain(720),
    ))->toThrow(ScheduleAccessDenied::class);
});

it('пересчитывает домен при добавлении weeklyRhythm существующему плану', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);
    $scene->addCourse(20, [201]);

    $first = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
    );
    $second = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-21 08:00:00'),
    );

    $updated = $scene->changeRulesAction()->execute(
        new UserId(5),
        $second->id(),
        PlanRules::fromArray([
            'version' => 1,
            'weeklyRhythm' => ['MO' => [1]],
        ]),
    );

    $moscow = new DateTimeZone('Europe/Moscow');
    $schedules = $scene->calculator->planAll($domain);

    $starts = static fn ($planned): array => array_map(
        static fn ($occurrence): string => $occurrence->interval->start
            ->setTimezone($moscow)
            ->format('Y-m-d H:i'),
        $planned->occurrences(),
    );

    // После добавления ритма второй план забирает 08:00, а первый
    // пересчитывается на 09:00–11:00.
    expect($starts($schedules[$updated->id()->value]))->toBe(['2026-12-21 08:00'])
        ->and($starts($schedules[$first->id()->value]))->toBe([
            '2026-12-21 09:00',
            '2026-12-21 10:00',
        ])
        ->and($updated->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 09:00')
        ->and($scene->plans->findById($first->id())?->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 11:00');
});
