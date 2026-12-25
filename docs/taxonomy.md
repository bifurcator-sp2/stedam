# Спецификация контекста Taxonomy (таксономия знаний)

> Документ описывает дерево разделов знаний: модель данных, управление в
> Filament, API, вес узлов, привязку `test_resolver` и правила использования
> таксономии в уроках, заданиях, курсах и прохождениях.
>
> Документ нормативный: при расхождении кода и текста исправлять их вместе.
> Смежные контексты описаны в `docs/lessons/lessons-domain-spec.md`,
> `docs/course-domain-spec.md`, `docs/learn-domain-spec.md` и
> `docs/test-generator-spec.md`.

---

## 1. Назначение и границы

**Taxonomy** — единственный иерархический справочник разделов знаний
(предмет → раздел → класс/ступень → тема). Это не контент урока, а
классификатор, к которому контент привязывается.

Контекст отвечает за:

- дерево узлов (`parent_id`, `order`), переводы названий и описаний;
- вес узла (`weight`), который наследуется уроком как его собственный вес;
- привязку узла к генератору процедурных заданий (`test_resolver`);
- справочные выборки для фильтрации уроков, заданий и курсов по поддереву;
- отдачу дерева в API и управление деревом в Filament.

Контекст **не отвечает** за:

- содержимое уроков, задания и прохождения;
- генерацию заданий (только хранит путь к генератору);
- права на редактирование уроков/курсов (использует `TaxonomyId` как
  значение-ссылку);
- доступность генераторов (источник истины — discovery в TestGenerator).

### 1.1. Термины

| Термин | Смысл |
|--------|-------|
| Узел (node) | Строка `taxonomies` с переводами |
| Корень (root) | Узел с `parent_id = -1` |
| Поддерево | Узел + все его потомки по `parent_id` |
| Лист | Узел без живых (не soft-deleted) детей |
| `test_resolver` | Точный resolver-путь генератора, хранимый на узле |
| Вес узла | `taxonomies.weight`; для урока — вес непосредственно связанного узла |

---

## 2. Модель данных

### 2.1. Таблица `taxonomies`

| Колонка | Тип / значение | Назначение |
|---------|----------------|------------|
| `id` | bigint PK | ID узла |
| `parent_id` | integer NOT NULL DEFAULT `-1` | Родитель; `-1` — корень. **FK нет** |
| `order` | integer NOT NULL DEFAULT `0` | Позиция среди соседей (drag&drop в Filament) |
| `user_id` | FK `users`, nullable, `nullOnDelete` | Владелец-метаданные; фильтрации/прав по нему нет |
| `test_resolver` | varchar(512), nullable | Resolver-путь генератора (см. §6) |
| `weight` | float (PostgreSQL double precision) NOT NULL DEFAULT `2.5` | Вес узла (см. §4) |
| `created_at`, `updated_at` | timestamptz | Timestamps |
| `deleted_at` | timestamptz nullable | Soft delete |

Индексы: `parent_id`, `user_id`.

`weight` добавлен миграцией
`2026_12_25_100000_add_weight_to_taxonomies_table`; значение по умолчанию
продублировано в модели (`$attributes['weight'] = 2.5`).

Модель `App\Models\Taxonomy` использует `SoftDeletes`, `UsesTimestamptz`,
`SolutionForest\FilamentTree\Concern\ModelTree` и
`Staudenmeir\LaravelAdjacencyList\Eloquent\HasRecursiveRelationships`.
Конфликт `scopeIsRoot` разрешён в пользу `ModelTree`.

Связи модели: `translations()`, `parent()`, `children()`, `owner()`,
`lessons()` (BelongsToMany через `lesson_taxonomy`),
`lessonBlocks()` (BelongsToMany через `lesson_block_taxonomy`).

### 2.2. `taxonomy_translations`

| Колонка | Тип | Назначение |
|---------|-----|------------|
| `id` | bigint PK | |
| `taxonomy_id` | FK `taxonomies` CASCADE | |
| `locale` | varchar(10) | Код локали (в Filament — `en`, `ru`) |
| `title` | string NOT NULL | Название |
| `description` | text nullable | Описание |
| `created_at`, `updated_at` | timestamptz | |

Уникальность: `(taxonomy_id, locale)`; индекс по `locale`.

### 2.3. `lesson_taxonomy`

