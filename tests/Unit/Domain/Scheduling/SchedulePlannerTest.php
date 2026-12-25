<?php

declare(strict_types=1);

use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\Scheduling\Services\SchedulePlanner;
use App\Domain\Scheduling\Services\WorkingCalendar;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Domain\Scheduling\ValueObjects\TimeInterval;

it('по умолчанию выдаёт 6 часовых слотов буднего дня 08:00–14:00 и переводит их в UTC', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');

    $result = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        legacyHourlyDomainRules(),
        PlanRules::none(),
        PlanObject::course(1),
    );

    expect($result->slots())->toHaveCount(6)
        ->and($result->slots()[0]->start->format('H:i'))->toBe('05:00')
        ->and($result->slots()[0]->start->setTimezone($tz->toDateTimeZone())->format('H:i'))->toBe('08:00')
        ->and($result->slots()[5]->start->setTimezone($tz->toDateTimeZone())->format('H:i'))->toBe('13:00');
});

it('пересекает базовый календарь с правилом домена', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['TH'], 'windows' => [['from' => '09:00', 'to' => '12:00']]],
        ],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);

    $result = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        $rules,
        PlanRules::none(),
        PlanObject::course(1),
    );

    expect($result->slots())->toHaveCount(3)
        ->and($result->slots()[0]->start->setTimezone($tz->toDateTimeZone())->format('H:i'))->toBe('09:00')
        ->and($result->slots()[2]->start->setTimezone($tz->toDateTimeZone())->format('H:i'))->toBe('11:00');
});

it('исключения плана сужают окна и могут закрыть день', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');

    $planRules = PlanRules::fromArray([
        'version' => 1,
        'exceptions' => [
            ['date' => '2026-12-21', 'windows' => [['from' => '10:00', 'to' => '12:00']]],
            ['date' => '2026-12-17', 'windows' => []],
        ],
    ]);

    $monday = $planner->slotsFor(
        new LocalDate('2026-12-21'),
        $tz,
        legacyHourlyDomainRules(),
        $planRules,
        PlanObject::course(1),
    );
    $thursday = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        legacyHourlyDomainRules(),
        $planRules,
        PlanObject::course(1),
    );

    expect($monday->slots())->toHaveCount(2)
        ->and($monday->slots()[0]->start->setTimezone($tz->toDateTimeZone())->format('H:i'))->toBe('10:00')
        ->and($thursday->slots())->toBe([]);
});

it('запрещённая дата закрывает конкретный день', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'unavailable_dates' => ['2026-12-17'],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);

    $result = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        $rules,
        PlanRules::none(),
        PlanObject::course(1),
    );

    expect($result->slots())->toBe([]);
});

it('пустой windows исключения ничего не добавляет и не закрывает день', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['TH'], 'windows' => [['from' => '09:00', 'to' => '11:00']]],
        ],
        'exceptions' => [['date' => '2026-12-17', 'windows' => []]],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);

    $result = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        $rules,
        PlanRules::none(),
        PlanObject::course(1),
    );

    expect($result->slots())->toHaveCount(2);
});

it('учитывает дневную ёмкость домена вместе с занятыми слотами', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');
    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_minutes_per_day' => 180],
    ]);
    $moscow = new DateTimeZone('Europe/Moscow');

    $occupied = [
        occupiedSlot(new TimeInterval(
            new DateTimeImmutable('2026-12-17 08:00:00', $moscow),
            new DateTimeImmutable('2026-12-17 09:00:00', $moscow),
        )),
    ];

    $result = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        $rules,
        PlanRules::none(),
        PlanObject::course(1),
        $occupied,
    );

    expect($result->slots())->toHaveCount(2)
        ->and($result->slots()[0]->start->setTimezone($moscow)->format('H:i'))->toBe('09:00')
        ->and($result->slots()[1]->start->setTimezone($moscow)->format('H:i'))->toBe('10:00');
});

it('не ограничивает день по минутам, если max_minutes_per_day равен 0', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [[
            'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
            'windows' => [['from' => '08:00', 'to' => '20:00']],
        ]],
        'limits' => [
            'max_minutes_per_day' => 0,
            'max_lessons_per_day' => 100,
        ],
    ]);

    $result = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        $rules,
        PlanRules::none(),
        PlanObject::course(1),
    );

    expect($result->slots())->toHaveCount(12);
});

