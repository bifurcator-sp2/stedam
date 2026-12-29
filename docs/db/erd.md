# ERD — структура базы данных

> **Срез схемы:** 2026-12-27, PostgreSQL 17, Laravel.
>
> В схеме 54 логические таблицы; физически их 60, потому что
> `requested_actions` партиционирована (корень, две ветки и четыре месячных
> листа). Документ снят с фактической БД после всех миграций и показывает
> физическую модель: имена таблиц, колонок, связей и ограничений.
> Бизнес-правила и жизненные циклы лежат в соседних спецификациях
> (ссылки — в конце документа).
>
> **Актуализация 2026-12-28:** таблица `course_assignments` удалена миграцией
> `2026_12_28_100000_drop_course_assignments_table`; упоминания ниже —
> исторический срез. Запись учеников на курс и прогресс — в
> `plane_schedules_users`.

Одни и те же таблицы повторяются в нескольких проекциях: каждая диаграмма
показывает свой контекст, а не изолированный кусок БД.

## 0. Обозначения

- **Сплошная линия** — реальный внешний ключ (FK) с указанной политикой
  `ON DELETE`.
- **Пунктирная линия** — логическая связь без FK: полиморфная привязка,
  дерево по `parent_id`, партиционирование или композитная ссылка на
  партиционированную таблицу.
- `?` в приложении А — колонка допускает `NULL`.
- `PK`, `FK`, `UQ`, `GEN` — первичный ключ, внешний ключ, одиночное
  UNIQUE-ограничение, generated-колонка.