| Колонка | Тип | Назначение |
|---------|-----|------------|
| `id` | bigint PK | |
| `lesson_id` | FK `lessons` CASCADE | |
| `taxonomy_id` | FK `taxonomies` CASCADE | |
| `created_at`, `updated_at` | timestamptz | |

Ключевой инвариант: **`UNIQUE(lesson_id)`** — урок относится не более чем
к одному узлу таксономии. Индексы: `(taxonomy_id, lesson_id)` и
`(lesson_id, taxonomy_id)`.

### 2.4. `lesson_block_taxonomy`

Pivot «глобальное задание → таксономии»:

| Колонка | Тип | Назначение |
|---------|-----|------------|
| `id` | bigint PK | |
| `lesson_block_id` | FK `lesson_blocks` CASCADE | |
| `taxonomy_id` | FK `taxonomies` CASCADE | |
| `created_at`, `updated_at` | timestamptz | |

Уникальность: `(lesson_block_id, taxonomy_id)`. У одного задания может
быть несколько таксономий.

Модель pivot `App\Models\LessonBlockTaxonomy` запрещает привязку к
таксономии блоков урока: сохранять связь можно только для глобального
задания (`lesson_blocks.lesson_id IS NULL`), иначе бросается
`InvalidArgumentException`.

### 2.5. Курсы: `courses.tax_id`

| Колонка | Тип | Назначение |
|---------|-----|------------|
| `tax_id` | FK `taxonomies`, nullable, `nullOnDelete` | Ветка курса; `NULL` — не привязан |

Индекс `tax_id`. Курс привязан к одному узлу; фильтрация листинга
раскрывает поддерево этого узла.

---

## 3. Дерево и обход поддерева

### 3.1. Корень и порядок

- Корень — `parent_id = -1` (конфиг `config/filament-tree.php`:
  `default_parent_id = -1`, колонки `order`, `parent_id`, `title`).
- Дочерние узлы — `parent_id = id` родителя.
- Порядок соседей — по `order` ASC, затем по `id` ASC.
- При сохранении перестановки в дереве Filament пакет переписывает
  `parent_id` и `order` (порядок начинается с 1).
- Максимальная глубина UI-дерева — 10 (`TaxonomyTree::$maxDepth`).
  Ограничение действует только в интерфейсе: БД глубину и циклы не
  контролирует, поэтому обходы в коде имеют защиту от циклов (лимит 64
  шага).

### 3.2. Поддерево

Во всех местах «раскрыть таксономию» означает **узел + все его потомки**:

- `Taxonomy::descendantsAndSelf()` (пакет adjacency-list, PostgreSQL
  `WITH RECURSIVE`) — дерево Filament, API, фильтры уроков/заданий;
- `EloquentLessonAggregateRepository::expandTaxonomiesWithDescendants()` —
  рекурсивный CTE для правил урока;
- `LessonReaderAdapter::taxonomySubtreeIds()` — обход в памяти для курсов;
- `EloquentCourseRepository::taxonomySubtreeIds()` — рекурсивный CTE для
  фильтра листинга курсов.

### 3.3. Soft delete и осиротевшие узлы

- Удаление в Filament — soft delete (`deleted_at`); `TrashedFilter` в
  списке корней позволяет восстановить/удалить навсегда.
- Soft-deleted узел не попадает в API-дерево и в выборки связей
  (глобальный scope `SoftDeletes`). Каскадного удаления детей при soft
  delete нет: дети остаются с `parent_id` на удалённого родителя.
- API-дерево при построении считает такой узел корнем (если `parent_id`
  отсутствует среди живых), но в поле `parent_id` возвращает исходное
  значение.
- Физическое удаление узла каскадно удаляет `taxonomy_translations`,
  `lesson_taxonomy`, `lesson_block_taxonomy`; у курсов `tax_id`
  обнуляется (`nullOnDelete`).

### 3.4. Владелец

`user_id` — необязательная метаинформация (сидеры проставляют владельца).
Ни API-дерево, ни Filament не фильтруют узлы по владельцу; права
управления определяются доступом в панель (см. §7).

---

## 4. Вес узла

- `taxonomies.weight` — `float`, по умолчанию `2.5` (миграция + модель).
- В модели: `weight` в `$fillable`, cast `float`, дефолт
  `$attributes = ['weight' => 2.5]`.
- Вес редактируется **только у узла таксономии** — в форме Filament
  (поле «Вес», числовое, обязательное, дефолт `2.5`). В списке корней
  выводится сортируемая колонка «Вес».