it('не отдаёт слоты раньше date_from', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $result = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        legacyHourlyDomainRules(),
        PlanRules::none(),
        PlanObject::course(1),
        notBefore: new DateTimeImmutable('2026-12-17 10:30:00', $moscow),
    );

    expect($result->slots())->toHaveCount(3)
        ->and($result->slots()[0]->start->setTimezone($moscow)->format('H:i'))->toBe('11:00');
});

it('предметное правило ограничивает окна', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [[
            'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
            'windows' => [['from' => '08:00', 'to' => '14:00']],
        ]],
        'subjects' => [[
            'object' => 'course',
            'object_id' => 42,
            'weekdays' => ['MO'],
            'windows' => [['from' => '09:00', 'to' => '11:00']],
        ]],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);

    $target = $planner->slotsFor(
        new LocalDate('2026-12-21'),
        $tz,
        $rules,
        PlanRules::none(),
        PlanObject::course(42),
    );
    $other = $planner->slotsFor(
        new LocalDate('2026-12-21'),
        $tz,
        $rules,
        PlanRules::none(),
        PlanObject::course(43),
    );

    expect($target->slots())->toHaveCount(2)
        ->and($target->slots()[0]->start->setTimezone($moscow)->format('H:i'))->toBe('09:00')
        ->and($other->slots())->toHaveCount(6);
});

it('применяет доступные диапазоны дат, конкретные даты и запреты', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'], 'windows' => [['from' => '08:00', 'to' => '14:00']]],
        ],
        'available_date_ranges' => [
            ['from' => '2026-12-21', 'to' => '2026-12-22', 'windows' => [['from' => '10:00', 'to' => '14:00']]],
        ],
        'exceptions' => [
            ['date' => '2026-12-22', 'windows' => [['from' => '09:00', 'to' => '11:00']]],
        ],
        'unavailable_date_ranges' => [
            ['from' => '2026-12-23', 'to' => '2026-12-23'],
        ],
        'unavailable_dates' => ['2026-12-24'],
        'unavailable_slots' => [
            ['date' => '2026-12-21', 'windows' => [['from' => '10:00', 'to' => '11:00']]],
        ],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);

    $monday = $planner->slotsFor(new LocalDate('2026-12-21'), $tz, $rules, PlanRules::none(), PlanObject::course(1));
    $tuesday = $planner->slotsFor(new LocalDate('2026-12-22'), $tz, $rules, PlanRules::none(), PlanObject::course(1));
    $blockedRange = $planner->slotsFor(new LocalDate('2026-12-23'), $tz, $rules, PlanRules::none(), PlanObject::course(1));
    $blockedDate = $planner->slotsFor(new LocalDate('2026-12-24'), $tz, $rules, PlanRules::none(), PlanObject::course(1));

    // Разрешающие слои объединяются: 08:00–14:00; слот 10:00–11:00 запрещён.
    expect($monday->slots())->toHaveCount(5)
        ->and($monday->slots()[0]->start->setTimezone($moscow)->format('H:i'))->toBe('08:00')
        ->and($monday->slots()[1]->start->setTimezone($moscow)->format('H:i'))->toBe('09:00')
        ->and($monday->slots()[2]->start->setTimezone($moscow)->format('H:i'))->toBe('11:00')
        // Вторник: недельные окна + диапазон + конкретная дата = 08:00–14:00.
        ->and($tuesday->slots())->toHaveCount(6)
        ->and($tuesday->slots()[0]->start->setTimezone($moscow)->format('H:i'))->toBe('08:00')
        ->and($blockedRange->slots())->toBe([])
        ->and($blockedDate->slots())->toBe([]);
});

it('конкретный слот открывает выходной, но только явно разрешённый слот', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'], 'windows' => [['from' => '08:00', 'to' => '14:00']]],
        ],
        'exceptions' => [
            ['date' => '2026-12-19', 'windows' => [['from' => '10:00', 'to' => '12:00']]],
        ],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);

    $saturday = $planner->slotsFor(new LocalDate('2026-12-19'), $tz, $rules, PlanRules::none(), PlanObject::course(1));
    $sunday = $planner->slotsFor(new LocalDate('2026-12-20'), $tz, $rules, PlanRules::none(), PlanObject::course(1));

    expect($saturday->slots())->toHaveCount(2)
        ->and($saturday->slots()[0]->start->setTimezone($moscow)->format('H:i'))->toBe('10:00')
        ->and($saturday->slots()[1]->start->setTimezone($moscow)->format('H:i'))->toBe('11:00')
        ->and($sunday->slots())->toBe([]);
});

