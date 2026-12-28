<?php

declare(strict_types=1);

use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\Scheduling\Services\CoursePlanner;
use App\Domain\Scheduling\Services\SchedulePlanner;
use App\Domain\Scheduling\Services\WorkingCalendar;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\OccupiedSlot;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Domain\Scheduling\ValueObjects\TimeInterval;

function constraintRules(array $limits, array $extra = []): ScheduleRules
{
    return ScheduleRules::fromArray(array_merge([
        'version' => 1,
        'availability' => [[
            'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
            'windows' => [['from' => '08:00', 'to' => '14:00']],
        ]],
        'limits' => array_merge(['max_lessons_per_day' => 6], $limits),
    ], $extra));
}

function plannerStarts(\App\Domain\Scheduling\ValueObjects\PlannedSchedule $schedule): array
{
    $moscow = new DateTimeZone('Europe/Moscow');

    return array_map(
        static fn ($occurrence): string => $occurrence->interval->start
            ->setTimezone($moscow)
            ->format('Y-m-d H:i'),
        $schedule->occurrences(),
    );
}

it('применяет жёсткий потолок сложности и запрет слота из матрицы', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = constraintRules([], [
        'slot_difficulty' => [
            'max' => ['MO' => ['1' => 0, '2' => 1.0]],
        ],
    ]);

    $schedule = $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        2,
        PlanRules::none(),
        $rules,
        PlanObject::course(7),
        $tz,
        lessonWeights: [2.5, 2.5],
    );

    // Понедельник: урок 1 запрещён, урок 2 с потолком 1.0 не вмещает вес 2.5,
    // поэтому первый урок встаёт только в слот 3 (10:00), второй — в 4 (11:00).
    expect(plannerStarts($schedule))->toBe([
        '2026-12-21 10:00',
        '2026-12-21 11:00',
    ]);
});

it('запрещает только урок с весом выше потолка, а не более лёгкий', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = constraintRules([], [
        'slot_difficulty' => [
            'max' => ['MO' => ['1' => 0, '2' => 3.0]],
        ],
    ]);

    $schedule = $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        2,
        PlanRules::none(),
        $rules,
        PlanObject::course(7),
        $tz,
        lessonWeights: [2.5, 2.5],
    );

    expect(plannerStarts($schedule))->toBe([
        '2026-12-21 09:00',
        '2026-12-21 10:00',
    ]);
});

it('ставит урок в слот с целевым весом, если это возможно', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = constraintRules([], [
        'slot_difficulty' => [
            'preferred' => ['MO' => ['2' => 2.5]],
        ],
    ]);

    $schedule = $planner->plan(
        [1],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        1,
        PlanRules::none(),
        $rules,
        PlanObject::course(7),
        $tz,
        lessonWeights: [2.5],
    );

    expect(plannerStarts($schedule))->toBe(['2026-12-21 09:00']);
});

it('ограничивает максимум уроков по дню недели', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = constraintRules([
        'max_lessons_per_day' => 6,
        'by_weekday' => ['MO' => ['max_lessons' => 1]],
    ]);

    $schedule = $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        2,
        PlanRules::none(),
        $rules,
        PlanObject::course(7),
        $tz,
    );

    expect(plannerStarts($schedule))->toBe([
        '2026-12-21 08:00',
        '2026-12-22 08:00',
    ]);
});

it('ограничивает суммарный вес за день и неделю', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = constraintRules([
        'max_weight_per_day' => 5.0,
    ]);

    $schedule = $planner->plan(
        [1, 2, 3],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        3,
        PlanRules::none(),
        $rules,
        PlanObject::course(7),
        $tz,
        lessonWeights: [2.5, 2.5, 2.5],
    );

    expect(plannerStarts($schedule))->toBe([
        '2026-12-21 08:00',
        '2026-12-21 09:00',
        '2026-12-22 08:00',
    ]);

    $weekRules = constraintRules([
        'max_weight_per_week' => 2.5,
        'max_lessons_per_week' => 20,
    ]);

    $weekSchedule = $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        2,
        PlanRules::none(),
        $weekRules,
        PlanObject::course(7),
        $tz,
        lessonWeights: [2.5, 2.5],
    );

    expect(plannerStarts($weekSchedule))->toBe([
        '2026-12-21 08:00',
        '2026-12-28 08:00',
    ]);
});

