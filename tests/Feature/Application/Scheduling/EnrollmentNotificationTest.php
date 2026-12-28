<?php

declare(strict_types=1);

use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use Tests\Support\SchedulingScene;

it('self-enroll уведомляет ученика о добавлении курса в своё расписание', function () {
    $scene = new SchedulingScene;
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->selfEnrollAction()->execute(
        new UserId(9),
        10,
        $scene->moscow('2026-12-21 00:00:00'),
    );

    $payloads = $scene->notifications->payloadsOfType('CourseAddedToSchedule');

    expect($payloads)->toHaveCount(1)
        ->and($payloads[0]['text'])->toBe('Вы добавили курс $course в свое расписание')
        ->and($payloads[0]['plan_id'])->toBe($plan->id()->value)
        ->and($scene->notifications->recipientsOfType('CourseAddedToSchedule'))->toBe([9]);
});

it('запись другим пользователем уведомляет ученика как запись преподавателем', function () {
    $scene = new SchedulingScene;
    $domain = $scene->addTeacherDomain(5);
    $scene->users->names[5] = 'Учитель';
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );

    // Создание плана в групповом домене само по себе не записывает ученика.
    expect($scene->notifications->sent)->toBe([]);

    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $payloads = $scene->notifications->payloadsOfType('StudentEnrolled');

    expect($payloads)->toHaveCount(1)
        ->and($payloads[0]['text'])->toBe('Пользователь $user записал Вас $course')
        ->and($payloads[0]['user'])->toBe(['id' => 5, 'name' => 'Учитель'])
        ->and($payloads[0]['plan_id'])->toBe($plan->id()->value)
        ->and($scene->notifications->recipientsOfType('StudentEnrolled'))->toBe([9]);
});

it('повторная запись того же ученика не дублирует уведомление', function () {
    $scene = new SchedulingScene;
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );

    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    expect($scene->notifications->payloadsOfType('StudentEnrolled'))->toHaveCount(1);
});
