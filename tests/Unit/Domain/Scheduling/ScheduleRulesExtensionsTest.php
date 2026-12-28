<?php

declare(strict_types=1);

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Domain\Scheduling\ValueObjects\Weekday;

it('разбирает матрицу сложности, лимиты по дням, ограничения и режим заполнения', function () {
    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'lesson_schedule' => [
            'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
            'weeks' => [[
                'start_time' => '08:00',
                'lessons' => [['duration' => 45, 'break' => 10]],
            ]],
        ],
        'limits' => [
            'max_lessons_per_day' => 6,
            'min_lessons_per_day' => 3,
            'max_lessons_per_week' => 30,
            'max_weight_per_day' => 16.0,
            'max_weight_per_week' => 80.0,
            'by_weekday' => [
                'MO' => ['max_lessons' => 7, 'min_lessons' => 4, 'max_weight' => 18.5],
                'SA' => ['max_lessons' => 0, 'min_lessons' => 0, 'max_weight' => 0],
            ],
        ],
        'slot_difficulty' => [
            'max' => ['MO' => ['1' => 3.0, '2' => 0]],
            'preferred' => ['MO' => ['1' => 2.5]],
        ],
        'constraints' => [
            'max_consecutive_lessons' => 4,
            'max_windows_per_day' => 1,
            'max_windows_per_week' => 3,
            'sequence' => ['enabled' => true, 'size' => 3, 'max_weight' => 12.0],
        ],
        'fill_mode' => 'compact',
    ]);

    expect($rules->minLessonsPerDay())->toBe(3)
        ->and($rules->minLessonsPerDayFor(Weekday::Monday))->toBe(4)
        ->and($rules->minLessonsPerDayFor(Weekday::Tuesday))->toBe(3)
        ->and($rules->maxLessonsPerDayFor(Weekday::Monday))->toBe(7)
        ->and($rules->maxLessonsPerDayFor(Weekday::Tuesday))->toBe(6)
        ->and($rules->maxLessonsPerDayFor(Weekday::Saturday))->toBe(0)
        ->and($rules->maxWeightPerDayFor(Weekday::Monday))->toBe(18.5)
        ->and($rules->maxWeightPerDayFor(Weekday::Tuesday))->toBe(16.0)
        ->and($rules->maxWeightPerWeek())->toBe(80.0)
        ->and($rules->difficultyProfile()->maxWeight(Weekday::Monday, 1))->toBe(3.0)
        ->and($rules->difficultyProfile()->isForbidden(Weekday::Monday, 2))->toBeTrue()
        ->and($rules->difficultyProfile()->preferredWeight(Weekday::Monday, 1))->toBe(2.5)
        ->and($rules->constraints()->maxConsecutiveLessons())->toBe(4)
        ->and($rules->constraints()->maxWindowsPerDay())->toBe(1)
        ->and($rules->constraints()->sequence()?->size)->toBe(3)
        ->and($rules->constraints()->sequence()?->maxWeight)->toBe(12.0)
        ->and($rules->fillMode())->toBe('compact');

    expect(ScheduleRules::fromArray($rules->toArray())->toArray())->toBe($rules->toArray());
});

it('новый лимит веса сам по себе является активным ограничением', function () {
    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_weight_per_week' => 40],
    ]);

    expect($rules->maxWeightPerWeek())->toBe(40.0)
        ->and($rules->maxLessonsPerDay())->toBe(0);
});

