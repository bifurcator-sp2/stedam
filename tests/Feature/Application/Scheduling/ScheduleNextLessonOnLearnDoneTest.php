<?php

declare(strict_types=1);

use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\Events\LearnStatusChanged;
use App\Domain\Learn\ValueObjects\LearnAnswers;
use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Learn\ValueObjects\LearnQuestions;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\SnapshotHash;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Listeners\Scheduling\ScheduleNextLessonOnLearnDone;
use Tests\Support\SchedulingScene;

it('после done занятия выдаёт задания между ним и следующим занятием плюс следующее занятие', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    // 101 — занятие, 102 — задание, 103 — следующее занятие.
    $scene->addCourse(10, [101, 102, 103], assignmentLessonIds: [102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $first = $scene->learns->all()[0];
    $now = $scene->clock->now();

    $first->start(
        SnapshotHash::fromContent('snapshot'),
        LearnQuestions::empty(),
        $now,
    );
    $first->markDone(LearnAnswers::empty(), $now);

    $listener = new ScheduleNextLessonOnLearnDone(
        $scene->materializer,
        $scene->plans,
        $scene->clock,
    );

    $listener->handle(new LearnStatusChanged(
        learnId: new LearnId($first->id()->value),
        lessonId: new LessonId(101),
        status: LearnStatus::Done,
        statusDate: $now,
        userId: 9,
        learnDomainId: $domain->id()->value,
        planeScheduleId: $plan->id()->value,
    ));

    $byLesson = [];
    foreach ($scene->learns->all() as $learn) {
        $byLesson[$learn->lessonId()->value] = $learn;
    }

    expect($scene->learns->all())->toHaveCount(3)
        ->and($byLesson[102]->status()->value)->toBe('created')
        ->and($byLesson[102]->scheduleDate())->toBeNull()
        ->and($byLesson[103]->status()->value)->toBe('scheduled')
        ->and($byLesson[103]->scheduleDate())->not->toBeNull()
        ->and($scene->learns->assignCalls)->toBe(1);
});
