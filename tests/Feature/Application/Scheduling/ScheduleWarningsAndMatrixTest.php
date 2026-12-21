<?php

declare(strict_types=1);

use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use Tests\Support\SchedulingScene;

it('находит пересечение занятости ученика между доменами', function () {
    $scene = new SchedulingScene();

    $firstDomain = $scene->addTeacherDomain(5);
    $secondDomain = $scene->addTeacherDomain(6);
    $scene->addCourse(10, [101]);
    $scene->addCourse(20, [201]);

    $firstPlan = $scene->createPlanAction()->execute(
        new UserId(5),
        $firstDomain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-17 00:00:00'),
    );
    $secondPlan = $scene->createPlanAction()->execute(
        new UserId(6),
        $secondDomain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-17 00:00:00'),
    );

    $scene->enrollAction()->execute(new UserId(5), $firstPlan->id(), new UserId(9));
    $scene->enrollAction()->execute(new UserId(6), $secondPlan->id(), new UserId(9));

    $conflicts = $scene->detectAction()->forStudent(new UserId(9));

    expect($conflicts)->toHaveCount(1)
        ->and($conflicts[0]->resource->value)->toBe('student')
        ->and($conflicts[0]->resourceId)->toBe(9)
        ->and($conflicts[0]->first->planeScheduleId)->toBe($firstPlan->id()->value)
        ->and($conflicts[0]->second->planeScheduleId)->toBe($secondPlan->id()->value);
});

it('не находит пересечений при непересекающихся слотах', function () {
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

    expect($scene->detectAction()->forStudent(new UserId(9)))->toBe([]);
});

it('строит матрицу доменов на локальный день', function () {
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

    $matrix = $scene->matrixQuery()->execute(
        [$domain->id()],
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-21'),
    );

    $row = $matrix->domains[0];
    $day = $row->days[0];

    expect($row->id)->toBe($domain->id()->value)
        ->and($row->timezone)->toBe('Europe/Moscow')
        ->and($day->date->value)->toBe('2026-12-21')
        ->and($day->slots)->toHaveCount(2)
        ->and($day->slots[0]->startLocal)->toBe('08:00')
        ->and($day->slots[0]->entries[0]->lessonId)->toBe(101)
        ->and($day->slots[0]->entries[0]->studentIds)->toBe([9])
        ->and($day->slots[1]->startLocal)->toBe('09:00')
        ->and($day->slots[1]->entries[0]->lessonId)->toBe(102);
});

it('архивирует будущие scheduled learns при снятии ученика', function () {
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

    $archived = $scene->removeStudentAction()->execute(
        new UserId(5),
        $plan->id(),
        new UserId(9),
    );

    $learn = $scene->learns->all()[0];

    expect($archived)->toBe(1)
        ->and($learn->isArchived())->toBeTrue()
        ->and($scene->enrollments->findActive($plan->id(), new UserId(9)))->toBeNull();

    $scene->clock->setNow(new DateTimeImmutable('2026-12-21 10:00:00 UTC'));
    $scene->planDayAction()->execute($domain->id());

    expect($scene->learns->all())->toHaveCount(1);
});
