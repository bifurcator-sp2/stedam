<?php

declare(strict_types=1);

use App\Application\Scheduling\DTOs\SandboxVirtualPlan;
use App\Application\Scheduling\Queries\GetScheduleCycleTemplateQuery;
use App\Application\Scheduling\Queries\GetScheduleSandboxPreviewQuery;
use App\Application\Scheduling\Support\HolidayNameResolver;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use Tests\Support\SchedulingScene;

it('повторяет недельный шаблон и оставляет дырку в последнем цикле', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103, 104, 105]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_week' => 2],
        ]),
    );

    $planned = $scene->calculator->planAll($domain)[$plan->id()->value];
    $starts = array_map(
        static fn ($occurrence): string => $occurrence->interval->start
            ->setTimezone(new DateTimeZone('Europe/Moscow'))
            ->format('Y-m-d H:i'),
        $planned->occurrences(),
    );

    expect($starts)->toBe([
        '2026-12-21 08:00',
        '2026-12-21 08:45',
        '2026-12-28 08:00',
        '2026-12-28 08:45',
        '2027-01-04 08:00',
    ]);
});

it('не заполняет дырки от закончившегося курса другим курсом', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103]);
    $scene->addCourse(20, [201, 202, 203, 204, 205]);

    $rules = static fn (): PlanRules => PlanRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_week' => 2],
    ]);

    $first = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        $rules(),
    );
    $second = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-21 00:00:00'),
        $rules(),
    );

    $schedules = $scene->calculator->planAll($domain);
    $format = static fn ($occurrence): string => $occurrence->interval->start
        ->setTimezone(new DateTimeZone('Europe/Moscow'))
        ->format('Y-m-d H:i');

    expect(array_map($format, $schedules[$first->id()->value]->occurrences()))->toBe([
        '2026-12-21 08:00',
        '2026-12-21 08:45',
        '2026-12-28 08:00',
        // Шаблон второго курса штампуется независимо, поэтому совпадает с первым.
    ])->and(array_map($format, $schedules[$second->id()->value]->occurrences()))->toBe([
        '2026-12-21 08:00',
        '2026-12-21 08:45',
        '2026-12-28 08:00',
        '2026-12-28 08:45',
        '2027-01-04 08:00',
    ]);
});

it('помечает конфликт в слоте, где периодические уроки разных курсов совпали', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $domain = $scene->domains->save($domain->changeRules(
        ScheduleRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_day' => 6],
            'periodical' => [
                'enabled' => true,
                'period' => 'month',
                'periodLength' => 1,
            ],
        ]),
        $scene->clock->now(),
    ));
    $scene->addCourse(10, [101, 102]);
    $scene->addCourse(20, [201, 202]);

    $planRules = PlanRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_week' => 1],
    ]);

    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-01-29 00:00:00'),
        $planRules,
    );
    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-01-30 00:00:00'),
        $planRules,
    );

    $matrix = $scene->matrixQuery()->execute(
        [$domain->id()],
        new LocalDate('2026-02-01'),
        new LocalDate('2026-02-28'),
    );

    $conflictSlot = null;
    foreach ($matrix->domains[0]->days as $day) {
        foreach ($day->slots as $slot) {
            $data = $slot->toArray();
            if (($data['conflict'] ?? null) !== null) {
                $conflictSlot = $data;
                break 2;
            }
        }
    }

    expect($conflictSlot)->not->toBeNull()
        ->and($conflictSlot['entries'])->toHaveCount(2)
        ->and($conflictSlot['conflict'])->toContain('поверх');

    $preview = $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-02-01'),
        new LocalDate('2026-02-28'),
        [],
    )->toArray();

    $previewConflict = null;
    foreach ($preview['days'] as $day) {
        foreach ($day['slots'] as $slot) {
            if (($slot['conflict'] ?? null) !== null) {
                $previewConflict = $slot;
                break 2;
            }
        }
    }

    expect($previewConflict)->not->toBeNull()
        ->and($previewConflict['conflict'])->toContain('поверх');
});

