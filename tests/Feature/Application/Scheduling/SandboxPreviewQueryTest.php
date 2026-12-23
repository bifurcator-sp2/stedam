<?php

declare(strict_types=1);

use App\Application\Scheduling\DTOs\SandboxVirtualPlan;
use App\Application\Scheduling\Queries\GetScheduleSandboxPreviewQuery;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use Tests\Support\SchedulingScene;

it('накладывает виртуальный план после реального фона и показывает свободные слоты', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $background = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
    );

    $saveCalls = $scene->plans->saveCalls;

    $preview = $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-21'),
        [
            new SandboxVirtualPlan(
                key: 'vp-1',
                title: 'Курс A',
                lessonsCount: 2,
                dateFrom: $scene->moscow('2026-12-21 08:00:00'),
                rules: PlanRules::none(),
            ),
        ],
    );

    $data = $preview->toArray();
    $slots = $data['days'][0]['slots'];

    expect($data['background_plan_count'])->toBe(1)
        ->and($data['comments'])->toBe([])
        ->and($data['plans'][0]['status'])->toBe('ok')
        ->and($data['plans'][0]['scheduled_lessons'])->toBe(2)
        ->and($data['plans'][0]['date_to'])->toBe('2026-12-21T09:00:00+00:00')
        ->and($slots)->toHaveCount(6)
        ->and($slots[0]['start_local'])->toBe('08:00')
        ->and($slots[0]['entries'][0]['kind'])->toBe('background')
        ->and($slots[0]['entries'][0]['plane_schedule_id'])->toBe($background->id()->value)
        ->and($slots[0]['entries'][0]['lesson_number'])->toBe(1)
        ->and($slots[1]['entries'][0]['kind'])->toBe('background')
        ->and($slots[1]['entries'][0]['lesson_number'])->toBe(2)
        ->and($slots[2]['entries'][0]['kind'])->toBe('sandbox')
        ->and($slots[2]['entries'][0]['plan_key'])->toBe('vp-1')
        ->and($slots[2]['entries'][0]['lesson_number'])->toBe(1)
        ->and($slots[3]['entries'][0]['kind'])->toBe('sandbox')
        ->and($slots[3]['entries'][0]['lesson_number'])->toBe(2)
        ->and($slots[4]['entries'])->toBe([])
        ->and($slots[5]['entries'])->toBe([]);

    // Песочница только читает: фон уже сохранён, новых планов/learns нет.
    expect($scene->plans->saveCalls)->toBe($saveCalls)
        ->and($scene->learns->all())->toBe([]);
});

it('отдаёт слоты ритмичному виртуальному плану раньше неритмичного независимо от порядка массива', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);

    $preview = $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-21'),
        [
            new SandboxVirtualPlan(
                key: 'plain',
                title: 'Без ритма',
                lessonsCount: 2,
                dateFrom: $scene->moscow('2026-12-21 08:00:00'),
                rules: PlanRules::none(),
            ),
            new SandboxVirtualPlan(
                key: 'rhythmic',
                title: 'С ритмом',
                lessonsCount: 1,
                dateFrom: $scene->moscow('2026-12-21 08:00:00'),
                rules: PlanRules::fromArray([
                    'version' => 1,
                    'weeklyRhythm' => ['MO' => [1]],
                ]),
            ),
        ],
    );

    $data = $preview->toArray();
    $slots = $data['days'][0]['slots'];

    // Ритмичный виртуальный план из второго элемента массива занимает
    // понедельник 08:00; неритмичный уступает и идёт в 09:00–11:00.
    expect($data['background_plan_count'])->toBe(0)
        ->and($slots[0]['entries'][0]['plan_key'])->toBe('rhythmic')
        ->and($slots[1]['entries'][0]['plan_key'])->toBe('plain')
        ->and($slots[2]['entries'][0]['plan_key'])->toBe('plain')
        ->and($data['plans'][0]['key'])->toBe('plain')
        ->and($data['plans'][0]['status'])->toBe('ok')
        ->and($data['plans'][1]['key'])->toBe('rhythmic')
        ->and($data['plans'][1]['status'])->toBe('ok');
});

