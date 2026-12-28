<?php

declare(strict_types=1);

use App\Application\Scheduling\DTOs\SandboxCycleOverrides;
use App\Application\Scheduling\DTOs\SandboxVirtualPlan;
use App\Application\Scheduling\Queries\GetScheduleCycleTemplateQuery;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use Tests\Support\SchedulingScene;

function sandboxVirtualPlan(
    SchedulingScene $scene,
    int $lessonsCount = 1,
    ?PlanRules $rules = null,
    ?DateTimeImmutable $dateFrom = null,
): SandboxVirtualPlan {
    return new SandboxVirtualPlan(
        key: 'vp-1',
        title: 'Курс A',
        lessonsCount: $lessonsCount,
        dateFrom: $dateFrom ?? $scene->moscow('2026-12-21 00:00:00'),
        rules: $rules ?? PlanRules::none(),
    );
}

it('переносит виртуальный урок в штампе песочницы', function () {
    $scene = new SchedulingScene;
    $domain = $scene->addTeacherDomain(5);
    $query = new GetScheduleCycleTemplateQuery(
        $scene->plans,
        $scene->sandboxPreviewQuery(),
    );

    $overrides = SandboxCycleOverrides::fromArray([[
        'plan_key' => 'vp-1',
        'lesson_number' => 1,
        'action' => 'move',
        'from' => ['week' => 1, 'weekday' => 'MO', 'slot' => 1],
        'to' => ['week' => 1, 'weekday' => 'TU', 'slot' => 2],
    ]]);

    $result = $query->execute(
        $domain,
        [sandboxVirtualPlan($scene)],
        $overrides,
    )->toArray();

    $slot = null;
    foreach ($result['weeks'][0]['days'] as $day) {
        foreach ($day['slots'] as $candidate) {
            foreach ($candidate['entries'] as $entry) {
                if (($entry['plan_key'] ?? null) === 'vp-1') {
                    $slot = $candidate;
                }
            }
        }
    }

    expect($slot)->not->toBeNull()
        ->and($slot['week'])->toBe(1)
        ->and($slot['weekday'])->toBe('TU')
        ->and($slot['slot'])->toBe(2)
        ->and($slot['entries'][0]['kind'])->toBe('sandbox')
        ->and($slot['entries'][0]['lesson_number'])->toBe(1)
        ->and($slot['entries'][0]['manual'])->toBeTrue();
});

it('добавляет следующий урок виртуального плана в слот штампа', function () {
    $scene = new SchedulingScene;
    $domain = $scene->addTeacherDomain(5);
    $query = new GetScheduleCycleTemplateQuery(
        $scene->plans,
        $scene->sandboxPreviewQuery(),
    );

    $plan = sandboxVirtualPlan(
        $scene,
        lessonsCount: 2,
        rules: PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_week' => 1],
        ]),
    );
    $overrides = SandboxCycleOverrides::fromArray([[
        'plan_key' => 'vp-1',
        'lesson_number' => 2,
        'action' => 'add',
        'to' => ['week' => 1, 'weekday' => 'SU', 'slot' => 1],
    ]]);

    $result = $query->execute($domain, [$plan], $overrides)->toArray();

    $sundaySlot = null;
    foreach ($result['weeks'][0]['days'] as $day) {
        if ($day['weekday'] !== 'SU') {
            continue;
        }
        foreach ($day['slots'] as $slot) {
            foreach ($slot['entries'] as $entry) {
                if (($entry['plan_key'] ?? null) === 'vp-1') {
                    $sundaySlot = $slot;
                }
            }
        }
    }

    expect($sundaySlot)->not->toBeNull()
        ->and($sundaySlot['weekday'])->toBe('SU')
        ->and($sundaySlot['entries'][0]['lesson_number'])->toBe(2)
        ->and($sundaySlot['entries'][0]['manual'])->toBeTrue();
});

it('учитывает пропущенные до start слоты первого цикла при переносе', function () {
    $scene = new SchedulingScene;
    $domain = $scene->addTeacherDomain(5);
    $query = new GetScheduleCycleTemplateQuery(
        $scene->plans,
        $scene->sandboxPreviewQuery(),
    );

    $plan = sandboxVirtualPlan(
        $scene,
        lessonsCount: 50,
        rules: PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_day' => 2],
            'weeklyRhythm' => [
                'MO' => [1, 2],
                'TU' => [],
                'WE' => [],
                'TH' => [],
                'FR' => [],
            ],
        ]),
        dateFrom: new DateTimeImmutable('2026-12-23T08:00:00Z'),
    );

    $base = $query->execute($domain, [$plan])->toArray();
    $baseEntries = [];
    foreach ($base['weeks'][0]['days'] as $day) {
        foreach ($day['slots'] as $slot) {
            foreach ($slot['entries'] as $entry) {
                $baseEntries[$entry['lesson_number']] = $day['weekday'].$slot['slot'];
            }
        }
    }

    expect($baseEntries)->toBe([
        1 => 'TH1',
        2 => 'TH2',
        3 => 'FR1',
        4 => 'FR2',
    ]);

    $overrides = SandboxCycleOverrides::fromArray([[
        'plan_key' => 'vp-1',
        'lesson_number' => 4,
        'action' => 'move',
        'from' => ['week' => 1, 'weekday' => 'FR', 'slot' => 2],
        'to' => ['week' => 1, 'weekday' => 'FR', 'slot' => 4],
    ]]);

    $result = $query->execute($domain, [$plan], $overrides)->toArray();
    $moved = null;
    foreach ($result['weeks'][0]['days'] as $day) {
        foreach ($day['slots'] as $slot) {
            foreach ($slot['entries'] as $entry) {
                if (($entry['lesson_number'] ?? null) === 4) {
                    $moved = [$day['weekday'], $slot['slot'], $entry['manual']];
                }
            }
        }
    }

    expect($moved)->toBe(['FR', 4, true]);
});