it('праздник закрыт без явного разрешения датой/слотом, но открывается им', function () {
    $calendar = WorkingCalendar::create(
        [\App\Domain\Scheduling\ValueObjects\Weekday::Monday, \App\Domain\Scheduling\ValueObjects\Weekday::Tuesday, \App\Domain\Scheduling\ValueObjects\Weekday::Wednesday, \App\Domain\Scheduling\ValueObjects\Weekday::Thursday, \App\Domain\Scheduling\ValueObjects\Weekday::Friday],
        [new \App\Domain\Scheduling\ValueObjects\TimeWindow(8 * 60, 20 * 60)],
        ['2026-12-21', '2026-12-20'],
    );
    $planner = new SchedulePlanner($calendar);
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $closedRules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['MO', 'SU'], 'windows' => [['from' => '09:00', 'to' => '11:00']]],
        ],
        'holidays' => ['2026-12-21', '2026-12-20'],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);

    $openRules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['MO', 'SU'], 'windows' => [['from' => '09:00', 'to' => '11:00']]],
        ],
        'exceptions' => [
            ['date' => '2026-12-20', 'windows' => [['from' => '10:00', 'to' => '12:00']]],
        ],
        'holidays' => ['2026-12-20'],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);

    $closedHoliday = $planner->slotsFor(new LocalDate('2026-12-21'), $tz, $closedRules, PlanRules::none(), PlanObject::course(1));
    $openedHoliday = $planner->slotsFor(new LocalDate('2026-12-20'), $tz, $openRules, PlanRules::none(), PlanObject::course(1));

    // Понедельник-праздник: недельного правила недостаточно.
    expect($closedHoliday->slots())->toBe([])
        // Воскресенье-праздник явно открыто слотом: 09:00–11:00 ∪ 10:00–12:00.
        ->and($openedHoliday->slots())->toHaveCount(3)
        ->and($openedHoliday->slots()[0]->start->setTimezone($moscow)->format('H:i'))->toBe('09:00')
        ->and($openedHoliday->slots()[2]->start->setTimezone($moscow)->format('H:i'))->toBe('11:00');
});

it('явное недельное правило открывает выходной и часы вне базового календаря', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['SA'], 'windows' => [['from' => '21:00', 'to' => '23:00']]],
        ],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);

    $result = $planner->slotsFor(new LocalDate('2026-12-19'), $tz, $rules, PlanRules::none(), PlanObject::course(1));

    expect($result->slots())->toHaveCount(2)
        ->and($result->slots()[0]->start->setTimezone($moscow)->format('H:i'))->toBe('21:00')
        ->and($result->slots()[1]->start->setTimezone($moscow)->format('H:i'))->toBe('22:00');
});

it('запрещённые слоты сильнее разрешения даже без слоя availability', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'unavailable_slots' => [
            ['date' => '2026-12-17', 'windows' => [['from' => '10:00', 'to' => '12:00']]],
        ],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);

    $result = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        $rules,
        PlanRules::none(),
        PlanObject::course(1),
    );

    $starts = array_map(
        static fn ($slot): string => $slot->start->setTimezone($moscow)->format('H:i'),
        $result->slots(),
    );

    expect($starts)->toBe(['08:00', '09:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00', '19:00']);
});

