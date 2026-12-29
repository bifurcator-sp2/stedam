<?php

declare(strict_types=1);

use App\Application\Scheduling\Actions\DetectChangedScheduleUsersAction;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use Tests\Support\SchedulingScene;

it('собирает учеников и teacher_id по изменённым доменам и планам', function () {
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
    $scene->createPlanAction()->execute(
        new UserId(6),
        $secondDomain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-18 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $firstPlan->id(), new UserId(9));

    $detect = new DetectChangedScheduleUsersAction(
        $scene->domains,
        $scene->plans,
        $scene->enrollments,
    );

    $since = $scene->clock->now()->modify('-1 minute');
    $ids = array_map(
        static fn (UserId $userId): int => $userId->value,
        $detect->execute($since),
    );

    expect($ids)->toBe([5, 6, 9])
        ->and($detect->execute($scene->clock->now()->modify('+1 minute')))->toBe([]);
});

it('учитывает только план, изменённый после курсора', function () {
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
    $scene->enrollAction()->execute(new UserId(5), $firstPlan->id(), new UserId(9));

    $since = $scene->clock->now();
    $scene->clock->setNow($since->modify('+1 minute'));

    $scene->createPlanAction()->execute(
        new UserId(6),
        $secondDomain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-18 00:00:00'),
    );

    $detect = new DetectChangedScheduleUsersAction(
        $scene->domains,
        $scene->plans,
        $scene->enrollments,
    );

    $ids = array_map(
        static fn (UserId $userId): int => $userId->value,
        $detect->execute($since),
    );

    expect($ids)->toBe([6]);
});