- Вес не дублируется в таблице уроков. Урок получает вес от
  непосредственно связанного узла `lesson_taxonomy` (см. §9.1).
- API уроков отдаёт `weight` только на чтение. `PUT /api/lessons/{id}`
  не принимает и не сохраняет `weight`; попытка передать поле игнорируется.
  Изменить вес можно сменой `taxonomy_ids` урока (урок начнёт ссылаться на
  другой узел), но не передачей `weight`.
- Если у урока нет таксономии или связанный узел удалён (soft delete),
  `weight` в API равен `null`.
- С планированием расписания вес связан как «сложность урока»
  (docs/scheduler.md §2.4.1, §2.5.3): `slot_difficulty.max` задаёт жёсткий
  потолок веса, `preferred` — целевой вес, `max_weight_per_day/week` и
  `constraints.sequence` суммируют веса уроков. Урок без веса
  (`null`) считается имеющим вес `2.5`. Изменение веса учитывается при
  следующем расчёте/перепланировании расписания; отдельного автоматического
  пересчёта всех доменов по событию изменения веса пока нет.

В ответе `GET /api/taxonomies/tree` поле `weight` сейчас не отдаётся
(см. §8.1); источник истины — колонка `taxonomies.weight`.

---

## 5. Локализация

Название и описание узла хранятся в `taxonomy_translations` по локалям.
Accessor `Taxonomy::title` / `description` выбирает значение так:

1. перевод для текущей локали `app()->getLocale()`;
2. перевод для `config('app.fallback_locale')`;
3. первый доступный перевод;
4. `null`, если переводов нет.

Текущую локаль в HTTP задаёт middleware `SetLocale`: `Accept-Language`
(первый приоритет) / параметр `locale` / `config('app.locale')`; берутся
первые два символа кода, если locale входит в `config('app.locales')`.

В Filament переводы редактируются Repeater-блоком `translations`
(`locale` — `en`/`ru`, `title` обязателен, `description` опционален,
по умолчанию одна строка; допускается несколько локалей).

---

## 6. `test_resolver` и связь с генераторами

### 6.1. Формат и источник значений

`test_resolver` — точный resolver-путь генератора из TestGenerator
(точки как разделители): например,
`math.arithmetic.operations.addition`. Путь вычисляется discovery по
namespace/имени класса (`...Generators\Math\Arithmetic\Operations\AdditionGenerator`
→ `math.arithmetic.operations.addition`).

В Filament поле выбирается из `GeneratorOptions::grouped()` —
автоматически обнаруженных генераторов (группы по первому сегменту).
Пустое значение означает «не задан».

### 6.2. Наследование

Значение на узле — override ветки. Если на узле пусто, выполняется
подъём по `parent_id` до корня:

- берётся первый непустой `test_resolver` по пути вверх;
- путь проверяется на **точное** совпадение с зарегистрированным генератором
  (`TestResolverMap::matchedPath()`);
- невалидный/несуществующий путь пропускается, подъём продолжается;
- защита от цикла — 64 шага;
- если валидного значения нет — resolver не найден.

Следствие: значение-префикс на промежуточном узле может задавать
наследование для потомков, но генерация возможна только при точном пути,
который реально зарегистрирован.

### 6.3. Где используется

| Место | Поведение |
|-------|-----------|
| `GET /api/tasks/random` | Порядок выбора: `topic` → `test_resolver` → `taxonomy_id` (подъём) → `subject` → любой доступный путь |
| `GET /api/tasks/forlearn` | Обязательный `taxonomy_id`; подъём до ближайшего валидного resolver; нет — 422 |
| `EloquentProcedureResolverPath` | `resolveForTaxonomy()` / `resolveForLesson()` — тот же подъём; используется снапшотом/прохождениями для процедурных блоков |
| `LessonController::validateLessonRules()` | Для процедурного задания требует непустой `test_resolver` у раздела урока или его предка (фактическая генерация дополнительно проверяет точный путь) |
| `GET /api/tasks/resolvers` | Группирует узлы по `test_resolver`, показывает зарегистрированные пути и «сирот» (пути дерева без генератора), `node_count`, опционально `nodes` |
| `taxonomy:seed-resolvers` | Проставляет случайные реально существующие пути листьям дерева (опции `--overwrite`, `--dry-run`, `--seed`, `--force`) |