it('ритмичный виртуальный план вытесняет неритмичный реальный фон', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $background = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
    );

    $preview = $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-21'),
        [
            new SandboxVirtualPlan(
                key: 'rhythmic',
                title: 'С ритмом',
                lessonsCount: 1,
                dateFrom: $scene->moscow('2026-12-21 08:00:00'),
                rules: PlanRules::fromArray([
                    'version' => 1,
                    'weeklyRhythm' => ['MO' => [1]],
                ]),
            ),
        ],
    );

    $data = $preview->toArray();
    $slots = $data['days'][0]['slots'];

    expect($data['background_plan_count'])->toBe(1)
        ->and($slots[0]['entries'][0]['kind'])->toBe('sandbox')
        ->and($slots[0]['entries'][0]['plan_key'])->toBe('rhythmic')
        ->and($slots[1]['entries'][0]['kind'])->toBe('background')
        ->and($slots[1]['entries'][0]['plane_schedule_id'])->toBe($background->id()->value)
        ->and($slots[1]['entries'][0]['lesson_number'])->toBe(1)
        ->and($slots[2]['entries'][0]['kind'])->toBe('background')
        ->and($slots[2]['entries'][0]['lesson_number'])->toBe(2);
});

it('ставит реальный ритмичный фон раньше ритмичного виртуального плана', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101]);

    $background = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
        rules: PlanRules::fromArray([
            'version' => 1,
            'weeklyRhythm' => ['MO' => [1]],
        ]),
    );

    $preview = $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-28'),
        [
            new SandboxVirtualPlan(
                key: 'rhythmic',
                title: 'С ритмом',
                lessonsCount: 1,
                dateFrom: $scene->moscow('2026-12-21 08:00:00'),
                rules: PlanRules::fromArray([
                    'version' => 1,
                    'weeklyRhythm' => ['MO' => [1]],
                ]),
            ),
        ],
    );

    $data = $preview->toArray();
    $monday = $data['days'][0]['slots'][0]['entries'][0];
    $nextMonday = $data['days'][7]['slots'][0]['entries'][0];

    // Оба плана ритмичные: существующий реальный фон сохраняет приоритет,
    // виртуальный план переносится на следующий понедельник.
    expect($monday['kind'])->toBe('background')
        ->and($monday['plane_schedule_id'])->toBe($background->id()->value)
        ->and($nextMonday['kind'])->toBe('sandbox')
        ->and($nextMonday['plan_key'])->toBe('rhythmic')
        ->and($nextMonday['lesson_number'])->toBe(1);
});

it('учитывает weeklyRhythm виртуального плана в песочнице', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);

    $rules = PlanRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_week' => 5],
        'weeklyRhythm' => [
            'MO' => [3],
            'TU' => [2],
        ],
    ]);

    $preview = $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-22'),
        [
            new SandboxVirtualPlan(
                key: 'vp-1',
                title: 'Курс A',
                lessonsCount: 2,
                dateFrom: $scene->moscow('2026-12-21 00:00:00'),
                rules: $rules,
            ),
        ],
    );

    $data = $preview->toArray();
    $starts = [];

    foreach ($data['days'] as $day) {
        foreach ($day['slots'] as $slot) {
            foreach ($slot['entries'] as $entry) {
                if ($entry['kind'] === 'sandbox') {
                    $starts[] = $day['date'] . ' ' . $slot['start_local'];
                }
            }
        }
    }

    expect($starts)->toBe([
        '2026-12-21 10:00',
        '2026-12-22 09:00',
    ])->and($data['plans'][0]['status'])->toBe('ok')
        ->and(implode(' ', $data['comments']))->toContain('Курс A: Недельная ритмичность')
        ->toContain('Курс A: Не более 5 уроков в неделю.');
});

