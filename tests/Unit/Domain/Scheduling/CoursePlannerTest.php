<?php

declare(strict_types=1);

use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\Services\CoursePlanner;
use App\Domain\Scheduling\Services\SchedulePlanner;
use App\Domain\Scheduling\Services\WorkingCalendar;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Domain\Scheduling\ValueObjects\TimeInterval;
use App\Domain\Scheduling\ValueObjects\TimeWindow;
use App\Domain\Scheduling\ValueObjects\Weekday;

it('раскладывает уроки по порядку в пределах дня и считает date_to', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $schedule = $planner->plan(
        [101, 102, 103],
        new DateTimeImmutable('2026-12-17 00:00:00', $moscow),
        3,
        PlanRules::none(),
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    $occurrences = $schedule->occurrences();
    $local = static fn (DateTimeImmutable $moment): string => $moment->setTimezone($moscow)->format('Y-m-d H:i');

    expect($occurrences)->toHaveCount(3)
        ->and(array_map(static fn ($o): int => $o->lessonId, $occurrences))->toBe([101, 102, 103])
        ->and($local($occurrences[0]->interval->start))->toBe('2026-12-17 08:00')
        ->and($local($occurrences[2]->interval->end))->toBe('2026-12-17 11:00')
        ->and($local($schedule->dateTo()))->toBe('2026-12-17 11:00');
});

it('переносит хвост на следующие рабочие дни с учётом max_lessons_per_day', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $planRules = PlanRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_day' => 2],
    ]);

    $schedule = $planner->plan(
        [1, 2, 3, 4, 5],
        new DateTimeImmutable('2026-12-18 00:00:00', $moscow),
        5,
        $planRules,
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    $dates = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('Y-m-d'),
        $schedule->occurrences(),
    );

    // Пт 2 урока, Сб/Вс закрыты, Пн 2, Вт 1.
    expect($dates)->toBe(['2026-12-18', '2026-12-18', '2026-12-21', '2026-12-21', '2026-12-22'])
        ->and($schedule->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))->toBe('2026-12-22 09:00');
});

it('пересекает доступность домена с правилами плана и лимитом плана', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [[
            'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
            'windows' => [['from' => '09:00', 'to' => '11:00']],
        ]],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);
    $planRules = PlanRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_day' => 1],
    ]);

    $schedule = $planner->plan(
        [1, 2, 3],
        new DateTimeImmutable('2026-12-17 00:00:00', $moscow),
        3,
        $planRules,
        $rules,
        PlanObject::course(7),
        $tz,
    );

    $dates = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('Y-m-d'),
        $schedule->occurrences(),
    );

    // Чт 09–10, Пт 09–10, Пн 09–10.
    expect($dates)->toBe(['2026-12-17', '2026-12-18', '2026-12-21'])
        ->and($schedule->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))->toBe('2026-12-21 10:00');
});

it('учитывает исключение правил плана, закрывающее первый день', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $planRules = PlanRules::fromArray([
        'version' => 1,
        'exceptions' => [['date' => '2026-12-17', 'windows' => []]],
    ]);

    $schedule = $planner->plan(
        [1, 2, 3],
        new DateTimeImmutable('2026-12-17 00:00:00', $moscow),
        3,
        $planRules,
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    expect($schedule->occurrences()[0]->interval->start->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-18 08:00');
});

it('пропускает несуществующие слоты при весеннем DST-переходе', function () {
    $calendar = WorkingCalendar::create(
        Weekday::cases(),
        [new TimeWindow(0, 6 * 60)],
    );
    $planner = new CoursePlanner(new SchedulePlanner($calendar));
    $tz = new Timezone('Europe/Berlin');
    $berlin = new DateTimeZone('Europe/Berlin');

    $calendarRules = ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_minutes_per_day' => 720],
    ]);

    $schedule = $planner->plan(
        [1, 2, 3],
        new DateTimeImmutable('2026-03-29 00:00:00', $berlin),
        3,
        PlanRules::none(),
        $calendarRules,
        PlanObject::course(7),
        $tz,
    );

    $starts = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($berlin)->format('H:i'),
        $schedule->occurrences(),
    );

    // 02:00–03:00 в этот день не существует: слот пропущен.
    expect($starts)->toBe(['00:00', '03:00', '04:00'])
        ->and($schedule->dateTo()->setTimezone($berlin)->format('Y-m-d H:i'))->toBe('2026-03-29 05:00');
});