Дерево в Filament дополнительно показывает в breadcrumb корня ближайший
унаследованный resolver (если он есть) — это подсказка, а не запись в БД.

---

## 7. Управление в Filament

### 7.1. Доступ

Filament-панель доступна только пользователям с ролью `admin`
(`User::canAccessPanel`). В режиме имперсонации доступ в панель закрыт.
Отдельной Policy для `Taxonomy` нет; действия дерева проверяют только
наличие записи.

### 7.2. Ресурс и страницы

Ресурс `App\Filament\Resources\Taxonomies\TaxonomyResource`
(«Разделы знаний»):

| Страница | Маршрут | Назначение |
|----------|---------|------------|
| `ListTaxonomies` | `/taxonomies` | Список корней (`parent_id = -1`) |
| `TaxonomyTree` | `/taxonomies/{root}/tree` | Дерево выбранного корня |

Список корней показывает колонки `id`, «Название», «Веток» (число
детей), «Порядок», «Вес», «Удалено»; доступен `TrashedFilter`, действия
восстановления/удаления и переход по клику на строку в дерево корня.
Кнопка «Создать корень» (`CreateAction`) создаёт узел с
`parent_id = -1`.

Страница дерева работает с **ленивой загрузкой**:

- при открытии загружаются только корень и первый уровень его потомков;
  корень сразу развёрнут, его дети — свёрнуты;
- при раскрытии конкретного узла подгружаются только его непосредственные
  дети (первый уровень вглубь) и узел разворачивается; повторное
  раскрытие уже загруженных детей запросов не делает;
- состояние загрузки/раскрытия хранится в публичных свойствах Livewire
  `loadedParentIds` и `expandedNodeIds`; запрос ограничен корнем и детьми
  загруженных родителей;
- пакетный `with('children')` не используется (переопределены
  `getWithRelationQuery()` и `getRecords()`), иначе он загружал бы детей
  всех записей сразу;
- сортировка — `order`, `id`;
- поддерживает перетаскивание (меняет `parent_id` и `order`) и
  действия редактирования/удаления у записей; для действий запись
  резолвится напрямую по ключу (`resolveTreeRecord()`), поэтому модалка
  формы редактирования открывается корректно независимо от того, попал
  ли узел в текущее загруженное окно;
- добавление дочерних узлов требует подключения `AddChildAction` (см.
  §7.4);
- заголовок узла — локализованный `title`;
- кастомные Blade-шаблоны дерева: `resources/views/filament/taxonomy-tree/`
  (`tree`, `list`, `item`), подключаются через `TaxonomyTree::makeTree()`.

### 7.3. Форма узла

`TaxonomyForm`:

1. `translations` — Repeater переводов (locale/title/description);
2. `weight` — «Вес», `numeric()`, обязательное, дефолт `2.5`;
3. секция «Генератор заданий» — `test_resolver`, Select по
   зарегистрированным генераторам с placeholder «не задан (наследуется)».

Форма используется как ресурсная и для редактирования узлов в дереве
(пакет `solution-forest/filament-tree` берёт `TaxonomyResource::form()`).

### 7.4. Создание дочернего узла

Механика заложена в `App\Filament\Tree\Actions\AddChildAction`:
действие кладёт ID родителя в сессию (`taxonomy_parent_id`) и открывает
модалку создания; `Taxonomy::booted()` на `creating` подставляет
`parent_id` из сессии, если в модели он `null`/`-1`.

Важно: в текущей `TaxonomyTree` это действие **не зарегистрировано**
(`getTreeActions()` содержит только редактирование/удаление), поэтому
через UI дерева таксономий сейчас создаются только корни (кнопкой
«Создать корень»), а дочерние узлы создаются сидерами/кодом либо требуют
подключения `AddChildAction`. Модельный fallback по сессии при этом
работоспособен.

---

## 8. HTTP API

### 8.1. `GET /api/taxonomies/tree`

Требует `auth:sanctum`. Возвращает всё дерево живых узлов одним ответом
(корни — массив верхнего уровня; дети вложены в `children`):

```json
{
  "data": [
    {
      "id": 1,
      "parent_id": -1,
      "title": "Школьная программа РФ",
      "test_resolver": null,
      "description": "Классификация школьных образовательных программ РФ",
      "children": [
        {
          "id": 2,
          "parent_id": 1,
          "title": "Начальное общее образование",
          "test_resolver": null,
          "description": null,
          "children": []
        }
      ]
    }
  ]
}
```

