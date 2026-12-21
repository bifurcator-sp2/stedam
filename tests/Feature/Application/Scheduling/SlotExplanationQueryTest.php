<?php

declare(strict_types=1);

use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Exceptions\ScheduleSlotNotFound;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use Tests\Support\SchedulingScene;

it('объясняет слот боевого расписания с ритмом и агрегацией', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103, 104]);

    $rules = PlanRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_week' => 5],
        'aggregation' => ['size' => 2],
        'weeklyRhythm' => [
            'MO' => [3],
            'TU' => [2],
        ],
    ]);

    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        rules: $rules,
    );

    $explanation = $scene->slotExplanationQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        '10:00',
        [],
    );

    $data = $explanation->toArray();
    $entry = $data['entries'][0];
    $steps = implode("\n", $entry['explanation']['steps']);
    $blocks = $entry['explanation']['algorithm']['blocks'];

    expect($data['slot']['date'])->toBe('2026-12-21')
        ->and($data['slot']['start_local'])->toBe('10:00')
        ->and($entry['kind'])->toBe('background')
        ->and($entry['lesson_number'])->toBe(1)
        ->and($entry['manual'])->toBeFalse()
        ->and($entry['explanation']['summary'])->toContain('агрегате уроков №1–2')
        ->and($steps)->toContain('weeklyRhythm')
        ->and($steps)->toContain('10:00–12:00')
        ->and($blocks)->toHaveCount(1)
        ->and($blocks[0]['attempts'][0]['candidates'][0]['selected'])->toBeTrue();
});

it('объясняет слот виртуального плана в песочнице', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);

    $rules = PlanRules::fromArray([
        'version' => 1,
        'weeklyRhythm' => [
            'MO' => [3],
        ],
    ]);

    $virtualPlan = new \App\Application\Scheduling\DTOs\SandboxVirtualPlan(
        key: 'vp-1',
        title: 'Курс A',
        lessonsCount: 2,
        dateFrom: $scene->moscow('2026-12-21 00:00:00'),
        rules: $rules,
    );

    $explanation = $scene->slotExplanationQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        '10:00',
        [$virtualPlan],
    );

    $data = $explanation->toArray();
    $entry = $data['entries'][0];

    expect($entry['kind'])->toBe('sandbox')
        ->and($entry['plan_key'])->toBe('vp-1')
        ->and($entry['lesson_number'])->toBe(1)
        ->and($entry['explanation']['summary'])->toContain('Урок №1')
        ->and(implode("\n", $entry['explanation']['steps']))->toContain('weeklyRhythm');
});

it('объясняет ручную постановку урока', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $rules = PlanRules::fromArray([
        'version' => 1,
        'manualSchedules' => [
            '10:2' => '2026-12-21T10:00:00+03:00',
        ],
    ]);

    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        rules: $rules,
    );

    $explanation = $scene->slotExplanationQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        '10:00',
        [],
    );

    $data = $explanation->toArray();
    $entry = $data['entries'][0];

    expect($entry['lesson_number'])->toBe(2)
        ->and($entry['manual'])->toBeTrue()
        ->and($entry['explanation']['summary'])->toContain('ручной постановкой')
        ->and(implode("\n", $entry['explanation']['steps']))->toContain('наивысший приоритет');
});

it('объясняет частичное размещение агрегата в остатке недели', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103, 104, 105, 106, 107]);

    $rules = PlanRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_week' => 5],
        'aggregation' => ['size' => 2, 'min_days_between' => 1],
    ]);

    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        rules: $rules,
    );

    $explanation = $scene->slotExplanationQuery()->execute(
        $domain,
        new LocalDate('2026-12-25'),
        '08:00',
        [],
    );

    $data = $explanation->toArray();
    $entry = $data['entries'][0];
    $steps = implode("\n", $entry['explanation']['steps']);
    $block = $entry['explanation']['algorithm']['blocks'][0];

    expect($entry['lesson_number'])->toBe(5)
        ->and($entry['manual'])->toBeFalse()
        ->and($entry['explanation']['summary'])->toContain('агрегате уроков №5–6')
        ->and($entry['explanation']['summary'])->toContain('остатка недели')
        ->and($steps)->toContain('частичное размещение в остатке недели')
        ->and($steps)->toContain('размер блока 1 (запрошено 2)')
        ->and($block['placed_lessons'])->toBe([5])
        ->and($block['attempts'][0]['kind'])->toBe('week_remainder');
});

it('показывает кандидатов и score при мягких предпочтениях', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101]);

    $rules = PlanRules::fromArray([
        'version' => 1,
        'preferences' => [
            'day_position' => ['value' => 1.0, 'weight' => 1.0],
        ],
    ]);

    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        rules: $rules,
    );

    $explanation = $scene->slotExplanationQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        '13:00',
        [],
    );

    $data = $explanation->toArray();
    $entry = $data['entries'][0];
    $attempt = $entry['explanation']['algorithm']['blocks'][0]['attempts'][0];
    $steps = implode("
", $entry['explanation']['steps']);

    expect($entry['lesson_number'])->toBe(1)
        ->and($entry['explanation']['summary'])->toContain('максимальный score')
        ->and($steps)->toContain('score')
        ->and($attempt['scoring'])->toBeTrue()
        ->and($attempt['candidates'])->toHaveCount(6)
        ->and($attempt['candidates'][5]['start_local'])->toBe('13:00')
        ->and($attempt['candidates'][5]['selected'])->toBeTrue();
});

it('возвращает ошибку, если в слоте нет урока', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);

    expect(fn () => $scene->slotExplanationQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        '10:00',
        [],
    ))->toThrow(ScheduleSlotNotFound::class);
});

it('объясняет ручной перенос при ритмичности как замену только своего вхождения', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103, 104, 105, 106]);

    $rules = PlanRules::fromArray([
        'version' => 1,
        'weeklyRhythm' => [
            'MO' => [3, 4],
            'WE' => [1, 2],
            'FR' => [3],
        ],
        'manualSchedules' => [
            '10:2' => '2026-12-25T11:00:00+03:00',
        ],
    ]);

    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 15:00:00'),
        rules: $rules,
    );

    $explanation = $scene->slotExplanationQuery()->execute(
        $domain,
        new LocalDate('2026-12-25'),
        '11:00',
        [],
    );

    $data = $explanation->toArray();
    $entry = $data['entries'][0];
    $steps = implode("\n", $entry['explanation']['steps']);

    expect($entry['lesson_number'])->toBe(2)
        ->and($entry['manual'])->toBeTrue()
        ->and($steps)->toContain('заменяет только своё автоматическое вхождение')
        ->and($steps)->not->toContain('раскладываются до/после ручных');
});