it('пропускает нечасовой слот при осеннем DST-переходе', function () {
    $calendar = WorkingCalendar::create(
        Weekday::cases(),
        [new TimeWindow(0, 6 * 60)],
    );
    $planner = new CoursePlanner(new SchedulePlanner($calendar));
    $tz = new Timezone('Europe/Berlin');
    $berlin = new DateTimeZone('Europe/Berlin');

    $calendarRules = ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_minutes_per_day' => 720],
    ]);

    $schedule = $planner->plan(
        [1, 2, 3, 4],
        new DateTimeImmutable('2026-10-25 00:00:00', $berlin),
        4,
        PlanRules::none(),
        $calendarRules,
        PlanObject::course(7),
        $tz,
    );

    $starts = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($berlin)->format('H:i'),
        $schedule->occurrences(),
    );

    // Локальные 02:00–03:00 длятся два абсолютных часа — как слот не берём.
    expect($starts)->toBe(['00:00', '01:00', '03:00', '04:00']);
});

it('учитывает занятость более ранних планов', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $occupied = [
        occupiedSlot(new TimeInterval(
            new DateTimeImmutable('2026-12-17 08:00:00', $moscow),
            new DateTimeImmutable('2026-12-17 09:00:00', $moscow),
        )),
        occupiedSlot(new TimeInterval(
            new DateTimeImmutable('2026-12-17 09:00:00', $moscow),
            new DateTimeImmutable('2026-12-17 10:00:00', $moscow),
        )),
    ];

    $schedule = $planner->plan(
        [1, 2, 3],
        new DateTimeImmutable('2026-12-17 00:00:00', $moscow),
        3,
        PlanRules::none(),
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
        $occupied,
    );

    $starts = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('H:i'),
        $schedule->occurrences(),
    );

    expect($starts)->toBe(['10:00', '11:00', '12:00']);
});

it('выдаёт агрегат из двух уроков двумя соседними слотами', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'subjects' => [[
            'object' => 'course',
            'object_id' => 42,
            'weekdays' => ['MO'],
            'windows' => [['from' => '09:00', 'to' => '11:00']],
        ]],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);
    $planRules = PlanRules::fromArray([
        'version' => 1,
        'aggregation' => ['size' => 2],
    ]);

    $schedule = $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        2,
        $planRules,
        $rules,
        PlanObject::course(42),
        $tz,
    );

    $occurrences = $schedule->occurrences();

    expect($occurrences)->toHaveCount(2)
        ->and($occurrences[0]->interval->end->getTimestamp())->toBe($occurrences[1]->interval->start->getTimestamp())
        ->and($occurrences[0]->interval->start->setTimezone($moscow)->format('H:i'))->toBe('09:00')
        ->and($occurrences[1]->interval->start->setTimezone($moscow)->format('H:i'))->toBe('10:00');
});

it('переносит агрегат целиком, если в дне не хватает слотов', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [
            ['weekdays' => ['MO'], 'windows' => [['from' => '09:00', 'to' => '10:00']]],
            ['weekdays' => ['TU'], 'windows' => [['from' => '09:00', 'to' => '11:00']]],
        ],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);
    $planRules = PlanRules::fromArray([
        'version' => 1,
        'aggregation' => ['size' => 2],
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

    $occurrences = $schedule->occurrences();

    expect($occurrences)->toHaveCount(2)
        ->and($occurrences[0]->interval->start->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-22 09:00')
        ->and($occurrences[1]->interval->start->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-22 10:00');
});

it('учитывает минимальное расстояние в днях и уроках между агрегатами', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $dayRules = PlanRules::fromArray([
        'version' => 1,
        'aggregation' => ['size' => 2, 'min_days_between' => 1],
    ]);
    $daySchedule = $planner->plan(
        [1, 2, 3, 4],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        4,
        $dayRules,
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );
    $dayDates = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('Y-m-d'),
        $daySchedule->occurrences(),
    );

    $lessonRules = PlanRules::fromArray([
        'version' => 1,
        'aggregation' => ['size' => 1, 'min_lessons_between' => 1],
    ]);
    $lessonSchedule = $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-17 00:00:00', $moscow),
        2,
        $lessonRules,
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );
    $lessonStarts = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('H:i'),
        $lessonSchedule->occurrences(),
    );

    // Первый блок в пн 21.12, затем один календарный день (вт) между блоками, второй — ср 23.12.
    expect($dayDates)->toBe(['2026-12-21', '2026-12-21', '2026-12-23', '2026-12-23'])
        // Между одиночными уроками минимум один свободный часовой слот.
        ->and($lessonStarts)->toBe(['08:00', '10:00']);
});