it('берёт слоты из расписания уроков и перерывов', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability_mode' => 'lessons_breaks',
        'lesson_schedule' => [
            'weekdays' => ['MO'],
            'weeks' => [[
                'start_time' => '08:00',
                'lessons' => [
                    ['duration' => 45, 'break' => 10],
                    ['duration' => 45, 'break' => 5],
                ],
            ]],
        ],
        'limits' => ['max_lessons_per_day' => 6],
        'periodical' => ['enabled' => true, 'period' => 'week', 'periodLength' => 1],
    ]);

    $monday = $planner->slotsFor(
        new LocalDate('2026-12-21'),
        $tz,
        $rules,
        PlanRules::none(),
        PlanObject::course(1),
    );
    $tuesday = $planner->slotsFor(
        new LocalDate('2026-12-22'),
        $tz,
        $rules,
        PlanRules::none(),
        PlanObject::course(1),
    );

    $starts = array_map(
        static fn ($slot): string => $slot->start->setTimezone($moscow)->format('H:i'),
        $monday->slots(),
    );

    expect($monday->slots())->toHaveCount(2)
        ->and($starts)->toBe(['08:00', '08:55'])
        ->and($monday->slots()[0]->minutes())->toBe(45)
        ->and($monday->slots()[1]->minutes())->toBe(45)
        ->and($tuesday->slots())->toBe([]);
});

it('не закрывает день из глобального календаря, если его нет в праздниках домена', function () {
    $calendar = WorkingCalendar::create(
        [\App\Domain\Scheduling\ValueObjects\Weekday::Monday],
        [new \App\Domain\Scheduling\ValueObjects\TimeWindow(8 * 60, 20 * 60)],
        ['2026-12-21'],
    );
    $planner = new SchedulePlanner($calendar);

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['MO'], 'windows' => [['from' => '09:00', 'to' => '11:00']]],
        ],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);

    $result = $planner->slotsFor(
        new LocalDate('2026-12-21'),
        new Timezone('Europe/Moscow'),
        $rules,
        PlanRules::none(),
        PlanObject::course(1),
    );

    expect($result->slots())->not->toBe([]);
});

it('закрывает день, указанный в праздниках домена', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['TH'], 'windows' => [['from' => '08:00', 'to' => '14:00']]],
        ],
        'holidays' => ['2026-12-17'],
        'limits' => ['max_lessons_per_day' => 6],
        'periodical' => ['enabled' => false],
    ]);

    $result = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        $rules,
        PlanRules::none(),
        PlanObject::course(1),
    );

    expect($result->slots())->toBe([]);
});

it('для legacy периодичного домена выводит уроки по 40 минут и перерыв 5', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['TH'], 'windows' => [['from' => '08:00', 'to' => '10:00']]],
        ],
        'limits' => ['max_lessons_per_day' => 6],
        'periodical' => ['enabled' => true, 'period' => 'week', 'periodLength' => 1],
    ]);

    $result = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        $rules,
        PlanRules::none(),
        PlanObject::course(1),
    );

    $starts = array_map(
        static fn ($slot): string => $slot->start->setTimezone($moscow)->format('H:i'),
        $result->slots(),
    );

    expect($result->slots())->toHaveCount(2)
        ->and($starts)->toBe(['08:00', '08:45'])
        ->and($result->slots()[0]->minutes())->toBe(40)
        ->and($result->slots()[1]->minutes())->toBe(40);
});

it('в режиме windows делит окно на уроки от 30 до 60 минут', function () {
    $planner = new SchedulePlanner(WorkingCalendar::default());
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $makeRules = static fn (string $to): ScheduleRules => ScheduleRules::fromArray([
        'version' => 1,
        'availability_mode' => 'windows',
        'availability' => [
            ['weekdays' => ['TH'], 'windows' => [['from' => '09:00', 'to' => $to]]],
        ],
        'limits' => ['max_lessons_per_day' => 10],
        'periodical' => ['enabled' => false],
    ]);

    $hour = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        $makeRules('10:00'),
        PlanRules::none(),
        PlanObject::course(1),
    );
    $fortyFive = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        $makeRules('09:45'),
        PlanRules::none(),
        PlanObject::course(1),
    );
    $tooShort = $planner->slotsFor(
        new LocalDate('2026-12-17'),
        $tz,
        $makeRules('09:20'),
        PlanRules::none(),
        PlanObject::course(1),
    );

    expect($hour->slots())->toHaveCount(2)
        ->and($hour->slots()[0]->start->setTimezone($moscow)->format('H:i'))->toBe('09:00')
        ->and($hour->slots()[1]->start->setTimezone($moscow)->format('H:i'))->toBe('09:30')
        ->and($hour->slots()[0]->minutes())->toBe(30)
        ->and($fortyFive->slots())->toHaveCount(1)
        ->and($fortyFive->slots()[0]->minutes())->toBe(45)
        ->and($tooShort->slots())->toBe([]);
});