it('штампует независимые шаблоны виртуальных курсов и показывает конфликт', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);

    $mathRules = PlanRules::fromArray([
        'version' => 1,
        'weeklyRhythm' => [
            'MO' => [1, 2],
            'WE' => [1, 2],
            'FR' => [3],
        ],
    ]);
    $trudyRules = PlanRules::fromArray([
        'version' => 1,
        'limits' => [
            'max_lessons_per_day' => 2,
            'max_lessons_per_week' => 2,
        ],
        'aggregation' => [
            'size' => 2,
            'min_days_between' => 0,
            'min_lessons_between' => 0,
        ],
        'preferences' => [
            'day_position' => ['value' => 0, 'weight' => 1],
        ],
        'weeklyRhythm' => [
            'MO' => [1, 2],
        ],
    ]);

    $preview = $scene->sandboxPreviewQuery()->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2027-01-31'),
        [
            new SandboxVirtualPlan(
                key: 'math',
                title: 'Математика',
                lessonsCount: 50,
                dateFrom: $scene->moscow('2026-12-21 15:00:00'),
                rules: $mathRules,
            ),
            new SandboxVirtualPlan(
                key: 'trudy',
                title: 'труды',
                lessonsCount: 10,
                dateFrom: $scene->moscow('2026-12-21 11:00:00'),
                rules: $trudyRules,
            ),
        ],
    )->toArray();

    $slotsByKey = [];
    foreach ($preview['days'] as $day) {
        foreach ($day['slots'] as $slot) {
            if (($slot['conflict'] ?? null) === null) {
                continue;
            }

            $slot['date'] = $day['date'];
            $slotsByKey[$day['date'] . ' ' . $slot['start_local']] = $slot;
        }
    }

    expect($slotsByKey)->not->toBeEmpty()
        ->and($slotsByKey['2026-12-28 08:00']['conflict'] ?? null)->toBeString()
        ->and($slotsByKey['2026-12-28 08:00']['entries'])->toHaveCount(2);
});

it('отменяет ручные перестановки всех курсов при включении периодичности', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);

    $domain = $scene->domains->save($domain->changeRules(
        ScheduleRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_day' => 6],
            'periodical' => [
                'enabled' => false,
                'period' => 'week',
                'periodLength' => 1,
            ],
        ]),
        $scene->clock->now(),
    ));
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        PlanRules::fromArray([
            'version' => 1,
            'manualSchedules' => [
                '10:1' => '2026-12-21T10:00:00+03:00',
            ],
        ]),
    );

    expect($scene->plans->findById($plan->id())->rules()->manualSchedules()->isEmpty())
        ->toBeFalse();

    $scene->updateRuleAction()->execute(
        new UserId(5),
        $domain->id(),
        ScheduleRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_day' => 6],
            'periodical' => [
                'enabled' => true,
                'period' => 'week',
                'periodLength' => 1,
            ],
        ]),
    );

    $updatedDomain = $scene->domains->findById($domain->id());
    $updatedPlan = $scene->plans->findById($plan->id());

    expect($updatedDomain?->rules()->periodical()->enabled)->toBeTrue()
        ->and($updatedPlan?->rules()->manualSchedules()->isEmpty())->toBeTrue()
        ->and($updatedPlan?->rules()->toArray())->not->toHaveKey('manualSchedules');
});

it('ставит оба урока агрегата в понедельник через перерыв 5 минут', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-28 00:00:00'),
        PlanRules::fromArray([
            'version' => 1,
            'limits' => [
                'max_lessons_per_day' => 2,
                'max_lessons_per_week' => 2,
            ],
            'aggregation' => ['size' => 2],
            'weeklyRhythm' => ['MO' => [3, 4]],
        ]),
    );

    $planned = $scene->calculator->planAll($domain)[$plan->id()->value];
    $starts = array_map(
        static fn ($occurrence): string => $occurrence->interval->start
            ->setTimezone(new DateTimeZone('Europe/Moscow'))
            ->format('Y-m-d H:i'),
        $planned->occurrences(),
    );

    expect($starts)->toBe([
        '2026-12-28 09:30',
        '2026-12-28 10:15',
    ]);
});

it('возвращает формальный пустой трейс для периодического слота', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );

    $data = $scene->slotExplanationQuery()
        ->execute($domain, new LocalDate('2026-12-21'), '08:00', [])
        ->toArray();

    expect($data['entries'])->not->toBeEmpty()
        ->and($data['entries'][0]['explanation']['summary'])->toBe('')
        ->and($data['entries'][0]['explanation']['steps'])->toBe([])
        ->and($data['entries'][0]['explanation']['algorithm']['blocks'])->toBe([])
        ->and($data['entries'][0]['explanation']['algorithm']['manual_starts'])->toBe([]);
});