it('применяет правила плана и планирует за пределами окна отображения', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);

    $rules = PlanRules::fromArray([
        'version' => 1,
        'exceptions' => [
            ['date' => '2026-12-21', 'windows' => [['from' => '10:00', 'to' => '12:00']]],
            ['date' => '2026-12-22', 'windows' => [['from' => '10:00', 'to' => '12:00']]],
            ['date' => '2026-12-23', 'windows' => [['from' => '10:00', 'to' => '12:00']]],
        ],
        'limits' => ['max_lessons_per_day' => 1],
    ]);

    $preview = $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-22'),
        [
            new SandboxVirtualPlan(
                key: 'vp-1',
                title: 'Курс A',
                lessonsCount: 3,
                dateFrom: $scene->moscow('2026-12-21 08:00:00'),
                rules: $rules,
            ),
        ],
    );

    $data = $preview->toArray();
    $starts = [];

    foreach ($data['days'] as $day) {
        foreach ($day['slots'] as $slot) {
            foreach ($slot['entries'] as $entry) {
                if ($entry['kind'] === 'sandbox') {
                    $starts[] = $day['date'] . ' ' . $slot['start_local'];
                }
            }
        }
    }

    // Один урок в день, только в окне 10:00–12:00; третий урок не попал в
    // окно отображения, но plan.date_to его учитывает.
    expect($starts)->toBe([
        '2026-12-21 10:00',
        '2026-12-22 10:00',
    ])
        ->and($data['plans'][0]['status'])->toBe('ok')
        ->and($data['plans'][0]['scheduled_lessons'])->toBe(3)
        ->and($data['plans'][0]['date_to'])->toBe('2026-12-23T08:00:00+00:00');
});

it('помечает ошибкой только неразместившийся виртуальный план', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);

    $impossible = PlanRules::fromArray([
        'version' => 1,
        'exceptions' => [
            ['date' => '2026-12-21', 'windows' => [['from' => '18:00', 'to' => '19:00']]],
            ['date' => '2026-12-22', 'windows' => [['from' => '18:00', 'to' => '19:00']]],
        ],
    ]);

    $preview = $scene->sandboxPreviewQuery(horizonDays: 2)->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-22'),
        [
            new SandboxVirtualPlan(
                key: 'bad',
                title: 'Не помещается',
                lessonsCount: 1,
                dateFrom: $scene->moscow('2026-12-21 08:00:00'),
                rules: $impossible,
            ),
            new SandboxVirtualPlan(
                key: 'good',
                title: 'Помещается',
                lessonsCount: 1,
                dateFrom: $scene->moscow('2026-12-21 08:00:00'),
                rules: PlanRules::none(),
            ),
        ],
    );

    $data = $preview->toArray();
    $sandboxKeys = [];

    foreach ($data['days'] as $day) {
        foreach ($day['slots'] as $slot) {
            foreach ($slot['entries'] as $entry) {
                if ($entry['kind'] === 'sandbox') {
                    $sandboxKeys[] = $entry['plan_key'];
                }
            }
        }
    }

    expect($data['plans'][0]['status'])->toBe('error')
        ->and($data['plans'][0]['error']['code'])->toBe('invalid_plan')
        ->and($data['plans'][0]['scheduled_lessons'])->toBe(0)
        ->and($data['plans'][0]['date_to'])->toBeNull()
        ->and($data['plans'][1]['status'])->toBe('ok')
        ->and($data['plans'][1]['scheduled_lessons'])->toBe(1)
        ->and($sandboxKeys)->toBe(['good']);
});

