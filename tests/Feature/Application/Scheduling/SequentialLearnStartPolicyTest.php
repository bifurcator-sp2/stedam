<?php

declare(strict_types=1);

use App\Application\Learn\Exceptions\LearnAccessDenied;
use App\Domain\Learn\Entities\Learn;
use App\Domain\Learn\ValueObjects\LearnAnswers;
use App\Domain\Learn\ValueObjects\LearnQuestions;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\ScheduleDate;
use App\Domain\Learn\ValueObjects\SnapshotHash;
use App\Domain\Learn\ValueObjects\UserId;
use App\Domain\LearningDomains\ValueObjects\UserId as DomainUserId;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Infrastructure\Scheduling\Adapters\SequentialLearnStartPolicy;
use Tests\Support\SchedulingScene;

function sequentialPolicy(SchedulingScene $scene): SequentialLearnStartPolicy
{
    return new SequentialLearnStartPolicy(
        $scene->plans,
        $scene->enrollments,
        $scene->catalog,
        $scene->learns,
    );
}

it('разрешает стартовать первое задание, но не занятие после него', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [100, 101], assignmentLessonIds: [100]);

    $plan = $scene->createPlanAction()->execute(
        new DomainUserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );
    $scene->enrollAction()->execute(new DomainUserId(5), $plan->id(), new DomainUserId(9));

    $byLesson = [];
    foreach ($scene->learns->all() as $learn) {
        $byLesson[$learn->lessonId()->value] = $learn;
    }

    $policy = sequentialPolicy($scene);

    // Задание идёт первым: его старт разрешён.
    $policy->assertCanStart($byLesson[100]);

    // Занятие нельзя начать, пока задание перед ним не пройдено.
    expect(fn () => $policy->assertCanStart($byLesson[101]))
        ->toThrow(LearnAccessDenied::class);

    $now = $scene->clock->now();
    $byLesson[100]->start(
        SnapshotHash::fromContent('snapshot'),
        LearnQuestions::empty(),
        $now,
    );
    $byLesson[100]->markDone(LearnAnswers::empty(), $now);

    // После прохождения задания следующий урок последовательности открыт.
    $policy->assertCanStart($byLesson[101]);
});

it('не разрешает стартовать standalone created-learn без плана и даты', function () {
    $policy = sequentialPolicy(new SchedulingScene());

    $standalone = Learn::assign(
        new UserId(1),
        new LessonId(10),
        new DateTimeImmutable('2025-01-01 12:00:00 UTC'),
    );

    expect(fn () => $policy->assertCanStart($standalone))
        ->toThrow(LearnAccessDenied::class);

    // Запланированный учителем learn с датой (без плана) стартовать можно.
    $teacherScheduled = Learn::schedule(
        new UserId(1),
        new LessonId(11),
        new ScheduleDate(new DateTimeImmutable('2025-01-02 10:00:00 UTC')),
        new DateTimeImmutable('2025-01-01 12:00:00 UTC'),
    );

    $policy->assertCanStart($teacherScheduled);
});

it('запрещает старт планового learn снятому с плана ученику', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101]);

    $plan = $scene->createPlanAction()->execute(
        new DomainUserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );
    $scene->enrollAction()->execute(new DomainUserId(5), $plan->id(), new DomainUserId(9));

    $learn = $scene->learns->all()[0];
    $scene->removeStudentAction()->execute(
        new DomainUserId(5),
        $plan->id(),
        new DomainUserId(9),
    );

    expect(fn () => sequentialPolicy($scene)->assertCanStart($learn))
        ->toThrow(LearnAccessDenied::class);
});
