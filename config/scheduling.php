<?php

declare(strict_types=1);

$holiday = static fn (string $date, string $title): array => [
    'date' => $date,
    'title' => $title,
];

$holidays = static function (array $items) use ($holiday): array {
    $result = [];
    foreach ($items as $date => $title) {
        $result[] = $holiday((string) $date, (string) $title);
    }

    return $result;
};

$officialHolidays = $holidays([
    '01-01' => 'Новый год',
    '01-02' => 'Новогодние каникулы',
    '01-03' => 'Новогодние каникулы',
    '01-04' => 'Новогодние каникулы',
    '01-05' => 'Новогодние каникулы',
    '01-06' => 'Новогодние каникулы',
    '01-07' => 'Рождество Христово',
    '01-08' => 'Новогодние каникулы',
    '02-23' => 'День защитника Отечества',
    '03-08' => 'Международный женский день',
    '05-01' => 'Праздник Весны и Труда',
    '05-09' => 'День Победы',
    '06-12' => 'День России',
    '11-04' => 'День народного единства',
]);

$orthodoxHolidays = $holidays([
    '01-07' => 'Рождество Христово',
    '01-19' => 'Крещение Господне',
    '02-15' => 'Сретение Господне',
    '04-07' => 'Благовещение Пресвятой Богородицы',
    '07-07' => 'Рождество Иоанна Предтечи',
    '07-12' => 'День святых первоверховных апостолов Петра и Павла',
    '08-19' => 'Преображение Господне',
    '08-28' => 'Успение Пресвятой Богородицы',
    '09-21' => 'Рождество Пресвятой Богородицы',
    '09-27' => 'Воздвижение Креста Господня',
    '10-14' => 'Покров Пресвятой Богородицы',
    '11-04' => 'День Казанской иконы Божией Матери',
    '12-04' => 'Введение во храм Пресвятой Богородицы',
]);

// Даты мусульманских и еврейских праздников зависят от лунного календаря
// и не имеют фиксированного дня в григорианском году.
$muslimHolidays = [];

$jewishHolidays = [];

$otherReligionHolidays = $holidays([
    '01-14' => 'Макара-Санкранти (индуизм)',
    '03-21' => 'Навруз (зороастризм)',
    '04-13' => 'Вайсакхи (сикхизм)',
    '12-25' => 'Рождество Христово (католицизм и протестантизм)',
]);

return [
    /*
    |--------------------------------------------------------------------------
    | Базовый календарь и горизонт планирования (docs/scheduler.md §2.5)
    |--------------------------------------------------------------------------
    |
    | MVP-реализация WorkingCalendar конфигурационная: рабочая неделя,
    | локальные окна уроков и глобальный список праздников (Y-m-d).
    | Праздник закрывает локальный день любого домена.
    |
    */
    'calendar' => [
        'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
        'windows' => [
            ['from' => '08:00', 'to' => '20:00'],
        ],
        // Официальные нерабочие праздничные дни РФ (ст. 112 ТК РФ) —
        // фиксированные даты, повторяющиеся каждый год.
        'holidays' => array_map(
            static fn (array $holiday): string => $holiday['date'],
            $officialHolidays,
        ),
        'holiday_titles' => array_column($officialHolidays, 'title', 'date'),
    ],

    // Наборы праздников по тематикам для выбора в настройках домена.
    // dates — массив пар {date: "MM-DD", title: "Название"} для праздников
    // с фиксированной ежегодной датой.
    'holiday_sets' => [
        'official' => [
            'title' => 'Официальные праздники России',
            'dates' => $officialHolidays,
        ],
        'orthodox' => [
            'title' => 'Православные праздники',
            'dates' => $orthodoxHolidays,
        ],
        'muslim' => [
            'title' => 'Мусульманские праздники',
            'dates' => $muslimHolidays,
        ],
        'jewish' => [
            'title' => 'Еврейские праздники',
            'dates' => $jewishHolidays,
        ],
        'other' => [
            'title' => 'Праздники других религий',
            'dates' => $otherReligionHolidays,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Шаблоны настроек учебного домена
    |--------------------------------------------------------------------------
    |
    | Предсохранённые варианты правил (docs/scheduler.md §2.4.4). Возвращаются
    | фронтенду через GET /api/schedule/domain-templates. Каждый шаблон — полный
    | валидный набор ScheduleRules; применение заменяет rules домена.
    |
    */
    'domain_templates' => [
        'school' => [
            'title' => 'Школа',
            'description' => 'Уроки по 45 минут, 8 занятий в день, длинные перемены после 2 и 3 урока.',
            'rules' => [
                'version' => 1,
                'availability_mode' => 'lessons_breaks',
                'lesson_schedule' => [
                    'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
                    'weeks' => [[
                        'start_time' => '08:00',
                        'lessons' => [
                            ['duration' => 45, 'break' => 10],
                            ['duration' => 45, 'break' => 20],
                            ['duration' => 45, 'break' => 20],
                            ['duration' => 45, 'break' => 10],
                            ['duration' => 45, 'break' => 10],
                            ['duration' => 45, 'break' => 10],
                            ['duration' => 45, 'break' => 10],
                            ['duration' => 45, 'break' => 10],
                        ],
                    ]],
                ],
                'limits' => ['max_lessons_per_day' => 8],
            ],
        ],
        'college' => [
            'title' => 'Колледж',
            'description' => 'Уроки по 35 минут, 6 занятий в день, перемена 15 минут после 3 урока.',
            'rules' => [
                'version' => 1,
                'availability_mode' => 'lessons_breaks',
                'lesson_schedule' => [
                    'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
                    'weeks' => [[
                        'start_time' => '08:00',
                        'lessons' => [
                            ['duration' => 35, 'break' => 10],
                            ['duration' => 35, 'break' => 10],
                            ['duration' => 35, 'break' => 15],
                            ['duration' => 35, 'break' => 10],
                            ['duration' => 35, 'break' => 10],
                            ['duration' => 35, 'break' => 10],
                        ],
                    ]],
                ],
                'limits' => ['max_lessons_per_day' => 6],
            ],
        ],
        'university' => [
            'title' => 'Вуз',
            'description' => 'Пары по 90 минут, 5 занятий в день, перерыв 40 минут после 2 занятия.',
            'rules' => [
                'version' => 1,
                'availability_mode' => 'lessons_breaks',
                'lesson_schedule' => [
                    'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
                    'weeks' => [[
                        'start_time' => '08:00',
                        'lessons' => [
                            ['duration' => 90, 'break' => 15],
                            ['duration' => 90, 'break' => 40],
                            ['duration' => 90, 'break' => 15],
                            ['duration' => 90, 'break' => 15],
                            ['duration' => 90, 'break' => 15],
                        ],
                    ]],
                ],
                'limits' => ['max_lessons_per_day' => 5],
            ],
        ],
    ],

    // Предел, за которым CoursePlanner выбрасывает доменную ошибку
    // (docs/scheduler.md §2.5.3).
    'horizon_days' => 730,
];
