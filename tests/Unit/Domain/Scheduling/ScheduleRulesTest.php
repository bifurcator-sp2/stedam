<?php

declare(strict_types=1);

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Domain\Scheduling\ValueObjects\TimeWindow;
use App\Domain\Scheduling\ValueObjects\Weekday;

it('по умолчанию даёт Пн–Пт 08:00–14:00 и лимит 720 минут', function () {
    $rules = ScheduleRules::defaultForDomain();

    expect($rules->maxMinutesPerDay())->toBe(720)
        ->and($rules->availability()->windowsFor(new LocalDate('2027-01-04'))[0]->toArray())
        ->toBe(['from' => '08:00', 'to' => '14:00'])
        ->and($rules->availability()->windowsFor(new LocalDate('2027-01-02')))->toBe([]);
});

it('разбирает правило домена v1: окна, исключения, лимит и предметы', function () {
    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'], 'windows' => [['from' => '09:00', 'to' => '15:00']]],
        ],
        'exceptions' => [
            ['date' => '2027-01-02', 'windows' => [['from' => '10:00', 'to' => '12:00']]],
        ],
        'limits' => ['max_minutes_per_day' => 720],
        'subjects' => [
            [
                'object' => 'course',
                'object_id' => 42,
                'weekdays' => ['MO'],
                'windows' => [['from' => '09:00', 'to' => '11:00']],
            ],
        ],
    ]);

    expect($rules->maxMinutesPerDay())->toBe(720)
        ->and($rules->availability()->windowsFor(new LocalDate('2027-01-04')))->toHaveCount(1)
        ->and($rules->availability()->windowsFor(new LocalDate('2027-01-02'))[0]->toArray())
        ->toBe(['from' => '10:00', 'to' => '12:00'])
        ->and($rules->availability()->windowsFor(new LocalDate('2027-01-03')))->toBe([]);

    $subjects = $rules->matchingSubjects(PlanObject::course(42));
    expect($subjects)->toHaveCount(1)
        ->and($subjects[0]->windowsForDate(new LocalDate('2027-01-04')))->toHaveCount(1)
        ->and($rules->matchingSubjects(PlanObject::course(43)))->toBe([]);

    // paired упразднён: поле отвергается как неизвестное.
    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'subjects' => [[
            'object' => 'course',
            'object_id' => 42,
            'weekdays' => ['MO'],
            'windows' => [['from' => '09:00', 'to' => '11:00']],
            'paired' => true,
        ]],
    ]))->toThrow(InvalidScheduleConstraint::class);
});

it('разбирает диапазоны дат, конкретные даты и запреты по слоям', function () {
    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'], 'windows' => [['from' => '08:00', 'to' => '14:00']]],
        ],
        'available_date_ranges' => [
            ['from' => '2027-01-04', 'to' => '2027-01-08', 'windows' => [['from' => '15:00', 'to' => '17:00']]],
            ['from' => '2027-01-10', 'to' => '2027-01-10'],
        ],
        'exceptions' => [
            ['date' => '2027-01-09', 'windows' => [['from' => '10:00', 'to' => '12:00']]],
        ],
        'unavailable_date_ranges' => [
            ['from' => '2027-01-05', 'to' => '2027-01-05'],
        ],
        'unavailable_dates' => ['2027-01-07'],
        'unavailable_slots' => [
            ['date' => '2027-01-04', 'windows' => [['from' => '09:00', 'to' => '10:00']]],
        ],
    ]);

    $availability = $rules->availability();

    // Разрешающие слои объединяются: недельное окно + окно диапазона.
    $monday = $availability->windowsFor(new LocalDate('2027-01-04'));
    expect($monday)->toHaveCount(2)
        ->and($monday[0]->toArray())->toBe(['from' => '08:00', 'to' => '14:00'])
        ->and($monday[1]->toArray())->toBe(['from' => '15:00', 'to' => '17:00'])
        // Запрещённый диапазон дат сильнее разрешающего.
        ->and($availability->windowsFor(new LocalDate('2027-01-05')))->toBe([])
        // Запрещённая конкретная дата.
        ->and($availability->windowsFor(new LocalDate('2027-01-07')))->toBe([])
        // Конкретный слот открывает субботу, закрытую недельным шаблоном.
        ->and($availability->windowsFor(new LocalDate('2027-01-09'))[0]->toArray())
        ->toBe(['from' => '10:00', 'to' => '12:00'])
        // Диапазон без windows открывает воскресенье общими окнами шаблона.
        ->and($availability->windowsFor(new LocalDate('2027-01-10'))[0]->toArray())
        ->toBe(['from' => '08:00', 'to' => '14:00'])
        // Запрещённые слоты отдаются отдельным слоем для вычитания.
        ->and($availability->unavailableWindowsFor(new LocalDate('2027-01-04'))[0]->toArray())
        ->toBe(['from' => '09:00', 'to' => '10:00']);

    // Сериализация сохраняет все слои без потерь.
    expect(ScheduleRules::fromArray($rules->toArray())->toArray())->toBe($rules->toArray());
});

