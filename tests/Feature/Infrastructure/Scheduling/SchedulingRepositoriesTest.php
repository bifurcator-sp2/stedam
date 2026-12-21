<?php

declare(strict_types=1);

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Entities\PlaneScheduleUser;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('читает правила по умолчанию personal-домена из learn_domains.rules', function () {
    $user = User::factory()->create();
    $domain = app(LearnDomainRepositoryInterface::class)
        ->findPersonalByUser(new UserId($user->id));

    expect($domain->rules()->maxMinutesPerDay())->toBe(720);
});

it('сохраняет план с rules, находит пересечение и читает обратно', function () {
    $user = User::factory()->create();
    $domain = app(LearnDomainRepositoryInterface::class)
        ->findPersonalByUser(new UserId($user->id));
    $repository = app(PlaneScheduleRepositoryInterface::class);

    $utc = new DateTimeZone('UTC');
    $plan = PlaneSchedule::create(
        new UserId($user->id),
        null,
        new DateTimeImmutable('2027-01-04 08:00:00', $utc),
        2,
        new DateTimeImmutable('2027-01-04 10:00:00', $utc),
        PlanObject::course(42),
        $domain->id(),
        PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_day' => 2],
        ]),
        new DateTimeImmutable('2026-12-17 10:00:00', $utc),
    );

    $saved = $repository->save($plan);
    $loaded = $repository->findById($saved->id());

    expect($loaded)->not->toBeNull()
        ->and($loaded->duration())->toBe(2)
        ->and($loaded->rules()->maxLessonsPerDay())->toBe(2)
        ->and($loaded->object()->equals(PlanObject::course(42)))->toBeTrue()
        ->and($repository->hasOverlap(
            $domain->id(),
            PlanObject::course(42),
            new DateTimeImmutable('2027-01-04 09:00:00', $utc),
            new DateTimeImmutable('2027-01-04 11:00:00', $utc),
        ))->toBeTrue()
        ->and($repository->hasOverlap(
            $domain->id(),
            PlanObject::course(43),
            new DateTimeImmutable('2027-01-04 09:00:00', $utc),
            new DateTimeImmutable('2027-01-04 11:00:00', $utc),
        ))->toBeFalse();
});

it('сохраняет и находит активную запись ученика на план', function () {
    $user = User::factory()->create();
    $student = User::factory()->create();
    $domain = app(LearnDomainRepositoryInterface::class)
        ->findPersonalByUser(new UserId($user->id));
    $utc = new DateTimeZone('UTC');

    $plan = app(PlaneScheduleRepositoryInterface::class)->save(PlaneSchedule::create(
        new UserId($user->id),
        null,
        new DateTimeImmutable('2027-01-04 08:00:00', $utc),
        1,
        new DateTimeImmutable('2027-01-04 09:00:00', $utc),
        PlanObject::course(42),
        $domain->id(),
        PlanRules::none(),
        new DateTimeImmutable('2026-12-17 10:00:00', $utc),
    ));

    $repository = app(PlaneScheduleUserRepositoryInterface::class);
    $saved = $repository->save(PlaneScheduleUser::enroll(
        $plan->id(),
        new UserId($student->id),
        new UserId($user->id),
        new DateTimeImmutable('2026-12-17 10:00:00', $utc),
    ));

    $loaded = $repository->findActive($plan->id(), new UserId($student->id));

    expect($loaded)->not->toBeNull()
        ->and($loaded->id()->equals($saved->id()))->toBeTrue()
        ->and($repository->listActiveByPlan($plan->id()))->toHaveCount(1);
});