it('соблюдает min_lessons_between в часовых слотах', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $planRules = PlanRules::fromArray([
        'version' => 1,
        'aggregation' => ['size' => 1, 'min_lessons_between' => 2],
    ]);

    $schedule = $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        2,
        $planRules,
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    $starts = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('H:i'),
        $schedule->occurrences(),
    );

    // Два свободных часовых слота между уроками: 09:00–10:00 и 10:00–11:00.
    expect($starts)->toBe(['08:00', '11:00']);
});

it('соблюдает недельную ёмкость по календарной неделе Пн–Вс', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $planRules = PlanRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_week' => 2],
    ]);

    $schedule = $planner->plan(
        [1, 2, 3, 4],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        4,
        $planRules,
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    $dates = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('Y-m-d'),
        $schedule->occurrences(),
    );

    expect($dates)->toBe(['2026-12-21', '2026-12-21', '2026-12-28', '2026-12-28']);
});

it('размещает поместившуюся часть последнего агрегата недели и продолжает со следующей', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $planRules = PlanRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_week' => 5],
        'aggregation' => ['size' => 2, 'min_days_between' => 1],
    ]);

    $schedule = $planner->plan(
        [1, 2, 3, 4, 5, 6, 7],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        7,
        $planRules,
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    $starts = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('Y-m-d H:i'),
        $schedule->occurrences(),
    );

    // Пн — пара, Ср — пара, Пт — один оставшийся урок недели.
    // Следующая неделя начинается с нового полного агрегата.
    expect($starts)->toBe([
        '2026-12-21 08:00',
        '2026-12-21 09:00',
        '2026-12-23 08:00',
        '2026-12-23 09:00',
        '2026-12-25 08:00',
        '2026-12-28 08:00',
        '2026-12-28 09:00',
    ]);

    $comments = implode(' ', $schedule->comments());

    expect($comments)
        ->toContain('Уроки объединяются в агрегаты по 2')
        ->toContain('Не более 5 уроков в неделю.')
        ->toContain('Если остаток недели меньше размера агрегата')
        ->toContain('Между агрегатами требуется не менее 1 календарного дня.')
        ->toContain('Из-за недельного лимита агрегат уроков №5–6')
        ->toContain('в эту неделю помещён только урок №5')
        ->toContain('неделю 2026-12-21—2026-12-27');
});

it('считает min_days_between по календарным дням, включая выходные', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $planRules = PlanRules::fromArray([
        'version' => 1,
        'aggregation' => ['size' => 2, 'min_days_between' => 1],
    ]);

    $schedule = $planner->plan(
        [1, 2, 3, 4],
        new DateTimeImmutable('2026-12-25 00:00:00', $moscow),
        4,
        $planRules,
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    $starts = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('Y-m-d H:i'),
        $schedule->occurrences(),
    );

    // Пятница → понедельник: суббота и воскресенье считаются календарными днями.
    expect($starts)->toBe([
        '2026-12-25 08:00',
        '2026-12-25 09:00',
        '2026-12-28 08:00',
        '2026-12-28 09:00',
    ]);
});

it('недельная ритмичность приоритетнее min_days_between', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $planRules = PlanRules::fromArray([
        'version' => 1,
        'aggregation' => [
            'size' => 1,
            'min_days_between' => 2,
        ],
        'weeklyRhythm' => [
            'MO' => [3],
            'TU' => [2],
        ],
    ]);

    $schedule = $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        2,
        $planRules,
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    $starts = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('Y-m-d H:i'),
        $schedule->occurrences(),
    );

    // Ритм разрешает старт в понедельник и вторник, поэтому min_days_between
    // с двумя днями не должен запрещать вторник.
    expect($starts)->toBe([
        '2026-12-21 10:00',
        '2026-12-22 09:00',
    ])->and(implode(' ', $schedule->comments()))
        ->toContain('Недельная ритмичность имеет приоритет над `min_days_between`');
});