it('исключение без windows открывает дату общими окнами шаблона', function () {
    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['MO', 'WE'], 'windows' => [['from' => '09:00', 'to' => '11:00']]],
        ],
        'exceptions' => [
            ['date' => '2027-01-02'],
        ],
    ]);

    expect($rules->availability()->windowsFor(new LocalDate('2027-01-02'))[0]->toArray())
        ->toBe(['from' => '09:00', 'to' => '11:00'])
        ->and($rules->toArray()['exceptions'][0])->toBe(['date' => '2027-01-02']);
});

it('запрет даты сильнее конкретного исключения', function () {
    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'exceptions' => [
            ['date' => '2027-01-12', 'windows' => [['from' => '09:00', 'to' => '12:00']]],
        ],
        'unavailable_dates' => ['2027-01-12'],
    ]);

    expect($rules->availability()->windowsFor(new LocalDate('2027-01-12')))->toBe([]);
});

it('отвергает некорректные диапазоны и запреты дат', function () {
    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'available_date_ranges' => [['from' => '2027-01-10', 'to' => '2027-01-01']],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'unavailable_date_ranges' => [['from' => '2027-01-10', 'to' => '2027-01-01']],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'unavailable_dates' => ['not-a-date'],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'unavailable_slots' => [['date' => '2027-01-10', 'windows' => [], 'extra' => true]],
    ]))->toThrow(InvalidScheduleConstraint::class);
});

it('отвергает правило без version и с неизвестными полями', function () {
    expect(fn () => ScheduleRules::fromArray([
        'limits' => ['max_minutes_per_day' => 720],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'mystery' => true,
    ]))->toThrow(InvalidScheduleConstraint::class);
});

it('отвергает выход лимита минут за сутки', function () {
    expect(fn () => ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_minutes_per_day' => 1441],
    ]))->toThrow(InvalidScheduleConstraint::class);
});

it('пустые правила плана — это отсутствие ограничений', function () {
    $planRules = PlanRules::fromArray([]);

    expect($planRules->isEmpty())->toBeTrue()
        ->and($planRules->maxLessonsPerDay())->toBeNull()
        ->and($planRules->toArray())->toBe([]);
});

it('разбирает правила плана v1 и считает лимит уроков', function () {
    $planRules = PlanRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['MO', 'WE'], 'windows' => [['from' => '16:00', 'to' => '20:00']]],
        ],
        'exceptions' => [
            ['date' => '2027-02-23', 'windows' => []],
        ],
        'limits' => ['max_lessons_per_day' => 2],
    ]);

    expect($planRules->maxLessonsPerDay())->toBe(2)
        ->and($planRules->availability()->windowsFor(new LocalDate('2027-02-22')))->toHaveCount(1)
        ->and($planRules->availability()->windowsFor(new LocalDate('2027-02-23')))->toBe([])
        ->and($planRules->availability()->windowsFor(new LocalDate('2027-02-24')))->toHaveCount(1)
        ->and($planRules->availability()->windowsFor(new LocalDate('2027-02-25')))->toBe([])
        ->and($planRules->isEmpty())->toBeFalse();
});

it('разбирает ёмкости, агрегацию и мягкие предпочтения плана', function () {
    $rules = PlanRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_day' => 2, 'max_lessons_per_week' => 8],
        'aggregation' => [
            'size' => 2,
            'min_days_between' => 1,
            'min_lessons_between' => 2,
        ],
        'preferences' => [
            'day_position' => ['value' => 0.0],
            'week_position' => ['value' => 0.5, 'weight' => 2.0],
        ],
    ]);

    expect($rules->maxLessonsPerDay())->toBe(2)
        ->and($rules->maxLessonsPerWeek())->toBe(8)
        ->and($rules->aggregation()->size)->toBe(2)
        ->and($rules->aggregation()->minDaysBetween)->toBe(1)
        ->and($rules->aggregation()->minLessonsBetween)->toBe(2)
        ->and($rules->dayPosition()?->value)->toBe(0.0)
        ->and($rules->dayPosition()?->weight)->toBe(1.0)
        ->and($rules->weekPosition()?->value)->toBe(0.5)
        ->and($rules->weekPosition()?->weight)->toBe(2.0);

    $restored = PlanRules::fromArray($rules->toArray());
    expect($restored->toArray())->toBe($rules->toArray())
        ->and($restored->isEmpty())->toBeFalse();
});

