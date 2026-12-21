<?php

declare(strict_types=1);

use App\Domain\LearningDomains\ValueObjects\UserId;
use Tests\Support\CourseFactory;
use Tests\Support\SchedulingScene;

it('пересчитывает completion и grade записи по learns своего плана', function () {
    $scene = new SchedulingScene();
    $scene->addPersonalDomain(9);
    $scene->addCourse(10, [101, 102, 103]);
    $scene->catalog->addCourseEntity(CourseFactory::withLessons(10, [101, 102, 103]));

    $plan = $scene->selfEnrollAction()->execute(
        new UserId(9),
        10,
        $scene->clock->now(),
    );
    $planId = $plan->id();

    $scene->learnProgress->setGrade($planId->value, 101, 1.0);
    $scene->learnProgress->setGrade($planId->value, 102, 0.5);
    $scene->learnProgress->setGrade($planId->value, 103, null);

    $progress = $scene->recalculateProgressAction()->execute($planId, new UserId(9));

    expect($progress)->not->toBeNull()
        ->and($progress->completion())->toBe(2 / 3)
        ->and($progress->grade())->toBe(0.75)
        // Пересчёт читает оценки строго в контексте плана и урока плана.
        ->and($scene->learnProgress->calls[0]['plane_schedule_id'])->toBe($planId->value)
        ->and($scene->learnProgress->calls[0]['student_id'])->toBe(9)
        ->and($scene->learnProgress->calls[0]['lesson_ids'])->toBe([101, 102, 103]);
});

it('не смешивает оценки одинакового урока из другого плана', function () {
    $scene = new SchedulingScene();
    $scene->addPersonalDomain(9);
    $scene->addCourse(10, [101, 102]);
    $scene->catalog->addCourseEntity(CourseFactory::withLessons(10, [101, 102]));

    $first = $scene->selfEnrollAction()->execute(new UserId(9), 10, $scene->clock->now());
    $second = $scene->selfEnrollAction()->execute(
        new UserId(9),
        10,
        $scene->clock->now()->modify('+1 day'),
    );

    // Оценка есть только у первого плана (и только по одному уроку).
    $scene->learnProgress->setGrade($first->id()->value, 101, 1.0);
    $scene->learnProgress->setGrade($second->id()->value, 101, 0.2);

    $progress = $scene->progressQuery()->execute($first->id(), new UserId(9));

    expect($progress->completion())->toBe(0.5)
        ->and($progress->grade())->toBe(1.0);
});

it('возвращает null, если ученик не записан на план', function () {
    $scene = new SchedulingScene();
    $scene->addPersonalDomain(9);
    $scene->addCourse(10, [101]);
    $scene->catalog->addCourseEntity(CourseFactory::withLessons(10, [101]));

    $plan = $scene->selfEnrollAction()->execute(new UserId(9), 10, $scene->clock->now());

    expect($scene->recalculateProgressAction()->execute($plan->id(), new UserId(77)))
        ->toBeNull();
});

it('сохраняет прежний прогресс, если курс недоступен', function () {
    $scene = new SchedulingScene();
    $scene->addPersonalDomain(9);
    $scene->addCourse(10, [101]);
    $scene->catalog->addCourseEntity(CourseFactory::withLessons(10, [101]));

    $plan = $scene->selfEnrollAction()->execute(new UserId(9), 10, $scene->clock->now());
    $planId = $plan->id();

    $scene->learnProgress->setGrade($planId->value, 101, 1.0);
    $scene->recalculateProgressAction()->execute($planId, new UserId(9));

    // Курс исчез из каталога — прогресс не должен обнулиться.
    $scene->catalog->forgetCourse(10);
    $scene->learnProgress->setGrade($planId->value, 101, null);

    $progress = $scene->progressQuery()->execute($planId, new UserId(9));

    expect($progress->completion())->toBe(1.0)
        ->and($progress->grade())->toBe(1.0);
});

it('удаляет план мягко и физически убирает только не начатые scheduled-learns', function () {
    $scene = new SchedulingScene();
    $scene->addPersonalDomain(9);
    $scene->addCourse(10, [101, 102]);
    $scene->catalog->addCourseEntity(CourseFactory::withLessons(10, [101, 102]));

    $plan = $scene->selfEnrollAction()->execute(
        new UserId(9),
        10,
        $scene->moscow('2026-12-17 00:00:00'),
    );
    $planId = $plan->id();

    expect(count($scene->learns->all()))->toBe(2);

    $deleted = $scene->deletePlanAction()->execute(new UserId(9), $planId);

    expect($deleted)->toBe(2)
        ->and($scene->learns->all())->toBe([])
        ->and($scene->plans->plans[$planId->value]->isDeleted())->toBeTrue();
});

it('чужой не может смотреть прогресс плана в видимом домене', function () {
    $scene = new SchedulingScene();
    $scene->addPersonalDomain(9);
    $scene->addCourse(10, [101]);
    $scene->catalog->addCourseEntity(CourseFactory::withLessons(10, [101]));
    $plan = $scene->selfEnrollAction()->execute(new UserId(9), 10, $scene->clock->now());

    $domainAccess = new \App\Application\LearningDomains\Services\DomainAccessService($scene->access);
    $query = new \App\Application\Scheduling\Queries\GetPlanProgressQuery(
        $scene->recalculateProgressAction(),
        $scene->plans,
        $scene->domains,
        $domainAccess,
        $scene->access,
    );

    // Родитель и сам ученик допускаются; посторонний — нет.
    $scene->access->parents[9] = [5];

    expect($query->execute(new UserId(9), $plan->id(), new UserId(9)))->not->toBeNull()
        ->and($query->execute(new UserId(5), $plan->id(), new UserId(9)))->not->toBeNull();

    expect(fn () => $query->execute(new UserId(77), $plan->id(), new UserId(9)))
        ->toThrow(\App\Domain\Scheduling\Exceptions\ScheduleAccessDenied::class);
});