it('размещает уроки только в ритмичные старты и не добирает свободную ёмкость', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $planRules = PlanRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_week' => 5],
        'weeklyRhythm' => [
            'MO' => [3],
            'TU' => [2],
        ],
    ]);

    $schedule = $planner->plan(
        [1, 2, 3, 4, 5],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        5,
        $planRules,
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    $starts = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('Y-m-d H:i'),
        $schedule->occurrences(),
    );

    // Недельная ёмкость 5 не добирается вне ритма: только Пн-3 и Вт-2.
    expect($starts)->toBe([
        '2026-12-21 10:00',
        '2026-12-22 09:00',
        '2026-12-28 10:00',
        '2026-12-29 09:00',
        '2027-01-04 10:00',
    ]);
});

it('применяет ритм к началу агрегата, но не к его последующим урокам', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $planRules = PlanRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_week' => 5],
        'aggregation' => ['size' => 2],
        'weeklyRhythm' => [
            'MO' => [3],
        ],
    ]);

    $schedule = $planner->plan(
        [1, 2, 3, 4],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        4,
        $planRules,
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    $starts = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('Y-m-d H:i'),
        $schedule->occurrences(),
    );

    // Старт агрегата — только Пн-3; второй урок блока идёт следом, без ритма.
    expect($starts)->toBe([
        '2026-12-21 10:00',
        '2026-12-21 11:00',
        '2026-12-28 10:00',
        '2026-12-28 11:00',
    ]);
});

it('считает номер урока ритма по сетке домена, а не по окнам плана', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $planRules = PlanRules::fromArray([
        'version' => 1,
        'exceptions' => [[
            'date' => '2026-12-21',
            'windows' => [['from' => '10:00', 'to' => '14:00']],
        ]],
        'weeklyRhythm' => [
            'MO' => [3],
        ],
    ]);

    $schedule = $planner->plan(
        [1],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        1,
        $planRules,
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    expect($schedule->occurrences()[0]->interval->start->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 10:00');
});

it('применяет мягкие предпочтения позиции в дне и неделе', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $daySchedule = $planner->plan(
        [1],
        new DateTimeImmutable('2026-12-17 00:00:00', $moscow),
        1,
        PlanRules::fromArray([
            'version' => 1,
            'preferences' => ['day_position' => ['value' => 1.0, 'weight' => 1.0]],
        ]),
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    $weekSchedule = $planner->plan(
        [1],
        new DateTimeImmutable('2026-12-17 00:00:00', $moscow),
        1,
        PlanRules::fromArray([
            'version' => 1,
            'preferences' => ['week_position' => ['value' => 1.0, 'weight' => 1.0]],
        ]),
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    expect($daySchedule->occurrences()[0]->interval->start->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-17 13:00')
        // Неделя стартует в чт 17.12 после date_from: последний слот недели — пт 18.12 13:00.
        ->and($weekSchedule->occurrences()[0]->interval->start->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-18 13:00');
});

it('падает по горизонту, если уроки не помещаются', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'availability' => [[
            'weekdays' => ['MO'],
            'windows' => [['from' => '09:00', 'to' => '10:00']],
        ]],
        'limits' => ['max_minutes_per_day' => 1440],
    ]);

    expect(fn () => $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-17 00:00:00', $moscow),
        2,
        PlanRules::none(),
        $rules,
        PlanObject::course(7),
        $tz,
        occupied: [],
        horizonDays: 1,
    ))->toThrow(InvalidPlan::class);
});

it('отвергает пустой курс и слишком короткую duration', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $start = new DateTimeImmutable('2026-12-17 00:00:00', new DateTimeZone('Europe/Moscow'));

    expect(fn () => $planner->plan([], $start, 1, PlanRules::none(), legacyHourlyDomainRules(), PlanObject::course(7), $tz))
        ->toThrow(InvalidPlan::class);

    expect(fn () => $planner->plan([1, 2], $start, 1, PlanRules::none(), legacyHourlyDomainRules(), PlanObject::course(7), $tz))
        ->toThrow(InvalidPlan::class);
});