it('отдаёт образец цикла без дат, с днями недели и слотами', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $query = new GetScheduleCycleTemplateQuery(
        $scene->plans,
        $scene->sandboxPreviewQuery(),
    );

    $result = $query->execute($domain, [
        new SandboxVirtualPlan(
            key: 'vp-1',
            title: 'Курс',
            lessonsCount: 2,
            dateFrom: $scene->moscow('2026-12-21 00:00:00'),
            rules: PlanRules::none(),
        ),
    ])->toArray();

    $firstDay = $result['weeks'][0]['days'][0];
    $firstSlot = $firstDay['slots'][0];

    expect($result['weeks'])->toHaveCount(1)
        ->and($firstDay)->toHaveKey('weekday')
        ->and($firstDay)->not->toHaveKey('date')
        ->and($firstDay['weekday'])->toBe('MO')
        ->and($firstSlot['start_local'])->toBe('08:00')
        ->and($firstSlot['end_local'])->toBe('08:40')
        ->and($firstSlot)->not->toHaveKey('start')
        ->and($firstSlot)->not->toHaveKey('end')
        ->and($firstSlot['entries'][0]['plan_key'])->toBe('vp-1');
});

it('отдаёт n недель цикла, если расписание задано на несколько недель', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $domain = $scene->domains->save($domain->changeRules(
        ScheduleRules::fromArray([
            'version' => 1,
            'availability_mode' => 'lessons_breaks',
            'lesson_schedule' => [
                'weekdays' => ['MO'],
                'weeks' => [
                    [
                        'start_time' => '08:00',
                        'lessons' => [['duration' => 40, 'break' => 5]],
                    ],
                    [
                        'start_time' => '09:00',
                        'lessons' => [['duration' => 40, 'break' => 5]],
                    ],
                ],
            ],
            'limits' => ['max_lessons_per_day' => 6],
            'periodical' => ['enabled' => true, 'period' => 'week', 'periodLength' => 1],
        ]),
        $scene->clock->now(),
    ));

    $query = new GetScheduleCycleTemplateQuery(
        $scene->plans,
        $scene->sandboxPreviewQuery(),
    );
    $result = $query->execute($domain, [
        new SandboxVirtualPlan(
            key: 'vp-1',
            title: 'Курс',
            lessonsCount: 2,
            dateFrom: $scene->moscow('2026-12-21 00:00:00'),
            rules: PlanRules::none(),
        ),
    ])->toArray();

    expect($result['period_length'])->toBe(2)
        ->and($result['weeks'])->toHaveCount(2)
        ->and($result['weeks'][0]['days'][0]['slots'][0]['start_local'])->toBe('08:00')
        ->and($result['weeks'][1]['days'][0]['slots'][0]['start_local'])->toBe('09:00');
});

it('помечает праздничный день и отдаёт название праздника', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $domain = $scene->domains->save($domain->changeRules(
        ScheduleRules::fromArray([
            'version' => 1,
            'holidays' => ['01-07'],
            'limits' => ['max_lessons_per_day' => 6],
        ]),
        $scene->clock->now(),
    ));

    $query = new GetScheduleSandboxPreviewQuery(
        $scene->plans,
        $scene->catalog,
        $scene->calculator,
        $scene->coursePlanner,
        $scene->schedulePlanner,
        730,
        366,
        new HolidayNameResolver([
            'official' => [
                'dates' => [
                    ['date' => '01-07', 'title' => 'Рождество Христово'],
                ],
            ],
        ]),
    );

    $data = $query->execute(
        $domain,
        new LocalDate('2027-01-07'),
        new LocalDate('2027-01-07'),
        [],
    )->toArray();

    expect($data['days'][0]['holiday'])->toBeTrue()
        ->and($data['days'][0]['holiday_title'])->toBe('Рождество Христово');
});

it('запрещает ручные постановки в периодичном домене', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    expect(fn () => $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        PlanRules::fromArray([
            'version' => 1,
            'manualSchedules' => [
                '10:1' => '2026-12-21T10:00:00+03:00',
            ],
        ]),
    ))->toThrow(InvalidScheduleConstraint::class);
});