it('отвергает противоречивые новые настройки', function () {
    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_day' => 6, 'min_lessons_per_day' => 7],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'limits' => [
            'max_lessons_per_day' => 6,
            'by_weekday' => ['MO' => ['max_lessons' => 2, 'min_lessons' => 3]],
        ],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_day' => 6],
        'slot_difficulty' => ['max' => ['MO' => ['1' => 0]], 'preferred' => ['MO' => ['1' => 2.5]]],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_day' => 6],
        'slot_difficulty' => ['max' => ['MO' => ['1' => 2.0]], 'preferred' => ['MO' => ['1' => 3.0]]],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_day' => 6],
        'slot_difficulty' => ['max' => ['MO' => ['1' => -1]]],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_day' => 6],
        'constraints' => ['sequence' => ['enabled' => true, 'size' => 1, 'max_weight' => 5]],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_day' => 6],
        'fill_mode' => 'random',
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_day' => 6],
        'slot_difficulty' => ['max' => ['XX' => ['1' => 2]]],
    ]))->toThrow(InvalidScheduleConstraint::class);
});

it('разбирает индивидуальную сетку дня и отдаёт её слоты', function () {
    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability_mode' => 'lessons_breaks',
        'lesson_schedule' => [
            'weekdays' => ['MO', 'TU'],
            'weeks' => [[
                'start_time' => '08:00',
                'lessons' => [
                    ['duration' => 45, 'break' => 10],
                    ['duration' => 45, 'break' => 10],
                ],
                'days' => [
                    'MO' => [
                        'start_time' => '09:00',
                        'lessons' => [['duration' => 30, 'break' => 5]],
                    ],
                ],
            ]],
        ],
        'limits' => ['max_lessons_per_day' => 6],
    ]);

    expect($rules->lessonSchedule()?->slotsFor(Weekday::Monday, 0)[0]->toArray())
        ->toBe(['from' => '09:00', 'to' => '09:30'])
        ->and($rules->lessonSchedule()?->slotsFor(Weekday::Tuesday, 0))->toHaveCount(2)
        ->and($rules->lessonSchedule()?->slotsFor(Weekday::Wednesday, 0))->toBe([]);

    $serialized = $rules->toArray();
    expect($serialized['lesson_schedule']['weeks'][0]['days']['MO']['start_time'])->toBe('09:00');
});

it('делает день с индивидуальной сеткой учебным даже вне weekdays', function () {
    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability_mode' => 'lessons_breaks',
        'lesson_schedule' => [
            'weekdays' => ['MO'],
            'weeks' => [[
                'start_time' => '08:00',
                'lessons' => [['duration' => 45, 'break' => 5]],
                'days' => [
                    'SA' => ['start_time' => '10:00', 'lessons' => [['duration' => 40, 'break' => 5]]],
                ],
            ]],
        ],
        'limits' => ['max_lessons_per_day' => 6],
    ]);

    expect($rules->lessonSchedule()?->slotsFor(Weekday::Saturday, 0)[0]->startMinute)->toBe(600);
});

it('применяет weekdays и windows к диапазонам дат', function () {
    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [[
            'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
            'windows' => [['from' => '08:00', 'to' => '14:00']],
        ]],
        'available_date_ranges' => [[
            'from' => '2027-01-04',
            'to' => '2027-01-10',
            'weekdays' => ['SA'],
            'windows' => [['from' => '10:00', 'to' => '12:00']],
        ]],
        'unavailable_date_ranges' => [[
            'from' => '2027-01-04',
            'to' => '2027-01-10',
            'weekdays' => ['MO'],
            'windows' => [['from' => '09:00', 'to' => '10:00']],
        ]],
        'limits' => ['max_minutes_per_day' => 720],
    ]);

    $availability = $rules->availability();

    expect($availability->hasExplicitAllowFor(new LocalDate('2027-01-09')))->toBeTrue()
        ->and($availability->hasExplicitAllowFor(new LocalDate('2027-01-04')))->toBeFalse()
        ->and($availability->isUnavailableDate(new LocalDate('2027-01-04')))->toBeFalse()
        ->and($availability->unavailableWindowsFor(new LocalDate('2027-01-04'))[0]->toArray())
        ->toBe(['from' => '09:00', 'to' => '10:00'])
        ->and($availability->unavailableWindowsFor(new LocalDate('2027-01-05')))->toBe([])
        ->and(ScheduleRules::fromArray($rules->toArray())->toArray())->toBe($rules->toArray());
});