it('разбирает и сериализует manualSchedules плана', function () {
    $rules = PlanRules::fromArray([
        'version' => 1,
        'manualSchedules' => [
            '42:3' => '2027-01-12T09:00:00+03:00',
            '42:1' => '2027-01-12T08:00:00+03:00',
        ],
    ]);

    $entries = $rules->manualSchedules()->entriesForCourse('42');

    expect(array_keys($entries))->toBe([3, 1])
        ->and($entries[3]->format(DATE_ATOM))->toBe('2027-01-12T06:00:00+00:00')
        ->and($entries[1]->format(DATE_ATOM))->toBe('2027-01-12T05:00:00+00:00')
        ->and($rules->manualSchedules()->courseKeys())->toBe(['42'])
        ->and($rules->isEmpty())->toBeFalse()
        ->and($rules->toArray()['manualSchedules'])->toBe([
            '42:1' => '2027-01-12T05:00:00+00:00',
            '42:3' => '2027-01-12T06:00:00+00:00',
        ]);

    $restored = PlanRules::fromArray($rules->toArray());

    expect($restored->toArray())->toBe($rules->toArray());

    expect(fn () => $rules->manualSchedules()->entriesForCourse('43'))
        ->toThrow(InvalidScheduleConstraint::class);
});

it('разбирает и сериализует weeklyRhythm плана', function () {
    $rules = PlanRules::fromArray([
        'version' => 1,
        'weeklyRhythm' => [
            'TU' => [2],
            'MO' => [5, 3],
        ],
    ]);

    expect($rules->weeklyRhythm()->startsFor(Weekday::Monday))->toBe([3, 5])
        ->and($rules->weeklyRhythm()->startsFor(Weekday::Tuesday))->toBe([2])
        ->and($rules->weeklyRhythm()->allows(Weekday::Monday, 3))->toBeTrue()
        ->and($rules->weeklyRhythm()->allows(Weekday::Monday, 4))->toBeFalse()
        ->and($rules->weeklyRhythm()->allows(Weekday::Wednesday, 3))->toBeFalse()
        ->and($rules->isEmpty())->toBeFalse()
        ->and($rules->toArray()['weeklyRhythm'])->toBe([
            'MO' => [3, 5],
            'TU' => [2],
        ]);

    $restored = PlanRules::fromArray($rules->toArray());

    expect($restored->toArray())->toBe($rules->toArray());
});

it('отвергает некорректный weeklyRhythm', function () {
    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'weeklyRhythm' => ['XX' => [1]],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'weeklyRhythm' => ['MO' => 3],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'weeklyRhythm' => ['MO' => [0]],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'weeklyRhythm' => ['MO' => [3, 3]],
    ]))->toThrow(InvalidScheduleConstraint::class);
});

it('отвергает некорректные manualSchedules', function () {
    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'manualSchedules' => ['42' => '2027-01-12T09:00:00+03:00'],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'manualSchedules' => ['42:0' => '2027-01-12T09:00:00+03:00'],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'manualSchedules' => ['42:1' => '2027-01-12 09:00:00'],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'manualSchedules' => ['42:1' => 'not-a-date'],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'manualSchedules' => ['42:1' => 123],
    ]))->toThrow(InvalidScheduleConstraint::class);
});

it('отвергает некорректные агрегацию и предпочтения плана', function () {
    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'aggregation' => ['size' => 0],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'aggregation' => ['min_days_between' => -1],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'preferences' => ['day_position' => ['value' => 1.5]],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'preferences' => ['week_position' => ['value' => 0.5, 'weight' => -1]],
    ]))->toThrow(InvalidScheduleConstraint::class);

    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'preferences' => ['day_position' => ['value' => 0.5, 'extra' => true]],
    ]))->toThrow(InvalidScheduleConstraint::class);
});

it('отвергает неизвестные поля правил плана', function () {
    expect(fn () => PlanRules::fromArray([
        'version' => 1,
        'limits' => ['max_minutes_per_day' => 60],
    ]))->toThrow(InvalidScheduleConstraint::class);
});

it('объединяет и пересекает окна', function () {
    $a = TimeWindow::fromArray(['from' => '08:00', 'to' => '10:00']);
    $b = TimeWindow::fromArray(['from' => '10:00', 'to' => '12:00']);
    $c = TimeWindow::fromArray(['from' => '11:00', 'to' => '13:00']);

    expect(TimeWindow::union([$a, $b]))->toHaveCount(1)
        ->and(TimeWindow::union([$a, $b])[0]->startMinute)->toBe(480)
        ->and(TimeWindow::union([$a, $b])[0]->endMinute)->toBe(720)
        ->and(TimeWindow::intersectSets([$a, $b], [$c]))->toHaveCount(1)
        ->and(TimeWindow::intersectSets([$a, $b], [$c])[0]->startMinute)->toBe(660)
        ->and(TimeWindow::intersectSets([$a, $b], [$c])[0]->endMinute)->toBe(720);
});