it('возвращает comments о ручных постановках и недельном ритме', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $manualSchedule = $planner->plan(
        [1],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        1,
        PlanRules::fromArray([
            'version' => 1,
            'manualSchedules' => [
                '7:1' => '2026-12-21T10:00:00+03:00',
            ],
        ]),
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
        manualStarts: [
            1 => new DateTimeImmutable('2026-12-21 10:00:00', $moscow),
        ],
    );

    $manualComments = implode(' ', $manualSchedule->comments());

    expect($manualComments)
        ->toContain('Ручные постановки (№1)')
        ->toContain('сохраняют естественный порядок')
        ->toContain('агрегаты не пересекают ручные уроки');

    $rhythmSchedule = $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        2,
        PlanRules::fromArray([
            'version' => 1,
            'weeklyRhythm' => [
                'MO' => [3],
                'TU' => [2],
            ],
        ]),
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    $rhythmComments = implode(' ', $rhythmSchedule->comments());

    expect($rhythmComments)
        ->toContain('Недельная ритмичность стартов агрегатов')
        ->toContain('Пн — 3')
        ->toContain('Вт — 2')
        ->toContain('свободная недельная ёмкость вне ритма не заполняется');
});

it('выбирает старт урока в разрешённый день по остальным правилам', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $schedule = $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        2,
        PlanRules::fromArray([
            'version' => 1,
            'weeklyRhythm' => [
                'MO' => [],
            ],
        ]),
        legacyHourlyDomainRules(720, 1, 0),
        PlanObject::course(7),
        $tz,
    );

    $starts = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('Y-m-d H:i'),
        $schedule->occurrences(),
    );

    expect($starts)->toBe(['2026-12-21 08:00', '2026-12-28 08:00']);
});

it('не добавляет comments для плана без особых правил', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $schedule = $planner->plan(
        [1, 2],
        new DateTimeImmutable('2026-12-21 00:00:00', $moscow),
        2,
        PlanRules::none(),
        legacyHourlyDomainRules(),
        PlanObject::course(7),
        $tz,
    );

    expect($schedule->comments())->toBe([]);
});

it('учитывает доменный лимит уроков в день', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $schedule = $planner->plan(
        [1, 2, 3, 4, 5],
        new DateTimeImmutable('2026-12-17 00:00:00', $moscow),
        5,
        PlanRules::none(),
        legacyHourlyDomainRules(720, 2, 0),
        PlanObject::course(7),
        $tz,
    );

    $dates = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('Y-m-d'),
        $schedule->occurrences(),
    );

    expect($dates)->toBe(['2026-12-17', '2026-12-17', '2026-12-18', '2026-12-18', '2026-12-21']);
});

it('учитывает доменный лимит уроков в неделю', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $schedule = $planner->plan(
        [1, 2, 3],
        new DateTimeImmutable('2026-12-17 00:00:00', $moscow),
        3,
        PlanRules::none(),
        legacyHourlyDomainRules(720, 0, 2),
        PlanObject::course(7),
        $tz,
    );

    $dates = array_map(
        static fn ($o): string => $o->interval->start->setTimezone($moscow)->format('Y-m-d'),
        $schedule->occurrences(),
    );

    expect($dates)->toBe(['2026-12-17', '2026-12-17', '2026-12-21']);
});

it('учитывает занятые уроки других планов в доменных лимитах', function () {
    $planner = new CoursePlanner(new SchedulePlanner(WorkingCalendar::default()));
    $tz = new Timezone('Europe/Moscow');
    $moscow = new DateTimeZone('Europe/Moscow');

    $occupied = [
        occupiedSlot(new TimeInterval(
            new DateTimeImmutable('2026-12-17 08:00:00', $moscow),
            new DateTimeImmutable('2026-12-17 09:00:00', $moscow),
        )),
        occupiedSlot(new TimeInterval(
            new DateTimeImmutable('2026-12-17 09:00:00', $moscow),
            new DateTimeImmutable('2026-12-17 10:00:00', $moscow),
        )),
    ];

    $schedule = $planner->plan(
        [1],
        new DateTimeImmutable('2026-12-17 00:00:00', $moscow),
        1,
        PlanRules::none(),
        legacyHourlyDomainRules(720, 0, 2),
        PlanObject::course(7),
        $tz,
        $occupied,
    );

    expect($schedule->occurrences()[0]->interval->start->setTimezone($moscow)->format('Y-m-d H:i'))
        ->toBe('2026-12-21 08:00');
});
