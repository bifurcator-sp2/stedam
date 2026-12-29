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
        $scene->moscow('2026-12-18 00:00:00'),
    );
    $secondPlan = $scene->createPlanAction()->execute(
        new UserId(6),
        $secondDomain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-18 00:00:00'),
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
        $scene->moscow('2026-12-18 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    expect($scene->detectAction()->forStudent(new UserId(9)))->toBe([]);
});

it('не считает пересечения в прошлом', function () {
    $scene = new SchedulingScene();

    $firstDomain = $scene->addTeacherDomain(5);
    $secondDomain = $scene->addTeacherDomain(6);
    $scene->addCourse(10, [101]);
    $scene->addCourse(20, [201]);

    $firstPlan = $scene->createPlanAction()->execute(
        new UserId(5),
        $firstDomain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-10 00:00:00'),
    );
    $secondPlan = $scene->createPlanAction()->execute(
        new UserId(6),
        $secondDomain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-10 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $firstPlan->id(), new UserId(9));
    $scene->enrollAction()->execute(new UserId(6), $secondPlan->id(), new UserId(9));

    expect($scene->detectAction()->forUser(new UserId(9)))->toBe([]);
});

it('не считает пересечения дальше месяца вперёд', function () {
    $scene = new SchedulingScene();

    $firstDomain = $scene->addTeacherDomain(5);
    $secondDomain = $scene->addTeacherDomain(6);
    $scene->addCourse(10, [101]);
    $scene->addCourse(20, [201]);

    $firstPlan = $scene->createPlanAction()->execute(
        new UserId(5),
        $firstDomain->id(),
        PlanObject::course(10),
        $scene->moscow('2027-01-20 00:00:00'),
    );
    $secondPlan = $scene->createPlanAction()->execute(
        new UserId(6),
        $secondDomain->id(),
        PlanObject::course(20),
        $scene->moscow('2027-01-20 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $firstPlan->id(), new UserId(9));
    $scene->enrollAction()->execute(new UserId(6), $secondPlan->id(), new UserId(9));

    expect($scene->detectAction()->forUser(new UserId(9)))->toBe([]);
});

it('сравнивает ученические и преподавательские пересечения одного пользователя', function () {
    $scene = new SchedulingScene();

    $teacherDomain = $scene->addTeacherDomain(5);
    $studyDomain = $scene->addTeacherDomain(6);
    $scene->addCourse(10, [101]);
    $scene->addCourse(20, [201]);

    $taught = $scene->createPlanAction()->execute(
        new UserId(5),
        $teacherDomain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-18 00:00:00'),
    );
    $studied = $scene->createPlanAction()->execute(
        new UserId(6),
        $studyDomain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-18 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(6), $studied->id(), new UserId(5));

    expect($scene->detectAction()->forStudent(new UserId(5)))->toBe([])
        ->and($scene->detectAction()->forTeacher(new UserId(5)))->toBe([]);

    $conflicts = $scene->detectAction()->forUser(new UserId(5));

    expect($conflicts)->toHaveCount(1)
        ->and($conflicts[0]->resource->value)->toBe('user')
        ->and($conflicts[0]->resourceId)->toBe(5)
        ->and($conflicts[0]->first->planeScheduleId)->toBe($taught->id()->value)
        ->and($conflicts[0]->second->planeScheduleId)->toBe($studied->id()->value);
});

it('уведомляет о новом пересечении между ролями пользователя', function () {
    $scene = new SchedulingScene();

    $teacherDomain = $scene->addTeacherDomain(5);
    $studyDomain = $scene->addTeacherDomain(6);
    $scene->addCourse(10, [101]);
    $scene->addCourse(20, [201]);

    $scene->createPlanAction()->execute(
        new UserId(5),
        $teacherDomain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-18 00:00:00'),
    );
    $studied = $scene->createPlanAction()->execute(
        new UserId(6),
        $studyDomain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-18 00:00:00'),
    );
    $scene->notifications->sent = [];

    $scene->enrollAction()->execute(new UserId(6), $studied->id(), new UserId(5));

    $payloads = $scene->notifications->payloadsOfType('ScheduleConflictsDetected');

    expect($payloads)->toHaveCount(1)
        ->and($payloads[0]['conflicts'][0]['resource'])->toBe('user')
        ->and($payloads[0]['conflicts'][0]['resource_id'])->toBe(5)
        ->and($scene->notifications->recipientsOfType('ScheduleConflictsDetected'))
            ->toContain(5, 6);
});

it('строит локализованный отчёт, запекает детализацию в personal-домен и уведомляет', function () {
    $scene = new SchedulingScene();
    app()->setLocale('ru');

    $firstDomain = $scene->addTeacherDomain(5, 'Школа A');
    $secondDomain = $scene->addTeacherDomain(6, 'Школа B');
    $scene->addCourse(10, [101]);
    $scene->addCourse(20, [201]);
    $scene->catalog->setCourseTitle(10, 'Математика');
    $scene->catalog->setCourseTitle(20, 'Физика');
    $scene->lessonReader->setSummary(101, title: 'Урок 1');
    $scene->lessonReader->setSummary(201, title: 'Урок 2');

    $firstPlan = $scene->createPlanAction()->execute(
        new UserId(5),
        $firstDomain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-18 00:00:00'),
    );
    $secondPlan = $scene->createPlanAction()->execute(
        new UserId(6),
        $secondDomain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-18 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $firstPlan->id(), new UserId(9));
    $scene->enrollAction()->execute(new UserId(6), $secondPlan->id(), new UserId(9));
    $scene->notifications->sent = [];

    $report = $scene->analyzeConflicts->execute(new UserId(9));

    expect($report->hasConflicts)->toBeTrue()
        ->and($report->message)->toBe('Найдено пересечений в расписании: 1.')
        ->and($report->report)->toContain('Математика')
        ->and($report->report)->toContain('Школа A')
        ->and($report->report)->toContain('Урок 1')
        ->and($report->report)->toContain('Физика')
        ->and($report->report)->toContain('Школа B')
        ->and($report->report)->toContain('Урок 2')
        ->and($report->conflicts)->toHaveCount(1)
        ->and($report->conflicts[0]['first']['domain']['title'])->toBe('Школа A')
        ->and($report->conflicts[0]['first']['course']['title'])->toBe('Математика')
        ->and($report->conflicts[0]['first']['lesson']['title'])->toBe('Урок 1')
        ->and($report->conflicts[0]['overlap']['start'])->not->toBeNull();

    $personal = $scene->domains->findPersonalByUser(new UserId(9));

    expect($personal)->not->toBeNull()
        ->and($personal->conflicts())->toBe($report->conflicts);

    $payloads = $scene->notifications->payloadsOfType('ScheduleConflictsReport');

    expect($payloads)->toHaveCount(1)
        ->and($payloads[0]['conflicts'])->toBe($report->conflicts);
});

it('возвращает сообщение об отсутствии пересечений и сохраняет пустой список', function () {
    $scene = new SchedulingScene();
    app()->setLocale('ru');

    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-18 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $report = $scene->analyzeConflicts->execute(new UserId(9));

    expect($report->hasConflicts)->toBeFalse()
        ->and($report->message)->toBe('Пересечений в расписании нет.')
        ->and($report->report)->toBe('')
        ->and($report->conflicts)->toBe([])
        ->and($scene->domains->findPersonalByUser(new UserId(9))?->conflicts())->toBe([])
        ->and($scene->notifications->payloadsOfType('ScheduleConflictsDetected'))->toBe([])
        ->and($scene->notifications->payloadsOfType('ScheduleConflictsReport'))->toBe([]);
});

it('пересчитывает конфликты при записи ученика на курс', function () {
    $scene = new SchedulingScene();

    $firstDomain = $scene->addTeacherDomain(5, 'Школа A');
    $secondDomain = $scene->addTeacherDomain(6, 'Школа B');
    $scene->addCourse(10, [101]);
    $scene->addCourse(20, [201]);

    $firstPlan = $scene->createPlanAction()->execute(
        new UserId(5),
        $firstDomain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-18 00:00:00'),
    );
    $secondPlan = $scene->createPlanAction()->execute(
        new UserId(6),
        $secondDomain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-18 00:00:00'),
    );

    $scene->enrollAction()->execute(new UserId(5), $firstPlan->id(), new UserId(9));
    $scene->notifications->sent = [];

    $scene->enrollAction()->execute(new UserId(6), $secondPlan->id(), new UserId(9));

    expect($scene->domains->findPersonalByUser(new UserId(9))?->conflicts())->toHaveCount(1)
        ->and($scene->notifications->payloadsOfType('ScheduleConflictsReport'))->toHaveCount(1);
});

it('пересчитывает конфликты при изменении расписания личного домена', function () {
    $scene = new SchedulingScene();

    $personal = $scene->addPersonalDomain(5);
    $teacherDomain = $scene->addTeacherDomain(6);
    $scene->addCourse(10, [101]);
    $scene->addCourse(20, [201]);

    $groupPlan = $scene->createPlanAction()->execute(
        new UserId(6),
        $teacherDomain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-18 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(6), $groupPlan->id(), new UserId(5));

    $scene->notifications->sent = [];
    $personalPlan = $scene->createPlanAction()->execute(
        new UserId(5),
        $personal->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-18 00:00:00'),
    );

    expect($scene->domains->findPersonalByUser(new UserId(5))?->conflicts())->toHaveCount(1)
        ->and($scene->notifications->payloadsOfType('ScheduleConflictsReport'))->toHaveCount(1);

    $scene->notifications->sent = [];
    $scene->deletePlanAction()->execute(new UserId(5), $personalPlan->id());

    expect($scene->domains->findPersonalByUser(new UserId(5))?->conflicts())->toBe([])
        ->and($scene->notifications->payloadsOfType('ScheduleConflictsReport'))->toBe([]);
});

it('пересчитывает конфликты при изменении правил личного домена', function () {
    $scene = new SchedulingScene();

    $personal = $scene->addPersonalDomain(5);
    $teacherDomain = $scene->addTeacherDomain(6);
    $scene->addCourse(10, [101]);
    $scene->addCourse(20, [201]);

    $groupPlan = $scene->createPlanAction()->execute(
        new UserId(6),
        $teacherDomain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-18 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(6), $groupPlan->id(), new UserId(5));
    $scene->createPlanAction()->execute(
        new UserId(5),
        $personal->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-18 00:00:00'),
    );

    $stored = $scene->domains->findPersonalByUser(new UserId(5));
    $scene->domains->save($stored->changeConflicts([], $scene->clock->now()));
    $scene->notifications->sent = [];

    $scene->updateRuleAction()->execute(
        new UserId(5),
        $personal->id(),
        $stored->rules(),
    );

    expect($scene->domains->findPersonalByUser(new UserId(5))?->conflicts())->toHaveCount(1)
        ->and($scene->notifications->payloadsOfType('ScheduleConflictsReport'))->toHaveCount(1);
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
