<?php

declare(strict_types=1);

use App\Application\Scheduling\Exceptions\LessonNotAvailable;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\LearningDomains\ValueObjects\UserId;
use Tests\Support\SchedulingScene;

it('создаёт standalone Learn в personal-домене без schedule_date', function () {
    $scene = new SchedulingScene();
    $personal = $scene->addPersonalDomain(9);
    $scene->lessons->publish(101);

    $learn = $scene->standaloneAction()->execute(new UserId(9), 101);

    expect($learn->status())->toBe(LearnStatus::Created)
        ->and($learn->scheduleDate())->toBeNull()
        ->and($learn->lessonId()->value)->toBe(101)
        ->and($learn->learnDomainId())->toBe($personal->id()->value)
        ->and($learn->planeScheduleId())->toBeNull();
});

it('повторное создание standalone Learn идемпотентно', function () {
    $scene = new SchedulingScene();
    $scene->addPersonalDomain(9);
    $scene->lessons->publish(101);

    $first = $scene->standaloneAction()->execute(new UserId(9), 101);
    $second = $scene->standaloneAction()->execute(new UserId(9), 101);

    expect($second->id()->equals($first->id()))->toBeTrue()
        ->and(count($scene->learns->all()))->toBe(1)
        ->and($scene->learns->scheduleCalls)->toBe(1);
});

it('не создаёт standalone Learn для неопубликованного урока', function () {
    $scene = new SchedulingScene();
    $scene->addPersonalDomain(9);

    expect(fn () => $scene->standaloneAction()->execute(new UserId(9), 101))
        ->toThrow(LessonNotAvailable::class);

    expect($scene->learns->all())->toBe([]);
});