it('не применяет предметные ограничения домена к виртуальным курсам', function () {
    $scene = new SchedulingScene();

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [[
            'weekdays' => ['MO'],
            'windows' => [['from' => '08:00', 'to' => '12:00']],
        ]],
        'subjects' => [[
            // Совпадающий с виртуальным объектом subject нужен, чтобы
            // проверить именно отбрасывание subjects в песочнице.
            'object' => GetScheduleSandboxPreviewQuery::VIRTUAL_OBJECT,
            'object_id' => 1,
            'weekdays' => ['MO'],
            'windows' => [['from' => '10:00', 'to' => '12:00']],
        ]],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);

    $domain = $scene->domains->add(LearnDomain::createTeacherGroup(
        new UserId(5),
        new DomainTitle('Домен с предметом'),
        new Timezone('Europe/Moscow'),
        $scene->clock->now(),
        $rules,
    ));

    $preview = $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-21'),
        [
            new SandboxVirtualPlan(
                key: 'vp-1',
                title: 'Курс A',
                lessonsCount: 1,
                dateFrom: $scene->moscow('2026-12-21 08:00:00'),
                rules: PlanRules::none(),
            ),
        ],
    );

    $slots = $preview->toArray()['days'][0]['slots'];
    $firstSandboxSlot = null;

    foreach ($slots as $slot) {
        foreach ($slot['entries'] as $entry) {
            if ($entry['kind'] === 'sandbox') {
                $firstSandboxSlot = $slot;
                break 2;
            }
        }
    }

    expect($firstSandboxSlot)->not->toBeNull()
        ->and($firstSandboxSlot['start_local'])->toBe('08:00');
});

it('добавляет в comments пояснения по фоновым планам', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        rules: PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_week' => 5],
        ]),
    );

    $preview = $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-21'),
        [],
    );

    $data = $preview->toArray();

    expect($data['comments'])->toContain('Курс #10: Не более 5 уроков в неделю.');
});

it('при пустом списке виртуальных планов возвращает фон и свободные слоты', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);

    $preview = $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-21'),
        [],
    );

    $data = $preview->toArray();

    expect($data['background_plan_count'])->toBe(0)
        ->and($data['comments'])->toBe([])
        ->and($data['plans'])->toBe([])
        ->and($data['days'][0]['slots'])->toHaveCount(6)
        ->and($data['days'][0]['slots'][0]['entries'])->toBe([])
        ->and($data['days'][0]['slots'][0]['start_local'])->toBe('08:00');
});

it('резервирует ручные слоты виртуального плана и сдвигает реальный фон', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $background = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 08:00:00'),
    );

    $saveCalls = $scene->plans->saveCalls;

    $preview = $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-21'),
        [
            new SandboxVirtualPlan(
                key: 'vp-1',
                title: 'Курс A',
                lessonsCount: 2,
                dateFrom: $scene->moscow('2026-12-21 08:00:00'),
                rules: PlanRules::fromArray([
                    'version' => 1,
                    'manualSchedules' => [
                        'vp-1:1' => '2026-12-21T08:00:00+03:00',
                    ],
                ]),
            ),
        ],
    );

    $data = $preview->toArray();
    $slots = $data['days'][0]['slots'];

    expect($data['plans'][0]['scheduled_lessons'])->toBe(2)
        ->and($data['plans'][0]['date_to'])->toBe('2026-12-21T09:00:00+00:00')
        ->and($slots[0]['start_local'])->toBe('08:00')
        ->and($slots[0]['entries'][0]['kind'])->toBe('sandbox')
        ->and($slots[0]['entries'][0]['lesson_number'])->toBe(1)
        ->and($slots[0]['entries'][0]['manual'])->toBeTrue()
        ->and($slots[1]['entries'][0]['kind'])->toBe('background')
        ->and($slots[1]['entries'][0]['lesson_number'])->toBe(1)
        ->and($slots[1]['entries'][0]['manual'])->toBeFalse()
        ->and($slots[2]['entries'][0]['kind'])->toBe('background')
        ->and($slots[2]['entries'][0]['lesson_number'])->toBe(2)
        ->and($slots[2]['entries'][0]['manual'])->toBeFalse()
        ->and($slots[3]['entries'][0]['kind'])->toBe('sandbox')
        ->and($slots[3]['entries'][0]['lesson_number'])->toBe(2)
        ->and($slots[3]['entries'][0]['manual'])->toBeFalse()
        ->and($slots[4]['entries'])->toBe([])
        ->and($slots[5]['entries'])->toBe([]);

    expect($scene->plans->saveCalls)->toBe($saveCalls);

    // Фон в песочнице пересчитан, но не сохранён.
    $savedBackground = $scene->plans->findById($background->id());
    expect($savedBackground?->dateTo()->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d H:i'))
        ->toBe('2026-12-21 10:00');
});
