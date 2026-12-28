<?php

declare(strict_types=1);

use App\Application\Scheduling\DTOs\SandboxVirtualPlan;
use App\Application\Scheduling\Queries\GetScheduleCycleTemplateQuery;
use App\Application\Scheduling\Support\ScheduleRulesValidator;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use Tests\Support\SchedulingScene;

function draftGridRules(string $startTime): ScheduleRules
{
    return ScheduleRules::fromArray([
        'version' => 1,
        'availability_mode' => 'lessons_breaks',
        'lesson_schedule' => [
            'weekdays' => ['MO'],
            'weeks' => [[
                'start_time' => $startTime,
                'lessons' => [['duration' => 40, 'break' => 5]],
            ]],
        ],
        'limits' => ['max_lessons_per_day' => 6],
        'periodical' => ['enabled' => true, 'period' => 'week', 'periodLength' => 1],
    ]);
}

it('применяет черновик правил домена только в расчёте песочницы', function () {
    $scene = new SchedulingScene;
    $domain = $scene->addTeacherDomain(5);
    $before = $domain->rules()->toArray();

    $previewReal = $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-21'),
        [new SandboxVirtualPlan(
            key: 'vp-1',
            title: 'Курс A',
            lessonsCount: 1,
            dateFrom: $scene->moscow('2026-12-21 00:00:00'),
            rules: PlanRules::none(),
        )],
    )->toArray();

    $draft = $domain->changeRules(draftGridRules('10:00'), $domain->updatedAt());
    $previewDraft = $scene->sandboxPreviewQuery()->execute(
        $draft,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-21'),
        [new SandboxVirtualPlan(
            key: 'vp-1',
            title: 'Курс A',
            lessonsCount: 1,
            dateFrom: $scene->moscow('2026-12-21 00:00:00'),
            rules: PlanRules::none(),
        )],
    )->toArray();

    expect($previewReal['days'][0]['slots'][0]['start_local'])->toBe('08:00')
        ->and($previewDraft['days'][0]['slots'][0]['start_local'])->toBe('10:00')
        ->and($scene->domains->findById($domain->id())?->rules()->toArray())->toBe($before);
});

it('применяет черновик с сеткой к образцу цикла', function () {
    $scene = new SchedulingScene;
    $domain = $scene->addTeacherDomain(5);
    $query = new GetScheduleCycleTemplateQuery(
        $scene->plans,
        $scene->sandboxPreviewQuery(),
    );

    $draft = $domain->changeRules(draftGridRules('09:00'), $domain->updatedAt());

    $result = $query->execute($draft, [
        new SandboxVirtualPlan(
            key: 'vp-1',
            title: 'Курс A',
            lessonsCount: 1,
            dateFrom: $scene->moscow('2026-12-21 00:00:00'),
            rules: PlanRules::none(),
        ),
    ])->toArray();

    expect($result['weeks'][0]['days'][0]['slots'][0]['start_local'])->toBe('09:00')
        ->and($result['weeks'][0]['days'][0]['slots'][0]['slot'])->toBe(1)
        ->and($scene->domains->findById($domain->id())?->rules()->toArray())
        ->toBe($domain->rules()->toArray());
});

it('проверяет лимит минут и для черновика песочницы', function () {
    expect(fn () => ScheduleRulesValidator::assertAllowed(
        ScheduleRules::fromArray([
            'version' => 1,
            'limits' => ['max_minutes_per_day' => 721],
        ]),
    ))->toThrow(InvalidScheduleConstraint::class, 'max_minutes_per_day must not exceed 720 minutes');

    expect(fn () => ScheduleRulesValidator::assertAllowed(
        ScheduleRules::fromArray([
            'version' => 1,
            'limits' => ['max_minutes_per_day' => 720],
        ]),
    ))->not->toThrow(InvalidScheduleConstraint::class);
});

it('не меняет реальный домен при черновом расчёте с планом-курсом', function () {
    $scene = new SchedulingScene;
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );

    $before = $scene->domains->findById($domain->id())?->rules()->toArray();
    $plansBefore = $scene->plans->findById($plan->id())?->rules()->toArray();

    $draft = $domain->changeRules(draftGridRules('11:00'), $domain->updatedAt());
    $preview = $scene->sandboxPreviewQuery()->execute(
        $draft,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-21'),
        [],
    )->toArray();

    expect($preview['background_plan_count'])->toBe(1)
        ->and($preview['days'][0]['slots'][0]['start_local'])->toBe('11:00')
        ->and($scene->domains->findById($domain->id())?->rules()->toArray())->toBe($before)
        ->and($scene->plans->findById($plan->id())?->rules()->toArray())->toBe($plansBefore);
});