Поля узла: `id`, `parent_id` (исходное значение из БД), `title`
(локализованный accessor), `test_resolver` (собственное значение узла,
без наследования), `description`, `children`.

Особенности:

- сортировка соседей — `order`, `id`;
- soft-deleted узлы не попадают в ответ;
- узел с отсутствующим живым родителем попадает в верхний уровень, но
  отдаёт исходный `parent_id`;
- ответ кэшируется на 1 час под ключом `api_taxonomy_tree`
  (`Cache::remember`); события модели для сброса кэша сейчас
  закомментированы. После правок дерева в Filament старый кэш может
  отдаваться до истечения TTL — сбрасывать явно (`Cache::forget('api_taxonomy_tree')`);
- `weight` в этот ответ не включён.

### 8.2. Фильтрация по таксономии в других API

Фильтры «по таксономии» обычно раскрывают поддерево (узел + потомки);
исключение — `/tests-proc`, который проверяет только сам узел:

| Endpoint | Параметр | Где раскрывается |
|----------|----------|------------------|
| `GET /api/lessons` | `tax` | `EloquentLessonsQuery` |
| `GET /api/lessons/learn` | `tax` | тот же запрос |
| `GET /api/courses`, `GET /api/student_courses` | `tax_id` | `EloquentCourseRepository` |
| `GET /api/teacher-tests` | `tax` | `TestsController::getTestsListQuery` |
| `GET /api/tests-proc` | `tax` | проверка собственного `test_resolver` узла (без раскрытия поддерева) |

Несуществующий узел в фильтре уроков/заданий даёт пустой результат.

---

## 9. Правила использования в других контекстах

### 9.1. Уроки (`Lessons`)

- Урок принадлежит **одному** узлу таксономии (уникальность
  `lesson_taxonomy.lesson_id`). Связь — `Lesson::taxonomies()`,
  `Taxonomy::lessons()`.
- API урока работает с полем `taxonomy_ids` (массив; фактически 0 или 1 id).
  Если `taxonomy_ids` передан в `PUT /api/lessons/{id}`, набор
  синхронизируется (`sync`) в `EloquentLessonAggregateRepository`.
- `LessonResource` (`GET /api/lessons/{id}`, `POST /api/lessons/make`,
  `PUT /api/lessons/{id}`) и `LessonListResource` (`GET /api/lessons`,
  `/api/lessons/learn`, `/api/lessons/actual`) отдают
  `weight` — вес первого (и единственного) узла из `taxonomies`:

  ```json
  {
    "id": 12,
    "title": "Урок",
    "taxonomy_ids": [5],
    "weight": 7.25
  }
  ```

  Список уроков eager-загружает `taxonomies:id,weight`, поэтому веса не
  порождают N+1. Если связи нет или узел soft-deleted — `weight: null`.
- Вес — **производное от таксономии** значение. Через урок его изменить
  нельзя: в валидации `PUT /api/lessons/{id}` поля `weight` нет, оно
  игнорируется. Смена `taxonomy_ids` меняет и возвращаемый вес.
- Правила соответствия заданий уроку (проверяются
  `LessonRulesChecker`/`LessonController::validateLessonRules`):
  1. если у урока есть таксономия, у прикреплённого задания должна быть
     хотя бы одна таксономия, входящая в расширенный набор «узел урока +
     его потомки»; иначе — 422;
  2. исключение — процедурное задание: ему таксономия не нужна; если у
     урока есть таксономия, а у задания её нет, это допустимо только для
     `is_proc`;
  3. если в уроке есть процедурное задание, у раздела урока (или предка)
     должен быть `test_resolver`;
  4. если у урока нет таксономии, проверка таксономий заданий не выполняется.
- Снапшот урока содержит `taxonomy_ids`; для процедурных блоков в снапшот
  пишется resolver-путь, вычисленный наследованием от таксономии урока
  (`EloquentProcedureResolverPath`).

### 9.2. Задания (`LessonBlock`, глобальные задания `Tasks`/`TasksProc`)

- Обычное (не процедурное) глобальное задание имеет **минимум одну**
  таксономию: при создании/обновлении в API
  `taxonomy_ids` обязателен и `min:1` (кроме `is_proc`).
- Процедурное задание (`is_proc = true`) не имеет таксономий:
  `taxonomy_ids` синхронизируется в пустой набор принудительно.