it('ограничивает число последовательных уроков подряд', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = constraintRules([], [
        'constraints' => ['max_consecutive_lessons' => 2],
    ]);

    $schedule = $planner->plan(
        [1, 2, 3],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        3,
        PlanRules::none(),
        $rules,
        PlanObject::course(7),
        $tz,
    );

    expect(plannerStarts($schedule))->toBe([
        '2026-12-21 08:00',
        '2026-12-21 09:00',
        '2026-12-21 11:00',
    ]);
});

it('ограничивает вес отрезка последовательных уроков', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = constraintRules([], [
        'constraints' => [
            'sequence' => ['enabled' => true, 'size' => 2, 'max_weight' => 4.0],
        ],
    ]);

    $schedule = $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        2,
        PlanRules::none(),
        $rules,
        PlanObject::course(7),
        $tz,
        lessonWeights: [2.5, 2.5],
    );

    expect(plannerStarts($schedule))->toBe([
        '2026-12-21 08:00',
        '2026-12-21 10:00',
    ]);
});

it('ограничивает окна в дне с учётом занятости других планов', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $occupied = [
        new OccupiedSlot(new TimeInterval(
            new DateTimeImmutable('2026-12-21 08:00:00', $moscow),
            new DateTimeImmutable('2026-12-21 09:00:00', $moscow),
        ), 2.5),
        new OccupiedSlot(new TimeInterval(
            new DateTimeImmutable('2026-12-21 10:00:00', $moscow),
            new DateTimeImmutable('2026-12-21 11:00:00', $moscow),
        ), 2.5),
    ];

    $rules = constraintRules([], [
        'constraints' => ['max_windows_per_day' => 1],
    ]);
    $planRules = PlanRules::fromArray([
        'version' => 1,
        'weeklyRhythm' => ['MO' => [5], 'TU' => [5], 'WE' => [5], 'TH' => [5], 'FR' => [5]],
    ]);

    $schedule = $planner->plan(
        [1],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        1,
        $planRules,
        $rules,
        PlanObject::course(7),
        $tz,
        $occupied,
    );

    expect(plannerStarts($schedule))->toBe(['2026-12-22 12:00']);
});

it('мягко распределяет уроки по дням для цели минимума', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = constraintRules([
        'max_lessons_per_day' => 6,
        'min_lessons_per_day' => 2,
    ]);

    $schedule = $planner->plan(
        [1, 2, 3],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        3,
        PlanRules::none(),
        $rules,
        PlanObject::course(7),
        $tz,
    );

    expect(plannerStarts($schedule))->toBe([
        '2026-12-21 08:00',
        '2026-12-22 08:00',
        '2026-12-23 08:00',
    ]);
});

it('режим компактного заполнения избегает окон и переносит блок на новый день', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = constraintRules([], ['fill_mode' => 'compact']);
    $planRules = PlanRules::fromArray([
        'version' => 1,
        'aggregation' => ['size' => 1, 'min_lessons_between' => 2],
    ]);

    $schedule = $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        2,
        $planRules,
        $rules,
        PlanObject::course(7),
        $tz,
    );

    expect(plannerStarts($schedule))->toBe([
        '2026-12-21 08:00',
        '2026-12-22 08:00',
    ]);
});

it('режим заполнения с конца дня выбирает последний слот', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = constraintRules([], ['fill_mode' => 'end']);

    $schedule = $planner->plan(
        [1],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        1,
        PlanRules::none(),
        $rules,
        PlanObject::course(7),
        $tz,
    );

    expect(plannerStarts($schedule))->toBe(['2026-12-21 13:00']);
});
