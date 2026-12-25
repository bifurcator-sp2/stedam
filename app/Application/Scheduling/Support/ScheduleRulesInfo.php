<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Support;

/**
 * Описание структуры learn_domains.rules для API (ключ info рядом с rules).
 *
 * info повторяет структуру ключей rules: для каждого поля указаны тип,
 * назначение, влияние на планирование и взаимные зависимости. Формат:
 *  - type — JSON-тип: string, integer, number, boolean, object, array;
 *  - required — поле обязательно;
 *  - default — значение по умолчанию;
 *  - allowed_values — допустимые значения;
 *  - fields — поля объекта (ключи соответствуют правилам);
 *  - items — описание элемента массива;
 *  - key — описание ключа динамического объекта;
 *  - additional_properties — описание значения динамического объекта;
 *  - affects — на что влияет параметр;
 *  - depends_on — пути параметров, с которыми есть взаимная зависимость.
 */
final class ScheduleRulesInfo
{
    /** @var list<string> */
    private const array WEEKDAYS = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    /**
     * @return array<string, mixed>
     */
    public static function toArray(): array
    {
        return [
            'version' => self::field('integer', 'Версия формата правил домена. Сейчас поддерживается только 1.', [
                'required' => true,
                'allowed_values' => [1],
                'affects' => 'Определяет разбор и валидацию остальных ключей.',
            ]),

            'availability' => self::arrayOf(
                self::object([
                    'weekdays' => self::weekdays('Дни недели, к которым применяется запись.', required: true),
                    'windows' => self::windows('Окна доступности в эти дни. Записи и окна объединяются (union).', default: []),
                ], 'Запись недельного шаблона доступности.'),
                'Недельная доступность. Записи объединяются (union). В режиме windows/legacy окна формируют слоты; в режиме lessons_breaks слоты задаёт lesson_schedule, а недельные окна на них не влияют.',
                [
                    'affects' => 'Формирует доступные слоты по умолчанию. Если ключ не задан, действует базовый календарь.',
                    'depends_on' => ['availability_mode', 'lesson_schedule'],
                ],
            ),

            'available_date_ranges' => self::arrayOf(
                self::object([
                    'from' => self::date('Начало диапазона (включительно).', required: true),
                    'to' => self::date('Конец диапазона (включительно).', required: true),
                    'windows' => self::windows('Окна, добавляемые на даты диапазона. Если не заданы, берутся общие окна availability, а без availability — окна базового календаря.'),
                    'weekdays' => self::weekdays('Если задано, диапазон действует только в перечисленные дни недели.'),
                ], 'Диапазон дат, добавляющий доступность.'),
                'Дополнительные доступные даты. Окна диапазона объединяются с остальными разрешениями и могут открывать выходные, праздники и часы вне базового календаря.',
                [
                    'affects' => 'Расширяет доступные даты/окна (union).',
                    'depends_on' => ['availability', 'availability_mode'],
                ],
            ),

            'exceptions' => self::arrayOf(
                self::object([
                    'date' => self::date('Локальная дата исключения.', required: true),
                    'windows' => self::windows('Окна этой даты. В правилах домена отсутствие windows открывает дату общими окнами; пустой массив ничего не добавляет. Закрытие даты — через unavailable_dates/unavailable_date_ranges.'),
                ], 'Исключение на конкретную дату.'),
                'Конкретные даты, открываемые сверх недельного шаблона и базового календаря.',
                ['affects' => 'Добавляет окна конкретной даты (union).'],
            ),

            'unavailable_date_ranges' => self::arrayOf(
                self::object([
                    'from' => self::date('Начало запрещённого диапазона (включительно).', required: true),
                    'to' => self::date('Конец запрещённого диапазона (включительно).', required: true),
                    'windows' => self::windows('Если windows не задан, диапазон закрывает день целиком. Если задан — из доступности вычитаются только эти интервалы.'),
                    'weekdays' => self::weekdays('Если задано, диапазон действует только в перечисленные дни недели.'),
                ], 'Запрет на диапазон дат.'),
                'Диапазоны дат, закрывающие день целиком или вычитающие отдельные интервалы. Запрет всегда сильнее разрешения.',
                [
                    'affects' => 'Уменьшает доступность; применяется после разрешающих слоёв.',
                    'depends_on' => ['availability'],
                ],
            ),

            'unavailable_dates' => self::arrayOf(
                self::field('string', 'Локальная дата YYYY-MM-DD.', ['format' => 'YYYY-MM-DD']),
                'Конкретные даты, закрытые целиком. Запрет сильнее любого разрешения.',
                ['affects' => 'Закрывает день для планирования.'],
            ),

            'unavailable_slots' => self::arrayOf(
                self::object([
                    'date' => self::date('Локальная дата.', required: true),
                    'windows' => self::windows('Запрещённые интервалы этой даты.', required: true),
                ], 'Запрет слотов конкретной даты.'),
                'Слоты конкретных дат, которые всегда вычитаются из итоговой доступности.',
                ['affects' => 'Запрещает отдельные интервалы; сильнее любого разрешения.'],
            ),

            'availability_mode' => self::field('string', 'Способ построения слотов: windows — делить окна доступности на уроки; lessons_breaks — брать уроки и перерывы из lesson_schedule. Отсутствие ключа — legacy-режим окон.', [
                'allowed_values' => ['windows', 'lessons_breaks'],
                'affects' => 'Определяет, какая часть правил формирует слоты и как работают лимиты ёмкости.',
                'depends_on' => ['lesson_schedule', 'periodical'],
            ]),

            'lesson_schedule' => self::object([
                'weekdays' => self::weekdays('Дни недели, к которым применяется недельная сетка. Дни, для которых задана индивидуальная сетка в days, также становятся учебными.'),
                'weeks' => self::arrayOf(
                    self::object([
                        'start_time' => self::time('Время начала первого урока дня.', required: true),
                        'lessons' => self::arrayOf(
                            self::object([
                                'duration' => self::field('integer', 'Длительность урока в минутах.', ['required' => true, 'default' => 40]),
                                'break' => self::field('integer', 'Перерыв после урока в минутах.', ['required' => true, 'default' => 5]),
                            ], 'Урок в сетке дня.'),
                            'Последовательность уроков и перерывов в этот день.',
                            ['required' => true],
                        ),
                        'days' => self::mapOf(
                            'Код дня недели (MO..SU).',
                            self::lessonDay('Индивидуальная сетка этого дня недели. Используется вместо общей сетки недели и делает день учебным.'),
                            'Индивидуальные сетки дней внутри этой недели цикла.',
                        ),
                    ], 'Неделя цикла расписания.'),
                    'Недели цикла. Если недель несколько, включается n-недельная периодичность: period=week, periodLength=число недель.',
                    ['required' => true],
                ),
            ], 'Расписание уроков и перерывов по неделям цикла (для availability_mode=lessons_breaks).', [
                'affects' => 'Задаёт время начала, длительность и перерывы слотов; от него зависят порядковые номера уроков для slot_difficulty и лимитов.',
                'depends_on' => ['availability_mode', 'periodical', 'slot_difficulty'],
            ]),

            'periodical' => self::object([
                'enabled' => self::field('boolean', 'Включает периодическое расписание. По умолчанию true.', ['default' => true]),
                'period' => self::field('string', 'Единица цикла: week (Пн–Вс), month (календарный месяц) или year (календарный год). По умолчанию week.', [
                    'allowed_values' => ['week', 'month', 'year'],
                    'default' => 'week',
                ]),
                'periodLength' => self::field('integer', 'Длина цикла в единицах period. Положительное целое, по умолчанию 1.', ['default' => 1]),
            ], 'Настройки периодичности расписания домена.', [
                'affects' => 'Периодический шаблон повторяется циклами. В периодичном домене план каждого курса штампуется независимо, а date-специфичные правила применяются к эталонному циклу. Непериодический домен строит расписание по датам и общим лимитам.',
                'depends_on' => ['lesson_schedule', 'availability_mode'],
            ]),

            'cycleOverrides' => self::arrayOf(
                self::object([
                    'plane_schedule_id' => self::field('integer', 'Идентификатор учебного плана (plane_schedules.id) в домене.', ['required' => true]),
                    'course_id' => self::field('integer', 'Идентификатор курса (object_id плана).', ['required' => true]),
                    'lesson_number' => self::field('integer', '1-based номер урока в штампе (для первого цикла совпадает с номером урока курса).', ['required' => true]),
                    'action' => self::field('string', 'Тип правки: move — перенос, remove — удаление, add — добавление.', [
                        'required' => true,
                        'allowed_values' => ['move', 'remove', 'add'],
                    ]),
                    'from' => self::field('object', 'Исходный слот штампа: {week, weekday, slot}. null для add.', ['required' => true]),
                    'to' => self::field('object', 'Целевой слот штампа: {week, weekday, slot}. null для remove.', ['required' => true]),
                ], 'Одна ручная правка штампа.'),
                'Ручные перестановки уроков в n-недельном штампе периодичного домена. Хранятся отдельным ключом свойств домена и применяются к готовому шаблону цикла после планировщика с полным приоритетом над правилами доступности, лимитами, агрегацией и ритмом. Правки последовательны: add/remove меняют нумерацию слотов для последующих операций. Применяются только в периодичном домене с period = week.',
                [
                    'affects' => 'Меняет слоты уроков в штампе; move/remove/add могут нарушать доступность, лимиты и другие правила. Записи адресуют план и курс домена; слот задаётся week (1-based неделя цикла), weekday (MO..SU) и slot (1-based урок дневной сетки lesson_schedule).',
                    'depends_on' => ['periodical', 'lesson_schedule'],
                ],
            ),

            'holidays' => self::arrayOf(
                self::field('string', 'Локальная дата YYYY-MM-DD или повторяющаяся дата MM-DD.', ['format' => 'YYYY-MM-DD | MM-DD']),
                'Праздничные дни домена. Только эти даты закрывают день, если дата не открыта явным разрешением.',
                [
                    'affects' => 'Закрывает день в календаре планирования. Наборы праздников из /api/schedule/holiday-sets автоматически не применяются и служат только источником для выбора дат.',
                ],
            ),

            'limits' => self::object([
                'max_minutes_per_day' => self::field('integer', 'Максимум минут занятий в день. 0 — не ограничивать; допустимо до 720.', [
                    'default' => 0,
                    'affects' => 'Ограничивает дневную ёмкость домена в минутах.',
                ]),
                'max_lessons_per_day' => self::field('integer', 'Общий максимум уроков в день для дней без переопределения в by_weekday. 0 — не ограничивать; для нового домена по умолчанию 6.', [
                    'default' => 6,
                    'affects' => 'Жёсткий лимит уроков домена в день; учитывает все планы.',
                    'depends_on' => ['by_weekday'],
                ]),
                'max_lessons_per_week' => self::field('integer', 'Максимум уроков домена в календарной неделе Пн–Вс. 0 — не ограничивать.', [
                    'default' => 0,
                    'affects' => 'Жёсткий недельный лимит уроков по всем планам.',
                ]),
                'min_lessons_per_day' => self::field('integer', 'Цель по минимуму уроков в день для дней без переопределения в by_weekday. 0 — без цели.', [
                    'default' => 0,
                    'affects' => 'Не жёсткое ограничение: влияет на score и попадает в отчёт о целях.',
                    'depends_on' => ['by_weekday', 'fill_mode'],
                ]),
                'max_weight_per_day' => self::field('number', 'Предел суммарного веса уроков в день. 0 — не ограничивать.', [
                    'default' => 0,
                    'affects' => 'Жёсткий лимит нагрузки; суммирует веса уроков всех планов и ручных постановок.',
                    'depends_on' => ['taxonomies.weight', 'by_weekday'],
                ]),
                'max_weight_per_week' => self::field('number', 'Предел суммарного веса уроков в календарной неделе. 0 — не ограничивать.', [
                    'default' => 0,
                    'affects' => 'Жёсткий недельный лимит нагрузки.',
                    'depends_on' => ['taxonomies.weight'],
                ]),
                'by_weekday' => self::mapOf(
                    'Код дня недели (MO..SU).',
                    self::object([
                        'max_lessons' => self::field('integer', 'Максимум уроков для этого дня недели. 0 — без ограничения; отсутствие ключа — использовать общий лимит.', ['default' => null]),
                        'min_lessons' => self::field('integer', 'Цель минимума уроков для этого дня недели. 0 — без цели; отсутствие ключа — использовать общую цель.', ['default' => null]),
                        'max_weight' => self::field('number', 'Предел суммарного веса для этого дня недели. 0 — без ограничения; отсутствие ключа — использовать общий лимит.', ['default' => null]),
                    ], 'Переопределения лимитов для дня недели.'),
                    'Дневные лимиты/цели по дням недели. Явное значение 0 перекрывает общий fallback и означает «без ограничения/без цели». Если max_lessons>0, min_lessons не может быть больше него.',
                ),
            ], 'Общедоменные лимиты и цели. 0 означает «не учитывать параметр». Нужен хотя бы один активный максимум: max_minutes_per_day, max_lessons_per_day, max_lessons_per_week, max_weight_per_day, max_weight_per_week или by_weekday.*.max_lessons/max_weight больше 0.', [
                'affects' => 'В непериодичном домене считаются по всем планам; в периодичном — в пределах шаблона каждого плана, кроме full-цели, которую проверяет отчёт по суммарному расписанию.',
                'depends_on' => ['taxonomies.weight', 'slot_difficulty', 'constraints', 'fill_mode'],
            ]),

            'subjects' => self::arrayOf(
                self::object([
                    'object' => self::field('string', 'Тип объекта плана; в MVP — course.', ['required' => true]),
                    'object_id' => self::field('integer', 'Идентификатор объекта (курса).', ['required' => true]),
                    'weekdays' => self::weekdays('Дни недели, в которые действует ограничение.', required: true),
                    'windows' => self::windows('Окна, доступные указанному объекту в эти дни.', required: true),
                ], 'Предметное ограничение для объекта плана.'),
                'Предметные ограничения: окна конкретного курса пересекаются с доменной доступностью.',
                ['affects' => 'Сужает доступные слоты для планов указанного курса.'],
            ),

            'slot_difficulty' => self::object([
                'max' => self::mapOf(
                    'Код дня недели (MO..SU).',
                    self::mapOf(
                        'Номер урока в дневной сетке (1-based, до 48).',
                        self::field('number', 'Жёсткий потолок веса урока. 0 — слот запрещён; положительное число — максимально допустимый вес; отсутствие записи — без ограничения.'),
                        'Потолки сложности уроков по дням недели.',
                    ),
                    'Жёсткие потолки веса урока по слотам.',
                    ['depends_on' => ['taxonomies.weight', 'lesson_schedule']],
                ),
                'preferred' => self::mapOf(
                    'Код дня недели (MO..SU).',
                    self::mapOf(
                        'Номер урока в дневной сетке (1-based, до 48).',
                        self::field('number', 'Целевой вес урока в слоте. Не больше max того же слота; для запрещённого слота (max=0) допустим только 0.'),
                        'Целевые веса уроков по слотам (мягкая оценка).',
                    ),
                    'Мягкая цель по весу урока в слоте. Не является ограничением: влияет на score близости веса к целевому.',
                    ['depends_on' => ['slot_difficulty.max', 'taxonomies.weight']],
                ),
            ], 'Профиль сложности слотов. Вес урока берётся из taxonomies.weight связанного узла; урок без веса считается имеющим вес 2.5.', [
                'affects' => 'max — жёсткое ограничение размещения и доступности слота; preferred — мягкая оценка. В периодичном домене применяется к каждому циклу; номера уроков считаются по сетке соответствующей недели цикла.',
                'depends_on' => ['lesson_schedule', 'periodical', 'taxonomies.weight'],
            ]),

            'constraints' => self::object([
                'max_consecutive_lessons' => self::field('integer', 'Максимум уроков подряд в одном дне по всем планам. 0 — без ограничения.', [
                    'default' => 0,
                    'affects' => 'Жёсткая проверка: после добавления блока нельзя превысить длину непрерывной занятой последовательности.',
                ]),
                'max_windows_per_day' => self::field('integer', 'Максимум свободных доступных слотов между занятиями в день. 0 — без ограничения.', [
                    'default' => 0,
                    'affects' => 'Жёсткая проверка по всем планам; слоты, запрещённые slot_difficulty.max=0, окнами не считаются.',
                    'depends_on' => ['slot_difficulty.max'],
                ]),
                'max_windows_per_week' => self::field('integer', 'Максимум окон в календарной неделе. 0 — без ограничения.', [
                    'default' => 0,
                    'affects' => 'Жёсткая проверка суммы окон по дням недели.',
                    'depends_on' => ['max_windows_per_day', 'slot_difficulty.max'],
                ]),
                'sequence' => self::object([
                    'enabled' => self::field('boolean', 'Включает предел суммарного веса последовательных уроков. По умолчанию true, если объект sequence задан.', ['default' => true]),
                    'size' => self::field('integer', 'Длина скользящего окна: 2–4 подряд идущих занятия.', ['allowed_values' => [2, 3, 4]]),
                    'max_weight' => self::field('number', 'Максимальная сумма весов в каждом окне size. Должна быть больше 0.'),
                ], 'Предел последовательной нагрузки.'),
            ], 'Структурные ограничения по дням/неделе. В непериодичном домене считаются по всем планам; в периодичном — в пределах шаблона каждого плана.', [
                'affects' => 'Жёсткие ограничения размещения блоков и занятости.',
                'depends_on' => ['taxonomies.weight'],
            ]),

            'fill_mode' => self::field('string', 'Режим заполнения: free — без дополнительных предпочтений; compact — мягко минимизировать окна; start/end — мягко предпочитать начало/конец дня, если у плана нет своего day_position; full — цель «заполнить все доступные слоты», проверяется только отчётом.', [
                'allowed_values' => ['free', 'compact', 'start', 'end', 'full'],
                'default' => 'free',
                'affects' => 'free/compact/start/end влияют на мягкий score; full влияет только на отчёт о целях. В периодичном домене предпочтения действуют в пределах шаблона каждого плана.',
                'depends_on' => ['limits.min_lessons_per_day'],
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function field(string $type, string $description, array $extra = []): array
    {
        return array_merge(['type' => $type, 'description' => $description], $extra);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function object(array $fields, string $description, array $extra = []): array
    {
        return self::field('object', $description, array_merge(['fields' => $fields], $extra));
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function arrayOf(array $item, string $description, array $extra = []): array
    {
        return self::field('array', $description, array_merge(['items' => $item], $extra));
    }

    /**
     * @param array<string, mixed> $value
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function mapOf(
        string $keyDescription,
        array $value,
        string $description,
        array $extra = [],
    ): array {
        return self::field('object', $description, array_merge([
            'key' => $keyDescription,
            'additional_properties' => $value,
        ], $extra));
    }

    private static function date(string $description, bool $required = false): array
    {
        $extra = ['format' => 'YYYY-MM-DD'];
        if ($required) {
            $extra['required'] = true;
        }

        return self::field('string', $description, $extra);
    }

    private static function time(string $description, bool $required = false): array
    {
        $extra = ['format' => 'HH:MM'];
        if ($required) {
            $extra['required'] = true;
        }

        return self::field('string', $description, $extra);
    }

    private static function weekdays(string $description, bool $required = false): array
    {
        $result = self::arrayOf(
            self::field('string', 'Код дня недели.', ['allowed_values' => self::WEEKDAYS]),
            $description,
        );
        if ($required) {
            $result['required'] = true;
        }

        return $result;
    }

    private static function windows(string $description, bool $required = false, mixed $default = null): array
    {
        $result = self::arrayOf(self::windowInfo(), $description);
        if ($required) {
            $result['required'] = true;
        }
        if ($default !== null) {
            $result['default'] = $default;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function windowInfo(): array
    {
        return self::object([
            'from' => self::time('Начало окна, HH:MM.', required: true),
            'to' => self::time('Конец окна [from, to); допускается 24:00.', required: true),
        ], 'Локальное окно времени в пределах суток.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function lessonDay(string $description): array
    {
        return self::object([
            'start_time' => self::time('Время начала первого урока этого дня.', required: true),
            'lessons' => self::arrayOf(
                self::object([
                    'duration' => self::field('integer', 'Длительность урока в минутах.', ['required' => true, 'default' => 40]),
                    'break' => self::field('integer', 'Перерыв после урока в минутах.', ['required' => true, 'default' => 5]),
                ], 'Урок в индивидуальной сетке дня.'),
                'Последовательность уроков и перерывов.',
                ['required' => true],
            ),
        ], $description);
    }
}
