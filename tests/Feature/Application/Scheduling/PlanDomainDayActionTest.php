<?php

declare(strict_types=1);

use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use Tests\Support\SchedulingScene;

it('планирует learns на текущий локальный день и ставит маркер', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $scene->clock->setNow(new DateTimeImmutable('2026-12-21 10:00:00 UTC'));

    $result = $scene->planDayAction()->execute($domain->id());
    $learns = $scene->learns->all();
    $saved = $scene->domains->findById($domain->id());

    expect($result->daysProcessed)->toBe(1)
        ->and($learns)->toHaveCount(2)
        ->and(array_map(static fn ($learn): int => $learn->lessonId()->value, $learns))
        ->toBe([101, 102])
        ->and($saved->scheduledDate()?->getTimestamp())->toBe($scene->clock->now()->getTimestamp());
});

it('повторный запуск в тот же локальный день не создаёт дублей', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $scene->clock->setNow(new DateTimeImmutable('2026-12-21 10:00:00 UTC'));
    $scene->planDayAction()->execute($domain->id());
    $second = $scene->planDayAction()->execute($domain->id());

    expect($second->daysProcessed)->toBe(0)
        ->and($scene->learns->all())->toHaveCount(2)
        ->and($scene->learns->scheduleCalls)->toBe(2);
});

it('догоняет пропущенные локальные дни после отметки', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, range(101, 106));

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_day' => 4],
        ]),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $scene->clock->setNow(new DateTimeImmutable('2026-12-21 10:00:00 UTC'));
    $scene->planDayAction()->execute($domain->id());

    $scene->clock->setNow(new DateTimeImmutable('2026-12-23 10:00:00 UTC'));
    $result = $scene->planDayAction()->execute($domain->id());

    $learns = $scene->learns->all();
    $moscow = new DateTimeZone('Europe/Moscow');

    expect($result->daysProcessed)->toBe(2)
        ->and($learns)->toHaveCount(6)
        ->and($learns[4]->lessonId()->value)->toBe(105)
        ->and($learns[4]->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-22 08:00')
        ->and($learns[5]->scheduleDate()?->value->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-22 09:00');
});

it('не ставит маркер, если планирование упало', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $scene->clock->setNow(new DateTimeImmutable('2026-12-21 10:00:00 UTC'));
    $scene->learns->failOnNextSchedule = true;

    expect(fn () => $scene->planDayAction()->execute($domain->id()))
        ->toThrow(RuntimeException::class);

    expect($scene->domains->findById($domain->id())->scheduledDate())->toBeNull()
        ->and($scene->transaction->rolledBack)->toBeTrue();
});