it('принимает точный набор переносов из пользовательского сценария', function () {
    $scene = new SchedulingScene;
    $domain = $scene->addTeacherDomain(5);
    $query = new GetScheduleCycleTemplateQuery(
        $scene->plans,
        $scene->sandboxPreviewQuery(),
    );

    $plan = sandboxVirtualPlan(
        $scene,
        lessonsCount: 50,
        rules: PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_day' => 2],
            'weeklyRhythm' => [
                'MO' => [1, 2],
                'TU' => [],
                'WE' => [],
                'TH' => [],
                'FR' => [],
            ],
        ]),
        dateFrom: new DateTimeImmutable('2026-12-23T08:00:00Z'),
    );

    $overrides = SandboxCycleOverrides::fromArray([
        [
            'plan_key' => 'vp-1',
            'lesson_number' => 4,
            'action' => 'move',
            'from' => ['week' => 1, 'weekday' => 'FR', 'slot' => 2],
            'to' => ['week' => 1, 'weekday' => 'FR', 'slot' => 4],
        ],
        [
            'plan_key' => 'vp-1',
            'lesson_number' => 2,
            'action' => 'move',
            'from' => ['week' => 1, 'weekday' => 'TH', 'slot' => 2],
            'to' => ['week' => 1, 'weekday' => 'WE', 'slot' => 2],
        ],
    ]);

    $result = $query->execute($domain, [$plan], $overrides)->toArray();

    expect($result['weeks'])->toHaveCount(1);
});

it('добавляет следующий урок в видимый слот плана со сдвинутым стартом', function () {
    $scene = new SchedulingScene;
    $domain = $scene->addTeacherDomain(5);
    $query = new GetScheduleCycleTemplateQuery(
        $scene->plans,
        $scene->sandboxPreviewQuery(),
    );

    $plan = sandboxVirtualPlan(
        $scene,
        lessonsCount: 50,
        rules: PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_day' => 2],
            'weeklyRhythm' => [
                'MO' => [1, 2],
                'TU' => [],
                'WE' => [],
                'TH' => [],
                'FR' => [],
            ],
        ]),
        dateFrom: new DateTimeImmutable('2026-12-23T08:00:00Z'),
    );

    $overrides = SandboxCycleOverrides::fromArray([[
        'plan_key' => 'vp-1',
        'lesson_number' => 5,
        'action' => 'add',
        'to' => ['week' => 1, 'weekday' => 'FR', 'slot' => 3],
    ]]);

    $result = $query->execute($domain, [$plan], $overrides)->toArray();
    $added = null;
    foreach ($result['weeks'][0]['days'] as $day) {
        foreach ($day['slots'] as $slot) {
            foreach ($slot['entries'] as $entry) {
                if (($entry['lesson_number'] ?? null) === 5) {
                    $added = [$day['weekday'], $slot['slot'], $entry['manual']];
                }
            }
        }
    }

    expect($added)->toBe(['FR', 3, true]);
});

it('проверяет слот-источник и номер урока для виртуальных правок', function () {
    $scene = new SchedulingScene;
    $domain = $scene->addTeacherDomain(5);

    $wrongSource = SandboxCycleOverrides::fromArray([[
        'plan_key' => 'vp-1',
        'lesson_number' => 1,
        'action' => 'move',
        'from' => ['week' => 1, 'weekday' => 'FR', 'slot' => 1],
        'to' => ['week' => 1, 'weekday' => 'TU', 'slot' => 2],
    ]]);

    expect(fn () => $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-22'),
        [sandboxVirtualPlan($scene)],
        null,
        $wrongSource,
    ))->toThrow(InvalidScheduleConstraint::class);

    $missingLesson = SandboxCycleOverrides::fromArray([[
        'plan_key' => 'vp-1',
        'lesson_number' => 2,
        'action' => 'add',
        'to' => ['week' => 1, 'weekday' => 'TU', 'slot' => 2],
    ]]);

    expect(fn () => $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-22'),
        [sandboxVirtualPlan($scene)],
        null,
        $missingLesson,
    ))->toThrow(InvalidScheduleConstraint::class);
});

it('отвергает виртуальные правки в непериодическом домене', function () {
    $scene = new SchedulingScene;
    $domain = $scene->addTeacherDomain(5);
    $domain = $domain->changeRules(
        ScheduleRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_day' => 6],
            'periodical' => ['enabled' => false, 'period' => 'week', 'periodLength' => 1],
        ]),
        $scene->clock->now(),
    );

    $overrides = SandboxCycleOverrides::fromArray([[
        'plan_key' => 'vp-1',
        'lesson_number' => 1,
        'action' => 'add',
        'to' => ['week' => 1, 'weekday' => 'TU', 'slot' => 2],
    ]]);

    expect(fn () => $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-22'),
        [sandboxVirtualPlan($scene)],
        null,
        $overrides,
    ))->toThrow(InvalidScheduleConstraint::class);
});