- Привязывать таксономии можно только к глобальным заданиям
  (`lesson_blocks.lesson_id IS NULL`) — guard в `LessonBlockTaxonomy`.
- Если задание уже используется в уроках, менять набор таксономий нельзя:
  API возвращает 422, домен — `TaskInUse::taxonomyChangeDenied`.
- Фильтр `GET /api/teacher-tests?tax=<id>` отбирает задания, у которых
  есть таксономия внутри поддерева.

### 9.3. Курсы (`Course`)

- Курс имеет одно nullable-поле `tax_id` (ветка курса).
- Листинг курсов фильтрует `tax_id` по поддереву (узел + потомки).
- Сменить ветку курса можно только пока в курсе нет уроков; иначе
  `CourseTaxonomyChangeDenied` (HTTP 422 `course_taxonomy_change_denied`).
  Темы без уроков смене не мешают.
- Application-слой дополнительно проверяет, что уроки с заданной веткой
  лежат в поддереве целевой таксономии (`EditCourseHeaderAction`).
- В ответах курса отдаётся `tax_id` (`null` — не привязан).

### 9.4. Прохождения (`Learn`)

- Списки прохождений могут отдавать `tax_id` урока
  (`LearnListResource` — первый/единственный узел `lesson.taxonomies`).
- Снапшот урока фиксирует `taxonomy_ids` на момент сборки; последующие
  изменения привязки урока на уже созданный снапшот не влияют.

---

## 10. Сидеры и эксплуатация

- `RussianSchoolCurriculumSeeder` — дерево «Школьная программа РФ»
  (ступень → предмет → класс → темы), переводы `ru`.
- `RussianHigherEducationCurriculumSeeder` — дерево «Высшее образование РФ».
- `taxonomy:seed-resolvers` — проставляет `test_resolver` листьям
  (см. §6.3).
- Изменения дерева в Filament не сбрасывают кэш API-дерева (см. §8.1) —
  при необходимости сбрасывать ключ `api_taxonomy_tree` вручную.

---

## 11. Инварианты (чек-лист)

- Корень — `parent_id = -1`; у соседей уникальный порядок не гарантирован
  БД, сортировка — `order`, затем `id`.
- Урок — не более одного узла таксономии (`UNIQUE(lesson_id)`).
- Глобальное обычное задание — минимум одна таксономия; процедурное —
  ни одной.
- Таксономии задания — только для `lesson_id IS NULL`.
- Вес урока = `taxonomies.weight` его узла; **не** хранится в `lessons`
  и не редактируется через урок API.
- Вес по умолчанию — `2.5` (миграция + модель).
- `test_resolver` наследуется вверх по `parent_id`; действует только
  точное совпадение с зарегистрированным генератором.
- Смена `tax_id` курса — только у курса без уроков.
- Поддерево во всех фильтрах — узел + все потомки.

---

## 12. Источники истины в коде

- `app/Models/Taxonomy.php`, `app/Models/TaxonomyTranslation.php`,
  `app/Models/LessonTaxonomy.php`, `app/Models/LessonBlockTaxonomy.php`
- `database/migrations/2026_10_23_000000_create_all_tables_pgsql.php`,
  `2026_10_28_173515_create_lesson_block_taxonomy_table.php`,
  `2026_11_03_113000_add_test_resolver_to_taxonomies.php`,
  `2026_12_25_100000_add_weight_to_taxonomies_table.php`
- `app/Filament/Resources/Taxonomies/**`, `app/Filament/Tree/Actions/AddChildAction.php`,
  `resources/views/filament/taxonomy-tree/**`
- `app/Http/Controllers/Api/TaxonomyController.php`,
  `app/Http/Controllers/Api/ResolversController.php`,
  `app/Http/Controllers/Api/LessonController.php`
- `app/Http/Resources/LessonResource.php`,
  `app/Http/Resources/LessonListResource.php`,
  `app/Http/Resources/LearnListResource.php`
- `app/Infrastructure/Persistence/Queries/EloquentLessonsQuery.php`,
  `app/Infrastructure/Learn/EloquentProcedureResolverPath.php`,
  `app/Infrastructure/Blocks/TestGenerator/Resolvers/TestResolverMap.php`,
  `app/Infrastructure/Course/Adapters/LessonReaderAdapter.php`
- `docs/test-generator-spec.md`, `docs/lessons/lessons-domain-spec.md`,
  `docs/course-domain-spec.md`, `docs/learn-domain-spec.md`