- На диаграммах — ключевые поля. Полный состав колонок — в
  [приложении А](#приложение-а-состав-полей).
- Доменные таблицы ядра используют `timestamptz`. Ряд интеграционных и
  вендорских таблиц (`sessions`, `personal_access_tokens`, `notifications`,
  `push_subscriptions`, `allowed_devices`, `roles`, `permissions`) хранит
  время в обычном `timestamp`.

## 1. Пользователи и доступ

### 1.1 Пользователи, профиль и граф отношений

```mermaid
erDiagram
    users ||--o| user_data : "профиль 1:1"
    countries |o--o{ user_data : "страна (SET NULL)"
    countries ||--o{ country_translations : "переводы"
    users ||--o{ user_relations : "parent_user_id (CASCADE)"
    users ||--o{ user_relations : "child_user_id (CASCADE)"

    users {
        bigint id PK
        varchar name
        varchar email UK
        timestamptz email_verified_at
        varchar password
    }
    user_data {
        bigint id PK
        bigint user_id FK
        varchar first_name
        varchar last_name
        varchar middle_name
        smallint birth_year
        varchar gender
        varchar direction
        bigint country_id FK
        jsonb settings
    }
    countries {
        bigint id PK
        char iso2 UK
        char iso3
        varchar phone_code
        bool is_active
        timestamptz deleted_at
    }
    country_translations {
        bigint id PK
        bigint country_id FK
        varchar locale
        varchar name
    }
    user_relations {
        bigint id PK
        bigint parent_user_id FK
        bigint child_user_id FK
        varchar relation
        timestamptz active_from
        timestamptz active_to
    }
```

`users` — единственная таблица аккаунтов. Профиль вынесен в `user_data`
(1:1, `user_id` уникален), а связи между людьми — в `user_relations`.
`parent_user_id` — «хозяин» ребра, `child_user_id` — подчинённый;
`relation` хранит тип ребра (`teacher`, `parent`, …), ограничения на значения
на уровне БД нет. Короткий перечень типов и примеры — в
[комментарии к миграции](../../database/migrations/2026_11_12_100000_create_user_relations_table.php).

### 1.2 Сессии, токены, уведомления и устройства

```mermaid
erDiagram
    users |o..o{ sessions : "user_id, без FK"
    users ||..o{ personal_access_tokens : "tokenable, полиморфно"
    users ||--o{ push_subscriptions : "user_id (CASCADE)"
    users ||..o{ notifications : "notifiable, полиморфно"

    users {
        bigint id PK
        varchar email UK
    }
    sessions {
        varchar id PK
        bigint user_id
        varchar ip_address
        int last_activity
    }
    personal_access_tokens {
        bigint id PK
        varchar tokenable_type
        bigint tokenable_id
        varchar token UK
        timestamp expires_at
    }
    push_subscriptions {
        bigint id PK
        bigint user_id FK
        text endpoint
        varchar content_encoding
    }
    notifications {
        uuid id PK
        varchar type
        varchar notifiable_type
        bigint notifiable_id
        jsonb data
        timestamp read_at
    }
    allowed_devices {
        bigint id PK
        varchar device_id UK
        varchar description
    }
```

- `sessions` — стандартное хранилище сессий Laravel; `user_id` здесь без FK.
- `personal_access_tokens` — токены Sanctum, полиморфная пара
  `tokenable_type/tokenable_id`.
- `notifications` — стандартная таблица database-уведомлений Laravel:
  UUID-ключ, JSONB `data`, полиморфный получатель через
  `notifiable_type/notifiable_id`; FK нет.
- `push_subscriptions` — браузерные Web Push-подписки с уникальным
  `endpoint`; удаляются вместе с пользователем.
- `allowed_devices` — самостоятельный allowlist отпечатков устройств
  (`device_id` уникален), связи с пользователями нет.

### 1.3 Роли и права (Spatie Permission)

```mermaid
erDiagram
    users ||..o{ model_has_roles : "model_type/model_id"
    users ||..o{ model_has_permissions : "model_type/model_id"
    roles ||--o{ model_has_roles : "role_id (CASCADE)"
    roles ||--o{ role_has_permissions : "role_id (CASCADE)"
    permissions ||--o{ role_has_permissions : "permission_id (CASCADE)"
    roles ||--o{ role_translations : "role_id (CASCADE)"

    users {
        bigint id PK
        varchar email UK
    }
    roles {
        bigint id PK
        varchar name
        varchar guard_name
    }
    role_translations {
        bigint id PK
        bigint role_id FK
        varchar locale
        varchar label
    }
    permissions {
        bigint id PK
        varchar name
        varchar guard_name
    }
    role_has_permissions {
        bigint permission_id PK
        bigint role_id PK
    }
    model_has_roles {
        bigint role_id PK
        varchar model_type PK
        bigint model_id PK
    }
    model_has_permissions {
        bigint permission_id PK
        varchar model_type PK
        bigint model_id PK
    }
```

Стандартные таблицы Spatie: `roles` и `permissions` уникальны по паре
`(name, guard_name)`, а `model_has_roles` / `model_has_permissions` —
полиморфные назначения с композитным первичным ключом. `model_type` и
`model_id` не имеют FK. `role_translations` — приложение-овская локализация
ролей с уникальной парой `(role_id, locale)`.

## 2. Уроки, задания, таксономия

### 2.1 Уроки, блоки и задания

```mermaid
erDiagram
    users ||--o{ lessons : "user_id (CASCADE)"
    users |o--o{ blocks : "user_id (SET NULL)"
    users |o--o{ lesson_blocks : "user_id (NO ACTION)"
    lessons |o--o{ lesson_blocks : "lesson_id (CASCADE)"
    blocks |o--o{ lesson_blocks : "block_id (SET NULL)"
    lessons ||--o{ lesson_lesson_block_as_test : "lesson_id (CASCADE)"
    lesson_blocks ||--o{ lesson_lesson_block_as_test : "lesson_block_id (CASCADE)"
    lesson_types ||..o{ lessons : "type = code, без FK"
    lesson_types ||--o{ lesson_type_translations : "переводы"
    blocks ||..o{ file_sets : "полиморфно, model = Block"
    lesson_blocks ||..o{ file_sets : "полиморфно, model = LessonBlock"

    users {
        bigint id PK
        varchar email UK
    }
    lessons {
        bigint id PK
        bigint user_id FK
        varchar type
        bool published
        double complexity
        timestamptz deleted_at
    }
    lesson_blocks {
        bigint id PK
        bigint user_id FK
        bigint block_id FK
        bigint lesson_id FK
        int order
        bool is_proc
        double complexity
        timestamptz deleted_at
    }
    blocks {
        bigint id PK
        bigint user_id FK
        varchar code
        bool published
        bool is_test
        bool is_proc
    }
    lesson_lesson_block_as_test {
        bigint id PK
        bigint lesson_id FK
        bigint lesson_block_id FK
        int order
    }
    lesson_types {
        bigint id PK
        varchar code UK
        double next_lesson_threshold
    }
    lesson_type_translations {
        bigint id PK
        bigint lesson_type_id FK
        varchar locale
        varchar title
    }
    file_sets {
        bigint id PK
        varchar model
        bigint model_id
        varchar purpose
    }
```

Ключевая особенность — две роли таблицы `lesson_blocks`:

| Роль | Признак | Где живёт |
|---|---|---|
| Собственный блок урока | `lesson_id IS NOT NULL` | `lesson_blocks` |
| Глобальное обычное задание | `lesson_id IS NULL`, `is_proc = false` | `lesson_blocks` |
| Глобальное процедурное задание | `lesson_id IS NULL`, `is_proc = true` | `lesson_blocks` |

`lesson_blocks.user_id` и `lesson_blocks.lesson_id` допускают `NULL`;
`user_id` имеет политику `NO ACTION`, `lesson_id` — `CASCADE`. Позиция
глобального тестового задания внутри урока хранится в
`lesson_lesson_block_as_test` (там же `order`). Уникальность
`(lesson_id, order)` осталась, а старое ограничение
`(lesson_id, lesson_block_id)` было удалено миграцией
[2026_11_03_111300](../../database/migrations/2026_11_03_111300_remove_unique_LessonId_LessonBlockId_from_lesson_lesson_block_as_test.php).

`lessons.type` — строковый код из справочника `lesson_types`, а не FK на
него. Подробнее — в
[спецификации уроков](../lessons/lessons-domain-spec.md). `file_sets`
используются только моделями `Block` и `LessonBlock`.

### 2.2 Таксономия и связи с контентом

```mermaid
erDiagram
    users |o--o{ taxonomies : "user_id (SET NULL)"
    taxonomies ||--o{ taxonomy_translations : "taxonomy_id (CASCADE)"
    taxonomies |o--o{ taxonomies : "parent_id, без FK"
    lessons ||--o| lesson_taxonomy : "lesson_id (CASCADE, UNIQUE)"
    taxonomies ||--o{ lesson_taxonomy : "taxonomy_id (CASCADE)"
    lesson_blocks ||--o{ lesson_block_taxonomy : "lesson_block_id (CASCADE)"
    taxonomies ||--o{ lesson_block_taxonomy : "taxonomy_id (CASCADE)"

    users {
        bigint id PK
        varchar email UK
    }
    taxonomies {
        bigint id PK
        int parent_id
        int order
        bigint user_id FK
        varchar test_resolver
        double weight
        timestamptz deleted_at
    }
    taxonomy_translations {
        bigint id PK
        bigint taxonomy_id FK
        varchar locale
        varchar title
    }
    lessons {
        bigint id PK
        varchar title
    }
    lesson_taxonomy {
        bigint id PK
        bigint lesson_id FK
        bigint taxonomy_id FK
    }
    lesson_blocks {
        bigint id PK
        bigint lesson_id FK
    }
    lesson_block_taxonomy {
        bigint id PK
        bigint lesson_block_id FK
        bigint taxonomy_id FK
    }
```

`taxonomies` — дерево разделов знаний: корень имеет `parent_id = -1`, FK на
родителя нет. Мягкое удаление (`deleted_at`) и возможные «сироты» дерева —
предмет правил приложения. У узла есть `weight` (вес для планирования) и
`test_resolver` (путь к генератору заданий).

- `lesson_taxonomy` — у урока **не более одного** узла: `UNIQUE(lesson_id)`.
- `lesson_block_taxonomy` — у задания может быть несколько таксономий, но
  приложение разрешает привязку только глобальным заданиям
  (`lesson_blocks.lesson_id IS NULL`); на уровне БД такого CHECK нет.

### 2.3 Библиотека блоков и каталогов

```mermaid
erDiagram
    users |o--o{ blocks : "user_id (SET NULL)"
    users |o--o{ block_indexes : "user_id (SET NULL)"
    blocks ||--o{ block_translations : "block_id (CASCADE)"
    blocks ||--o{ block_block_index : "block_id (CASCADE)"
    block_indexes ||--o{ block_block_index : "block_index_id (CASCADE)"
    block_indexes ||--o{ block_index_translations : "block_index_id (CASCADE)"
    block_indexes |o--o{ block_indexes : "parent_id, без FK"
    blocks ||..o{ file_sets : "полиморфно, model = Block"

    users {
        bigint id PK
        varchar email UK
    }
    blocks {
        bigint id PK
        bigint user_id FK
        varchar code
        bool published
        bool is_test
        bool is_proc
    }
    block_translations {
        bigint id PK
        bigint block_id FK
        varchar locale
        varchar title
    }
    block_indexes {
        bigint id PK
        int parent_id
        int order
        bigint user_id FK
    }
    block_index_translations {
        bigint id PK
        bigint block_index_id FK
        varchar locale
        varchar title
    }
    block_block_index {
        bigint id PK
        bigint block_index_id FK
        bigint block_id FK
        int order
    }
    file_sets {
        bigint id PK
        varchar model
        bigint model_id
        varchar purpose
    }
```

`block_indexes` — дерево каталогов (тоже с `parent_id`, без FK), а
`block_block_index` — упорядоченное членство блоков в каталогах с
уникальной парой `(block_index_id, block_id)`. Узел имеет переводы; у
`block_index_translations` **нет** уникальности `(block_index_id, locale)` —
это отличается от остальных translation-таблиц.

## 3. Курсы

```mermaid
erDiagram
    users |o--o{ courses : "user_id (CASCADE; NULL = системный)"
    taxonomies |o--o{ courses : "tax_id (SET NULL)"
    courses ||--o{ course_themes : "course_id (CASCADE)"
    course_themes ||--o{ course_theme_lessons : "theme_id (CASCADE)"
    lessons ||--o{ course_theme_lessons : "lesson_id (CASCADE)"
    courses ||--o{ course_assignments : "course_id (CASCADE)"
    users ||--o{ course_assignments : "student_id (CASCADE)"
    users ||--o{ course_assignments : "assigned_by (RESTRICT)"

    users {
        bigint id PK
        varchar email UK
    }
    courses {
        bigint id PK
        bigint user_id FK
        bigint tax_id FK
        varchar title
        bool published
        double next_lesson_threshold
        double threshold_multipler
        timestamptz deleted_at
    }
    course_themes {
        bigint id PK
        bigint course_id FK
        varchar title
        int order
    }
    course_theme_lessons {
        bigint id PK
        bigint theme_id FK
        bigint lesson_id FK
        int order
    }
    lessons {
        bigint id PK
        varchar title
        varchar type
        bool published
    }
    taxonomies {
        bigint id PK
        int parent_id
    }
    course_assignments {
        bigint id PK
        bigint course_id FK
        bigint student_id FK
        bigint assigned_by FK
        double completion
        double grade
    }
```

- Курс имеет необязательного владельца: `courses.user_id IS NULL` означает
  системный курс.
- Темы упорядочены уникальностью `(course_id, order)`, уроки внутри темы —
  `(theme_id, order)`. Пара `(theme_id, lesson_id)` также уникальна.
- В `course_theme_lessons` больше **нет** `type_id` и `time_gap`: тип урока
  хранится в `lessons.type`, паузы удалены миграцией
  [2026_12_17_100000_drop_time_gap_columns](../../database/migrations/2026_12_17_100000_drop_time_gap_columns.php).
- `course_assignments` — legacy-механизм назначения курса. Записи таблицы
  сохраняются, но новая подсистема планирования их не использует; прогресс
  теперь живёт в `plane_schedules_users`. Пара `(course_id, student_id)`
  уникальна.

Подробности о темах, порядке уроков и порогах — в
[спецификации курсов](../course-domain-spec.md).

## 4. Прохождения и расписание

### 4.1 Прогресс по урокам

```mermaid
erDiagram
    users ||--o{ learns : "user_id (CASCADE)"
    lessons ||--o{ learns : "lesson_id (CASCADE)"
    users |o--o{ learns : "graded_by (SET NULL)"
    learns ||--o{ learn_statuses : "история (CASCADE)"
    lessons ||--o{ learn_statuses : "lesson_id (CASCADE)"
    learns ||--o{ learn_grades : "оценки, история (CASCADE)"
    users |o--o{ learn_grades : "grader_user_id (SET NULL)"
    learn_domains |o--o{ learns : "learn_domain_id (SET NULL)"

    users {
        bigint id PK
        varchar email UK
    }
    lessons {
        bigint id PK
        varchar title
    }
    learns {
        bigint id PK
        bigint user_id FK
        bigint lesson_id FK
        varchar status
        char lesson_snapshot
        timestamptz schedule_date
        timestamptz started_at
        timestamptz complete_date
        timestamptz archived_at
        bigint learn_domain_id FK
        bigint plane_schedule_id FK
    }
    learn_statuses {
        bigint id PK
        bigint learn_id FK
        bigint lesson_id FK
        varchar status
        timestamptz status_date
        timestamptz schedule_date
    }
    learn_grades {
        bigint id PK
        bigint learn_id FK
        varchar status
        double pre_grade
        double grade
        bigint grader_user_id FK
        jsonb grade_info
        timestamptz pre_grade_lease_until
    }
    learn_domains {
        bigint id PK
        bigint user_id FK
        varchar type
        varchar timezone
        jsonb rules
    }
```

- `learns.status` — денормализованный текущий статус;
  `learn_statuses` — append-only история смен статусов. У
  `learn_statuses` есть только `created_at`, без `updated_at`.
- `learn_grades` может содержать несколько строк на одно прохождение:
  это история и конвейер предварительной оценки. Актуальная строка
  выбирается по `updated_at DESC, id DESC` (см. `latestGrade()` в модели).
  У `learn_grades.pre_grade_info` тип `json`, а не `jsonb`; остальные JSON-
  поля здесь — `jsonb`.
- `learns` в домене не удаляется, а архивируется через `archived_at`
  (физическое удаление возможно каскадом при удалении пользователя или урока).
  SHA-256-хэш снапшота урока хранится в `lesson_snapshot`, а сами
  ответы/вопросы — в `answers`, `questions`, `grader_comment` (JSONB).
- `lessons` и `learns` связаны `CASCADE`; это же снимает `learn_statuses`
  и `learn_grades`.
- `learn_domains.type` ∈ `{personal, group.teacher, group.organization}`;
  личный домен и домен `group.teacher` — по одному на пользователя
  (частичные уникальные индексы).

### 4.2 Учебные планы и запись учеников

```mermaid
erDiagram
    users ||--o{ learn_domains : "владелец (CASCADE)"
    users ||--o{ plane_schedules : "user_id, создатель (CASCADE)"
    users |o--o{ plane_schedules : "teacher_id (SET NULL)"
    learn_domains ||--o{ plane_schedules : "learn_domain_id (RESTRICT)"
    plane_schedules ||--o{ plane_schedules_users : "запись ученика (CASCADE)"
    users ||--o{ plane_schedules_users : "user_id, ученик (CASCADE)"
    users ||--o{ plane_schedules_users : "scheduler_id (RESTRICT)"
    plane_schedules |o--o{ learns : "plane_schedule_id (SET NULL)"
    learn_domains |o--o{ learns : "learn_domain_id (SET NULL)"
    courses |o..o{ plane_schedules : "object = 'course', object_id"

    users {
        bigint id PK
        varchar email UK
    }
    learn_domains {
        bigint id PK
        bigint user_id FK
        varchar type
        varchar timezone
        jsonb rules
    }
    plane_schedules {
        bigint id PK
        bigint user_id FK
        bigint teacher_id FK
        bigint learn_domain_id FK
        varchar object
        bigint object_id
        timestamptz date_from
        int duration
        timestamptz date_to
        jsonb rules
        timestamptz deleted_at
    }
    plane_schedules_users {
        bigint id PK
        bigint plane_schedule_id FK
        bigint user_id FK
        bigint scheduler_id FK
        double completion
        double grade
        timestamptz deleted_at
    }
    learns {
        bigint id PK
        bigint user_id FK
        bigint lesson_id FK
        bigint learn_domain_id FK
        bigint plane_schedule_id FK
        varchar status
        timestamptz schedule_date
    }
    courses {
        bigint id PK
        varchar title
        bool published
    }
```

- `learn_domains` — домен обучения с часовым поясом и JSONB-правилами.
  Состав учеников домена отдельно не хранится: это объединение активных
  записей `plane_schedules_users` по его планам.
- `plane_schedules` — учебный план на интервал `[date_from, date_to)`.
  `object` — полиморфный тип объекта (в MVP только `course`), `object_id` —
  id курса; FK на курсы нет. Поле `duration` — часы процесса.
- Для одного домена и одного `(object, object_id)` не пересекающиеся
  интервалы обеспечивает exclusion-constraint
  `plane_schedules_object_overlap_exclude` (GIST, `WHERE deleted_at IS NULL`).
  На диаграмме ER он не виден.
- `plane_schedules_users` — единственный источник состава учеников плана и
  носитель агрегатов `completion`/`grade`. Активная запись уникальна по
  `(plane_schedule_id, user_id)` среди `deleted_at IS NULL`.
- `learns.plane_schedule_id` и `learn_domain_id` nullable: старые прохождения
  и одиночные (standalone) прохождения могут не иметь плана. Для новых
  прохождений их заполняет Application-слой.

Подробная модель расписаний — в [docs/scheduler.md](../scheduler.md).

## 5. Заявки на действия (`requested_actions`)

```mermaid
erDiagram
    users ||..o{ requested_actions : "user_id, без FK"
    requested_actions ||..o{ requested_action_votes : "id + complete + created_at, без FK"
    requested_actions ||..o{ requested_action_handle_attempts : "id + complete + created_at, без FK"
    users ||--o{ requested_action_votes : "responder_user_id (CASCADE)"

    users {
        bigint id PK
        varchar email UK
    }
    requested_actions {
        bigint id PK
        bigint user_id
        varchar handler
        jsonb payload
        varchar payload_hash
        varchar status
        varchar decision
        bool complete
        varchar error_code
        timestamptz created_at
        timestamptz updated_at
    }
    requested_action_votes {
        bigint id PK
        bigint requested_action_id
        bool requested_action_complete
        timestamptz requested_action_created_at
        bigint responder_user_id FK
        varchar decision
        timestamptz decided_at
    }
    requested_action_handle_attempts {
        bigint id PK
        bigint requested_action_id
        bool requested_action_complete
        timestamptz requested_action_created_at
        timestamptz started_at
        timestamptz finished_at
        varchar outcome
    }
```

`requested_actions` секционирована:

```mermaid
flowchart TB
    root["requested_actions<br/>PARTITION BY LIST (complete)"]
    active["requested_actions_active<br/>complete = false<br/>PARTITION BY RANGE (created_at)"]
    complete["requested_actions_complete<br/>complete = true<br/>PARTITION BY RANGE (created_at)"]
    activeLeaf["requested_actions_active_YYYY_MM<br/>уникальность user_id + handler + payload_hash"]
    completeLeaf["requested_actions_complete_YYYY_MM<br/>архив и retention"]

    root --> active
    root --> complete
    active --> activeLeaf
    complete --> completeLeaf
```

- Первичный ключ корня — `(id, complete, created_at)`: PostgreSQL требует
  включать все ключи партиционирования.
- Листья создаются помесячно; на дату среза существуют
  `..._active_2026_11`, `..._active_2026_12`, `..._complete_2026_11`,
  `..._complete_2026_12`.
- `payload_hash` — generated-колонка (`md5(payload::text) STORED`).
  Идемпотентность активной заявки обеспечивается уникальностью
  `(user_id, handler, payload_hash)` **на каждом активном листе**; на стыке
  месяцев возможны две активные заявки с одинаковым payload.
- FK на `users` у `requested_actions` нет; FK от голосов и попыток
  исполнения на заявку тоже нет — ссылка составная
  `(id, complete, created_at)`, потому что строка агрегата физически
  перемещается между партициями. Целостность и retention обеспечивает
  Application-слой.
- Голос фиксирован: `(requested_action_id, requested_action_complete,
  requested_action_created_at, responder_user_id)` уникальны.
- Значения `status`: `created`, `pending`, `approved`, `rejected`, `done`,
  `error`. `decision` (nullable): `accepted` / `declined`.

Полная схема и правила кворума — в
[requested-actions.md](../RequestedActions/requested-actions.md).

## 6. Health checks и эксплуатационные таблицы

```mermaid
flowchart LR
    history["health_checks<br/>append-only история"]
    current["health_check_states<br/>текущее состояние"]
    daily["health_checks_daily<br/>агрегат за сутки"]

    history -.-|"check_key"| current
    history -.-|"check_key"| daily
```

FK между этими таблицами нет: это три разных среза одного множества проверок,
связанных строковым `check_key`. `health_check_states` имеет PK `check_key`;
`health_checks_daily` уникальна по `(check_key, day)`; `health_checks` —
append-only история с индексом по `check_key` и времени. Подробности — в
[health-monitoring-spec.md](../health-monitoring-spec.md).

## 7. Справочник таблиц

### 7.1 Пользователи и доступ

| Таблица | Назначение и ограничения |
|---|---|
| `users` | Аккаунт: `name`, уникальный `email`, пароль, `remember_token`. Профиль — 1:1 `user_data`; роли — через Spatie. |
| `user_data` | Профиль: ФИО, год рождения, пол, направление, город, страна, JSONB `settings`. `user_id` уникален, `country_id` — `SET NULL`. |
| `countries` | Справочник стран: ISO-2/3, телефонный код, активность. `iso2` уникален, soft delete, переводы. |
| `country_translations` | Локализованные названия стран; `(country_id, locale)` уникальны. |
| `user_relations` | Граф «хозяин → подчинённый» с типом `relation` и периодом действия. `(parent_user_id, child_user_id, relation)` уникальны; значения `relation` не проверяются CHECK. |
| `roles` | Роли Spatie; `(name, guard_name)` уникальны. |
| `role_translations` | Локализация ролей (`label`, `description`); `(role_id, locale)` уникальны. |
| `permissions` | Права Spatie; `(name, guard_name)` уникальны. |
| `role_has_permissions` | Связь роль–право; композитный PK, оба FK `CASCADE`. |
| `model_has_roles` | Полиморфное назначение роли субъекту `(model_type, model_id)`; композитный PK; `role_id` — `CASCADE`, субъект без FK. |
| `model_has_permissions` | Полиморфное назначение права; композитный PK; `permission_id` — `CASCADE`, субъект без FK. |
| `allowed_devices` | Allowlist отпечатков устройств; `device_id` уникален, FK нет. |
| `sessions` | Сессии Laravel; пользователь не связан FK; индексы по `user_id` и `last_activity`. |
| `personal_access_tokens` | Токены Sanctum, полиморфная привязка к пользователю/модели; `token` уникален. |
| `push_subscriptions` | Web Push-подписки; `endpoint` уникален, `user_id` — `CASCADE`. |
| `notifications` | Database-уведомления Laravel: UUID, JSONB `data`, полиморфный получатель. FK нет; есть индексы получателя и trigram-поиск по `data->>'title'`. |
| `password_reset_tokens` | Стандартные токены сброса пароля (ключ — `email`). |

### 7.2 Контент

| Таблица | Назначение и ограничения |
|---|---|
| `file_sets` | Наборы изображений/файлов из пакета file-sets: полиморфная пара `model/model_id`, назначение `purpose`, JSONB `images`/`files`. Уникальна тройка `(model, model_id, purpose)`; soft delete. В коде используется `Block` и `LessonBlock`. |
| `blocks` | Прототип блока/задания: `code`, `settings`, `published`, `is_test`, `is_proc`; владелец необязателен (`SET NULL`), soft delete, переводы. |
| `block_translations` | Название и описание блока; `(block_id, locale)` уникальны. |
| `block_indexes` | Дерево каталогов блоков: `parent_id` (`-1` — корень, без FK), порядок `order`, владелец, soft delete. |
| `block_index_translations` | Переводы узлов каталога. Уникальности `(block_index_id, locale)` нет. |
| `block_block_index` | Упорядоченное членство блоков в каталогах; `(block_index_id, block_id)` уникальны. |
| `lessons` | Урок: владелец, название/описание, `locale`, `saved`, `published`, `complexity`, `type`, soft delete. GIN-индекс полнотекстового поиска по `title`/`description` (`simple`). |
| `lesson_blocks` | Две роли (см. §2.1): собственный блок урока или глобальное задание. `user_id`, `lesson_id`, `block_id` nullable; soft delete; настройки, сложность, `is_proc`. |
| `lesson_lesson_block_as_test` | Позиция тестового задания в уроке; уникальность `(lesson_id, order)`, FK `CASCADE` на урок и `lesson_blocks`. |
| `lesson_taxonomy` | Урок ↔ таксономия. `lesson_id` уникален, то есть не более одного узла на урок. |
| `lesson_block_taxonomy` | Задание ↔ таксономия (many-to-many); пара уникальна. Приложение ограничивает привязку глобальными заданиями. |
| `lesson_types` | Справочник типов уроков: уникальный `code`, порог `next_lesson_threshold` (`0 < t ≤ 1`), цвет, порядок. |
| `lesson_type_translations` | Локализация типа урока; `(lesson_type_id, locale)` уникальны. |
| `taxonomies` | Дерево разделов знаний: `parent_id` без FK, soft delete, `test_resolver`, `weight`. |
| `taxonomy_translations` | Название/описание узла; `(taxonomy_id, locale)` уникальны. |

### 7.3 Курсы

| Таблица | Назначение и ограничения |
|---|---|
| `courses` | Шапка курса: владелец (`NULL` — системный), `tax_id`, `locale`, `complexity`, пороги, `published`, `platform`, soft delete. |
| `course_themes` | Темы курса; `(course_id, order)` уникальны. |
| `course_theme_lessons` | Уроки в теме; уникальны `(theme_id, order)` и `(theme_id, lesson_id)`. `type_id` и `time_gap` удалены. |
| `course_assignments` | Legacy-назначение курса ученику; `(course_id, student_id)` уникальны, `assigned_by` — `RESTRICT`. Новой подсистемой планирования не используется. |

### 7.4 Прохождения и расписание

| Таблица | Назначение и ограничения |
|---|---|
| `learns` | Прохождение: пользователь, урок, текущий `status`, плановая дата, хэш снапшота, JSONB ответов/вопросов, комментарий преподавателя, `archived_at`, домен и план. |
| `learn_statuses` | Append-only история статусов прохождения; только `created_at`, без `updated_at`. |
| `learn_grades` | История и конвейер оценки: pre-grade-поля, итоговая оценка, статус, ошибка, аренда воркера; несколько строк на прохождение. |
| `learn_domains` | Домен обучения: тип, timezone, JSONB-правила, `scheduled_date`. Один `personal` и один `group.teacher` на пользователя (частичные unique). |
| `plane_schedules` | Учебный план: интервал, длительность, полиморфный объект (`object`, `object_id`), домен, JSONB-правила, soft delete. Exclusion по пересечению. |
| `plane_schedules_users` | Запись ученика на план и агрегаты прогресса; активная пара `(plane_schedule_id, user_id)` уникальна; soft delete. |

### 7.5 Заявки

| Таблица | Назначение и ограничения |
|---|---|
| `requested_actions` | Агрегат заявки, партиционирован по `complete` и месяцу `created_at`. Композитный PK, generated `payload_hash`, нет FK; статусы и решение ограничены CHECK. |
| `requested_action_votes` | Голоса кворума; составная ссылка на заявку без FK, уникальность голоса приёмщика. |
| `requested_action_handle_attempts` | Попытки исполнения approved-заявок; составная ссылка на заявку без FK, исход и время. |

### 7.6 Health checks

| Таблица | Назначение и ограничения |
|---|---|
| `health_checks` | Append-only история проверок: статус, длительность, сообщение, JSONB-контекст; индексы по ключу/времени, BRIN по `checked_at`. |
| `health_check_states` | Текущее состояние по `check_key` (PK), счётчики серий, последнее уведомление. |
| `health_checks_daily` | Суточный агрегат по `(check_key, day)`; счётчики статусов и длительности. |

### 7.7 Инфраструктура Laravel

| Таблица | Назначение |
|---|---|
| `cache` | Кэш Laravel: `key`, значение, время истечения. |
| `cache_locks` | Блокировки кэша. |
| `jobs` | Очередь заданий. |
| `job_batches` | Пакеты заданий. |
| `failed_jobs` | Проваленные задания. |
| `migrations` | Учёт применённых миграций. |

## 8. Ключевые ограничения и договорённости

### 8.1 CHECK-значения

- `user_data.gender`: `male` / `female`; `user_data.direction`: `ltr` / `rtl`.
- `learns.status` (и `learn_statuses.status`): `created`, `scheduled`,
  `in_progress`, `done`, `graded`.
- `learn_domains.type`: `personal`, `group.teacher`, `group.organization`.
- `learn_grades.status`: `pending`, `in_progress`, `pre_grading`,
  `pre_graded`, `graded`, `failed`.
- `learns.graded_by` и `learn_grades.grader_user_id` — необязательные
  преподаватели; `learn_grades.grade`/`pre_grade`/`pre_grade_confidence`
  допускают `NULL` или значение в `(0, 1]`.
- `course_assignments.completion`/`grade` и
  `plane_schedules_users.completion`/`grade` — в `[0, 1]`.
- `courses.next_lesson_threshold` и `lesson_types.next_lesson_threshold` —
  в `(0, 1]`; `courses.threshold_multipler > 0`.
- `plane_schedules.duration > 0`, `date_to > date_from`.
- `requested_actions.status`/`decision` и `requested_action_votes.decision` —
  перечисления, перечисленные в §5.

### 8.2 Уникальность и целостность

- `UNIQUE(lesson_id)` в `lesson_taxonomy` — у урока не более одной
  таксономии.
- `UNIQUE(lesson_id, order)` в `lesson_lesson_block_as_test` — строгий порядок
  тестовых заданий; прежняя уникальность пары «урок–задание» снята.
- Частичные уникальные индексы:
  `learn_domains_personal_user_unique` (`personal`),
  `learn_domains_group_teacher_user_unique` (`group.teacher`),
  `plane_schedules_users_active_unique` (активные записи),
  а также уникальность активных листьев `requested_actions` по
  `(user_id, handler, payload_hash)`.
- Exclusion-constraint `plane_schedules_object_overlap_exclude`: в одном
  домене планы с одинаковым `(object, object_id)` не пересекаются
  (кроме мягко удалённых).
- У `requested_action_votes` составная уникальность
  `(requested_action_id, requested_action_complete, requested_action_created_at, responder_user_id)`.
- `file_sets`: `UNIQUE(model, model_id, purpose)`;
  `block_block_index`: `UNIQUE(block_index_id, block_id)`;
  `course_assignments`: `UNIQUE(course_id, student_id)`;
  `course_themes`: `UNIQUE(course_id, order)`;
  `course_theme_lessons`: `UNIQUE(theme_id, order)` и
  `UNIQUE(theme_id, lesson_id)`.

### 8.3 Политика удаления

| Политика | Где применяется |
|---|---|
| `CASCADE` | Владение контентом и жизненный цикл: `lessons.user_id`, `lesson_blocks.lesson_id`, `learns.user_id/lesson_id`, `learn_statuses`, `learn_grades.learn_id`, `learn_domains.user_id`, `plane_schedules.user_id`, `plane_schedules_users.plane_schedule_id/user_id`, `courses.user_id`, `course_assignments.course_id/student_id`, `push_subscriptions.user_id`, все переводы и обычные пивоты, `user_data.user_id`, оба конца `user_relations`. |
| `SET NULL` | Необязательные владельцы и ссылки: `blocks.user_id`, `block_indexes.user_id`, `taxonomies.user_id`, `lesson_blocks.block_id`, `courses.tax_id`, `learns.graded_by/learn_domain_id/plane_schedule_id`, `learn_grades.grader_user_id`, `plane_schedules.teacher_id`, `user_data.country_id`. |
| `RESTRICT` / `NO ACTION` | `course_assignments.assigned_by`, `plane_schedules.learn_domain_id`, `plane_schedules_users.scheduler_id`; `lesson_blocks.user_id` — `NO ACTION`. |
| FK нет | `sessions.user_id`; полиморфные `personal_access_tokens`, `notifications`, `file_sets`, `model_has_roles`, `model_has_permissions`; деревья `taxonomies.parent_id` и `block_indexes.parent_id`; `requested_actions` и их дочерние таблицы; `health_checks*` (логический ключ `check_key`); `plane_schedules.object`/`object_id`; `lessons.type` → `lesson_types.code`. |

### 8.4 Soft delete и архив

- Soft delete (`deleted_at`): `countries`, `file_sets`, `blocks`,
  `block_indexes`, `lessons`, `lesson_blocks`, `taxonomies`, `courses`,
  `plane_schedules`, `plane_schedules_users`.
- `learns` не имеет `deleted_at`; архив хранится в `archived_at`.
- У `requested_actions` удаление — не soft delete, а физический retention:
  помесячные листья отцепляются и удаляются воркером.

### 8.5 JSON-поля

Основные JSONB-атрибуты: `user_data.settings`, `file_sets.images`/`files`,
`blocks.settings`, `lesson_blocks.settings`,
`learns.answers`/`questions`/`grader_comment`, `learn_grades.grade_info`,
`learn_grades.pre_grade_estimate`, `learn_domains.rules`,
`plane_schedules.rules`, `requested_actions.payload`, `notifications.data`,
`health_checks.context`/`labels`, `health_check_states.context`/`labels`.
Исключение по типу — `learn_grades.pre_grade_info` (`json`, не `jsonb`).

## Приложение А. Состав полей

Типы упрощены для читаемости: PostgreSQL `int8 → bigint`, `int4 → int`,
`float8 → double`, `timestamptz → timestamptz`. Значения по умолчанию не
показаны; составные и частичные ограничения — в §8 и в каталоге таблиц.

### Пользователи и доступ

- `users`: `id` bigint **PK** · `name` varchar(255) · `email` varchar(255) UQ · `email_verified_at` timestamptz? · `password` varchar(255) · `remember_token` varchar(100)? · `created_at` timestamptz? · `updated_at` timestamptz?
- `user_data`: `id` bigint **PK** · `user_id` bigint FK UQ · `first_name` varchar(255)? · `last_name` varchar(255)? · `middle_name` varchar(255)? · `birth_year` smallint? · `gender` varchar(255)? · `direction` varchar(255) · `country_id` bigint FK? · `created_at` timestamptz? · `updated_at` timestamptz? · `settings` jsonb?
- `countries`: `id` bigint **PK** · `iso2` char(2) UQ · `iso3` char(3)? · `phone_code` varchar(10)? · `is_active` bool · `created_at` timestamptz? · `updated_at` timestamptz? · `deleted_at` timestamptz?
- `country_translations`: `id` bigint **PK** · `country_id` bigint FK · `locale` varchar(10) · `name` varchar(255) · `created_at` timestamptz? · `updated_at` timestamptz?
  - UNIQUE: (country_id, locale)
- `user_relations`: `id` bigint **PK** · `parent_user_id` bigint FK · `child_user_id` bigint FK · `relation` varchar(32) · `active_from` timestamptz? · `active_to` timestamptz? · `created_at` timestamptz? · `updated_at` timestamptz?
  - UNIQUE: (parent_user_id, child_user_id, relation)
- `allowed_devices`: `id` bigint **PK** · `device_id` varchar(32) UQ · `description` varchar(255)? · `created_at` timestamp? · `updated_at` timestamp?
- `roles`: `id` bigint **PK** · `name` varchar(255) · `guard_name` varchar(255) · `created_at` timestamp? · `updated_at` timestamp?
  - UNIQUE: (name, guard_name)
- `role_translations`: `id` bigint **PK** · `role_id` bigint FK · `locale` varchar(10) · `label` varchar(255) · `description` text? · `created_at` timestamptz? · `updated_at` timestamptz?
  - UNIQUE: (role_id, locale)
- `permissions`: `id` bigint **PK** · `name` varchar(255) · `guard_name` varchar(255) · `created_at` timestamp? · `updated_at` timestamp?
  - UNIQUE: (name, guard_name)
- `role_has_permissions`: `permission_id` bigint **PK** FK · `role_id` bigint **PK** FK
- `model_has_roles`: `role_id` bigint **PK** FK · `model_type` varchar(255) **PK** · `model_id` bigint **PK**
- `model_has_permissions`: `permission_id` bigint **PK** FK · `model_type` varchar(255) **PK** · `model_id` bigint **PK**
- `sessions`: `id` varchar(255) **PK** · `user_id` bigint? · `ip_address` varchar(45)? · `user_agent` text? · `payload` text · `last_activity` int
- `personal_access_tokens`: `id` bigint **PK** · `tokenable_type` varchar(255) · `tokenable_id` bigint · `name` text · `token` varchar(64) UQ · `abilities` text? · `last_used_at` timestamp? · `expires_at` timestamp? · `created_at` timestamp? · `updated_at` timestamp?
- `notifications`: `id` uuid **PK** · `type` varchar(255) · `notifiable_type` varchar(255) · `notifiable_id` bigint · `data` jsonb · `read_at` timestamp? · `created_at` timestamp? · `updated_at` timestamp?
- `push_subscriptions`: `id` bigint **PK** · `user_id` bigint FK · `endpoint` text UQ · `public_key` varchar(255) · `auth_token` varchar(255) · `content_encoding` varchar(16) · `user_agent` varchar(255)? · `created_at` timestamp? · `updated_at` timestamp?
- `password_reset_tokens`: `email` varchar(255) **PK** · `token` varchar(255) · `created_at` timestamp?

### Контент

- `file_sets`: `id` bigint **PK** · `model` varchar(255) · `model_id` bigint · `purpose` varchar(255) · `images` jsonb? · `files` jsonb? · `created_at` timestamptz? · `updated_at` timestamptz? · `deleted_at` timestamptz?
  - UNIQUE: (model, model_id, purpose)
- `blocks`: `id` bigint **PK** · `code` varchar(255) · `user_id` bigint FK? · `settings` jsonb? · `published` bool · `created_at` timestamptz? · `updated_at` timestamptz? · `deleted_at` timestamptz? · `is_test` bool · `is_proc` bool
- `block_translations`: `id` bigint **PK** · `block_id` bigint FK · `locale` varchar(10) · `title` varchar(255) · `description` text? · `created_at` timestamptz? · `updated_at` timestamptz?
  - UNIQUE: (block_id, locale)
- `block_indexes`: `id` bigint **PK** · `parent_id` int · `user_id` bigint FK? · `order` int · `created_at` timestamptz? · `updated_at` timestamptz? · `deleted_at` timestamptz?
- `block_index_translations`: `id` bigint **PK** · `block_index_id` bigint FK · `locale` varchar(10) · `title` varchar(255) · `description` text? · `created_at` timestamptz? · `updated_at` timestamptz?
- `block_block_index`: `id` bigint **PK** · `block_index_id` bigint FK · `block_id` bigint FK · `order` int · `created_at` timestamptz? · `updated_at` timestamptz?
  - UNIQUE: (block_index_id, block_id)
- `lessons`: `id` bigint **PK** · `user_id` bigint FK · `title` varchar(255)? · `description` text? · `locale` varchar(10) · `saved` bool · `published` bool · `created_at` timestamptz? · `updated_at` timestamptz? · `deleted_at` timestamptz? · `complexity` double? · `type` varchar(32)
- `lesson_blocks`: `id` bigint **PK** · `user_id` bigint FK? · `block_id` bigint FK? · `lesson_id` bigint FK? · `order` int · `settings` jsonb? · `created_at` timestamptz? · `updated_at` timestamptz? · `deleted_at` timestamptz? · `complexity` double? · `is_proc` bool
- `lesson_lesson_block_as_test`: `id` bigint **PK** · `lesson_id` bigint FK · `lesson_block_id` bigint FK · `order` int · `created_at` timestamptz? · `updated_at` timestamptz?
  - UNIQUE: (lesson_id, "order")
- `lesson_taxonomy`: `id` bigint **PK** · `lesson_id` bigint FK UQ · `taxonomy_id` bigint FK · `created_at` timestamptz? · `updated_at` timestamptz?
- `lesson_block_taxonomy`: `id` bigint **PK** · `lesson_block_id` bigint FK · `taxonomy_id` bigint FK · `created_at` timestamptz? · `updated_at` timestamptz?
  - UNIQUE: (lesson_block_id, taxonomy_id)
- `lesson_types`: `id` bigint **PK** · `code` varchar(32) UQ · `next_lesson_threshold` double · `color` varchar(16)? · `sort` int · `created_at` timestamptz? · `updated_at` timestamptz?
- `lesson_type_translations`: `id` bigint **PK** · `lesson_type_id` bigint FK · `locale` varchar(8) · `title` varchar(255) · `description` text? · `created_at` timestamptz? · `updated_at` timestamptz?
  - UNIQUE: (lesson_type_id, locale)
- `taxonomies`: `id` bigint **PK** · `parent_id` int · `order` int · `user_id` bigint FK? · `created_at` timestamptz? · `updated_at` timestamptz? · `deleted_at` timestamptz? · `test_resolver` varchar(512)? · `weight` double
- `taxonomy_translations`: `id` bigint **PK** · `taxonomy_id` bigint FK · `locale` varchar(10) · `title` varchar(255) · `description` text? · `created_at` timestamptz? · `updated_at` timestamptz?
  - UNIQUE: (taxonomy_id, locale)

### Курсы

- `courses`: `id` bigint **PK** · `user_id` bigint FK? · `title` varchar(255) · `description` text · `next_lesson_threshold` double · `locale` varchar(8) · `tax_id` bigint FK? · `complexity` double? · `created_at` timestamptz? · `updated_at` timestamptz? · `deleted_at` timestamptz? · `threshold_multipler` double · `published` bool · `platform` bool
- `course_themes`: `id` bigint **PK** · `course_id` bigint FK · `title` varchar(255) · `order` int · `created_at` timestamptz? · `updated_at` timestamptz?
  - UNIQUE: (course_id, "order")
- `course_theme_lessons`: `id` bigint **PK** · `theme_id` bigint FK · `lesson_id` bigint FK · `order` int · `created_at` timestamptz? · `updated_at` timestamptz?
  - UNIQUE: (theme_id, "order"); (theme_id, lesson_id)
- `course_assignments`: `id` bigint **PK** · `course_id` bigint FK · `student_id` bigint FK · `assigned_by` bigint FK · `completion` double · `grade` double · `created_at` timestamptz? · `updated_at` timestamptz?
  - UNIQUE: (course_id, student_id)

### Прохождения и расписание

- `learns`: `id` bigint **PK** · `user_id` bigint FK · `lesson_id` bigint FK · `created_at` timestamptz? · `updated_at` timestamptz? · `lesson_snapshot` char(64)? · `status` varchar(255) · `status_date` timestamptz? · `schedule_date` timestamptz? · `graded_by` bigint FK? · `answers` jsonb? · `complete_date` timestamptz? · `archived_at` timestamptz? · `started_at` timestamptz? · `questions` jsonb? · `grader_comment` jsonb? · `learn_domain_id` bigint FK? · `plane_schedule_id` bigint FK?
- `learn_statuses`: `id` bigint **PK** · `learn_id` bigint FK · `lesson_id` bigint FK · `status` varchar(255) · `status_date` timestamptz · `schedule_date` timestamptz? · `created_at` timestamptz
- `learn_grades`: `id` bigint **PK** · `learn_id` bigint FK · `pre_grade` double? · `pre_grade_confidence` double? · `grade` double? · `grader_user_id` bigint FK? · `created_at` timestamptz? · `updated_at` timestamptz? · `status` varchar(255) · `pre_grade_coverage` double? · `pre_grade_info` json? · `pre_grade_cost` double? · `pre_grade_time` double? · `pre_grade_memory` double? · `error` text? · `pre_grade_worker` varchar(64)? · `pre_grade_lease_until` timestamptz? · `pre_grade_estimate` jsonb? · `grade_info` jsonb?
- `learn_domains`: `id` bigint **PK** · `user_id` bigint FK · `type` varchar(32) · `timezone` varchar(64) · `scheduled_date` timestamptz? · `title` varchar(255) · `description` text? · `created_at` timestamptz? · `updated_at` timestamptz? · `rules` jsonb
- `plane_schedules`: `id` bigint **PK** · `user_id` bigint FK · `teacher_id` bigint FK? · `date_from` timestamptz · `duration` int · `date_to` timestamptz · `object` varchar(255) · `object_id` bigint · `learn_domain_id` bigint FK · `rules` jsonb · `created_at` timestamptz? · `updated_at` timestamptz? · `deleted_at` timestamptz?
- `plane_schedules_users`: `id` bigint **PK** · `plane_schedule_id` bigint FK · `user_id` bigint FK · `scheduler_id` bigint FK · `completion` double · `grade` double · `created_at` timestamptz? · `updated_at` timestamptz? · `deleted_at` timestamptz?

### Заявки

- `requested_actions`: `id` bigint **PK** · `user_id` bigint · `handler` varchar(64) · `payload` jsonb · `payload_hash` varchar(32) **GEN** · `status` varchar(16) · `decision` varchar(16)? · `complete` bool **PK** · `error_code` varchar(64)? · `error_detail` text? · `created_at` timestamptz **PK** · `updated_at` timestamptz
- `requested_action_votes`: `id` bigint **PK** · `requested_action_id` bigint · `requested_action_complete` bool · `requested_action_created_at` timestamptz · `responder_user_id` bigint FK · `decision` varchar(16) · `decided_at` timestamptz
  - UNIQUE: (requested_action_id, requested_action_complete, requested_action_created_at, responder_user_id)
- `requested_action_handle_attempts`: `id` bigint **PK** · `requested_action_id` bigint · `requested_action_complete` bool · `requested_action_created_at` timestamptz · `started_at` timestamptz · `finished_at` timestamptz? · `outcome` varchar(64)?

### Health checks

- `health_checks`: `id` bigint **PK** · `check_key` varchar(100) · `component` varchar(50) · `status` varchar(16) · `status_code` smallint · `previous_status` varchar(16)? · `previous_status_code` smallint? · `is_change` bool · `message` text? · `context` jsonb? · `labels` jsonb? · `duration_ms` int? · `checked_at` timestamptz · `created_at` timestamptz
- `health_check_states`: `check_key` varchar(100) **PK** · `component` varchar(50) · `status` varchar(16) · `status_code` smallint · `previous_status` varchar(16)? · `changed_at` timestamptz? · `last_checked_at` timestamptz · `consecutive_failures` int · `consecutive_successes` int · `last_notified_at` timestamptz? · `last_duration_ms` int? · `message` text? · `context` jsonb? · `labels` jsonb? · `created_at` timestamptz? · `updated_at` timestamptz?
- `health_checks_daily`: `id` bigint **PK** · `day` date · `check_key` varchar(100) · `component` varchar(50) · `runs` int · `ok_count` int · `warning_count` int · `critical_count` int · `unknown_count` int · `changes_count` int · `avg_duration_ms` int? · `min_duration_ms` int? · `max_duration_ms` int? · `first_checked_at` timestamptz? · `last_checked_at` timestamptz? · `last_status` varchar(16)? · `last_status_code` smallint? · `last_message` text? · `created_at` timestamptz? · `updated_at` timestamptz?
  - UNIQUE: (check_key, day)

### Инфраструктура Laravel

- `cache`: `key` varchar(255) **PK** · `value` text · `expiration` bigint
- `cache_locks`: `key` varchar(255) **PK** · `owner` varchar(255) · `expiration` bigint
- `jobs`: `id` bigint **PK** · `queue` varchar(255) · `payload` text · `attempts` smallint · `reserved_at` int? · `available_at` int · `created_at` int
- `job_batches`: `id` varchar(255) **PK** · `name` varchar(255) · `total_jobs` int · `pending_jobs` int · `failed_jobs` int · `failed_job_ids` text · `options` text? · `cancelled_at` int? · `created_at` int · `finished_at` int?
- `failed_jobs`: `id` bigint **PK** · `uuid` varchar(255) UQ · `connection` varchar(255) · `queue` varchar(255) · `payload` text · `exception` text · `failed_at` timestamp
- `migrations`: `id` int **PK** · `migration` varchar(255) · `batch` int

## Обновление документа

1. Изменили схему миграцией — обновите соответствующую диаграмму, строку
   каталога и приложение А в том же изменении.
2. Проверить фактические колонки и ключи:

   ```bash
   docker exec -it stedam-pgsql-1 psql -U sail -d laravel
   # затем:
   \d+ learns
   \dt+
   ```

3. SQL-представления, по которым сверялась схема:

   ```sql
   SELECT table_name, ordinal_position, column_name, data_type,
          is_nullable, column_default
   FROM information_schema.columns
   WHERE table_schema = 'public'
   ORDER BY table_name, ordinal_position;

   SELECT conrelid::regclass AS table_name, conname,
          pg_get_constraintdef(oid)
   FROM pg_constraint
   WHERE connamespace = 'public'::regnamespace
   ORDER BY 1, 2;
   ```

## Связанные документы

- [Миграции](../../database/migrations)
- [Спецификация уроков](../lessons/lessons-domain-spec.md)
- [Спецификация курсов](../course-domain-spec.md)
- [Спецификация прохождений](../learn-domain-spec.md)
- [Таксономия](../taxonomy.md)
- [Расписания](../scheduler.md)
- [Заявки на действия](../RequestedActions/requested-actions.md)
- [Health checks](../health-monitoring-spec.md)
