# Health checks и мониторинг — спецификация

**Статус:** реализовано (v1).
**Область:** Laravel-приложение `stedam`, PostgreSQL, Redis, очередь,
scheduler, долгоживущие воркеры, кроны, внешние зависимости.

Документ фиксирует контракты и поведение системы health-проверок. Краткая
эксплуатационная инструкция — [`health-monitoring.md`](health-monitoring.md).

---

## 0. Назначение и границы

### 0.1. Цель

Дать приложению единый механизм, который:

1. периодически проверяет важные компоненты приложения, воркеров и кроны;
2. хранит **каждый** прогон проверки в БД;
3. определяет **эффективный** статус с защитой от флаппинга;
4. эмитит событие при смене эффективного статуса;
5. рассылает database-уведомления всем администраторам (и browser push через
   существующий WebPush-канал);
6. отдаёт метрики в формате Prometheus для будущей Grafana;
7. дублирует алерты в Telegram (отдельный слушатель, checker не меняется).

### 0.2. Вне границ v1

- Установка и настройка Grafana/Prometheus (только контракт `/metrics`).
- Автоматический рестарт контейнеров по health-статусу.
- APM/трейсинг, профилирование, SLO-расчёты.
- Мониторинг отдельной реплики queue-worker при горизонтальном
  масштабировании (см. §19).

### 0.3. Связанные документы

| Документ | Роль |
|---|---|
| [`health-monitoring.md`](health-monitoring.md) | эксплуатация, команды, cron, Grafana/Prometheus |
| [`browser-push-spec.md`](browser-push-spec.md) | browser push для database-уведомлений |
| [`deploy-beget.md`](deploy-beget.md) | деплой и host-cron |

---

## 1. Термины

| Термин | Значение |
|---|---|
| Проверка (check) | Одна именованная проверка, например `db.connection` |
| Прогон | Одно выполнение проверки |
| Сырой статус | Результат проверки: `ok`/`warning`/`critical`/`unknown` |
| Эффективный статус | Статус после применения порогов; хранится в `health_check_states` |
| Событие | `HealthStatusChanged` при смене эффективного статуса |
| Heartbeat | JSON-файл с отметкой времени и состоянием воркера/крона |
| Админ | Пользователь с ролью `admin` (Spatie) |

---

## 2. Архитектура

```text
Scheduler ──every minute──▶ health:check
                               │
                               ├─ HealthCheckRegistry (config/health.php)
                               │    └─ HealthCheck implementations
                               │
                               ├─ HealthChecker
                               │    ├─ file lock storage/framework/health/check.lock
                               │    ├─ выполняет due-проверки
                               │    ├─ INSERT health_checks (каждый прогон)
                               │    ├─ UPSERT health_check_states
                               │    └─ при смене статуса:
                               │         DB::afterCommit → event HealthStatusChanged
                               │
                               └─ NotifyAdminsAboutHealthStatusChange
                                     ├─ database-уведомление всем admin
                                     ├─ browser push (через WebPushServiceProvider)
                                     └─ (future) telegram
```

Слушатель регистрируется **явно** в `App\Providers\HealthServiceProvider`:
в `bootstrap/app.php` включён `withEvents(discover: false)`.

---

## 3. Модель данных

### 3.1. `health_checks` — append-only история

Одна строка на **каждый** прогон.

| Колонка | Тип | Обяз. | Назначение |
|---|---|---:|---|
| `id` | bigserial PK | да | |
| `check_key` | varchar(100) | да | стабильный ключ проверки |
| `component` | varchar(50) | да | `app`, `database`, `redis`, `cache`, `queue`, `scheduler`, `worker`, `cron`, `storage`, `backup`, `mail`, `external` |
| `status` | varchar(16) | да | эффективный статус: `ok`/`warning`/`critical`/`unknown` |
| `status_code` | smallint | да | `1`/`2`/`3`/`0` |
| `previous_status` | varchar(16) | нет | предыдущий эффективный статус |
| `previous_status_code` | smallint | нет | код предыдущего |
| `is_change` | boolean | да | true — эффективный статус изменился |
| `message` | text | нет | короткое описание |
| `context` | jsonb | нет | детали без секретов |
| `labels` | jsonb | нет | размерности (queue, heartbeat, url) |
| `duration_ms` | integer | нет | длительность прогона |
| `checked_at` | timestamptz | да | время прогона (UTC) |
| `created_at` | timestamptz | да | default now() |

Индексы:

- `health_checks_check_time_idx (check_key, checked_at)`;
- `health_checks_component_time_idx (component, checked_at)`;
- `health_checks_changes_idx (checked_at DESC) WHERE is_change = TRUE`;
- `health_checks_checked_at_brin USING BRIN (checked_at)`.

### 3.2. `health_check_states` — текущее состояние

Одна строка на `check_key` (PK — `check_key`).

| Колонка | Тип | Назначение |
|---|---|---|
| `check_key` | varchar(100) PK | ключ проверки |
| `component` | varchar(50) | компонент |
| `status` / `status_code` | varchar(16) / smallint | текущий эффективный статус |
| `previous_status` | varchar(16), null | предыдущий эффективный |
| `changed_at` | timestamptz, null | когда статус изменился последний раз |
| `last_checked_at` | timestamptz | последний прогон |
| `consecutive_failures` | integer | подряд не-ok |
| `consecutive_successes` | integer | подряд ok |
| `last_notified_at` | timestamptz, null | когда последний раз уведомляли |
| `last_duration_ms` | integer, null | длительность последнего прогона |
| `message` | text, null | сообщение последнего прогона |
| `context` | jsonb, null | контекст последнего прогона |
| `labels` | jsonb, null | метки |
| `created_at` / `updated_at` | timestamptz | timestamps |

### 3.3. `health_checks_daily` — суточный агрегат

Одна строка на `(check_key, day)`, где `day` — UTC-сутки.

| Колонка | Тип | Обяз. | Назначение |
|---|---|---:|---|
| `id` | bigserial PK | да | |
| `day` | date | да | UTC-день |
| `check_key` | varchar(100) | да | ключ проверки |
| `component` | varchar(50) | да | компонент |
| `runs` | integer | да | число прогонов за день |
| `ok_count` | integer | да | прогонов со статусом `ok` |
| `warning_count` | integer | да | прогонов со статусом `warning` |
| `critical_count` | integer | да | прогонов со статусом `critical` |
| `unknown_count` | integer | да | прогонов со статусом `unknown` |
| `changes_count` | integer | да | число смен эффективного статуса |
| `avg_duration_ms` | integer, null | нет | средняя длительность |
| `min_duration_ms` | integer, null | нет | минимальная длительность |
| `max_duration_ms` | integer, null | нет | максимальная длительность |
| `first_checked_at` | timestamptz, null | нет | первый прогон дня |
| `last_checked_at` | timestamptz, null | нет | последний прогон дня |
| `last_status` | varchar(16), null | нет | последний эффективный статус |
| `last_status_code` | smallint, null | нет | код последнего статуса |
| `last_message` | text, null | нет | сообщение последнего прогона |
| `created_at` / `updated_at` | timestamptz | да | timestamps |

Индексы:

- уникальный `(check_key, day)` — идемпотентный upsert;
- `(day)` — для месячной очистки.

Заполняется командой `health:aggregate-daily`: она берёт **завершённые**
UTC-дни из `health_checks` и делает `INSERT ... ON CONFLICT DO UPDATE`.
Границы суток заданы в UTC (`checked_at AT TIME ZONE 'UTC'`), поэтому
результат не зависит от таймзоны сессии PostgreSQL.

### 3.4. Retention

- `health:aggregate-daily` — ежедневно в 04:00 UTC агрегирует завершённые
  дни, которых ещё нет в `health_checks_daily` (в том числе пропущенные
  за прошлые дни).
- `health:prune --days=N` (по умолчанию `HEALTH_RETENTION_DAYS=30`)
  удаляет `health_checks.checked_at < today(UTC) - N days`. Запуск —
  ежедневно в 04:30. Перед удалением команда доагрегирует пропущенные дни
  из диапазона удаления; если агрегация упала, удаление не выполняется.
- `health:prune-daily --days=N` (по умолчанию
  `HEALTH_DAILY_RETENTION_DAYS=365`) удаляет `health_checks_daily.day <
  today(UTC) - N days`. Запуск — 1-го числа каждого месяца в 05:00.

`health_check_states` не прунится: это текущее состояние известных проверок.

#### Объём

При 21 проверке (10 × 60 с, 7 × 300 с, 3 × 900 с, 1 × 3600 с) и
непрерывно работающем scheduler:

- `health_checks`: 16 728 строк/сутки, **501 840 строк за 30 дней**;
- `health_checks_daily`: 630 строк за 30 дней, ~7 665 строк за год.

Пропущенные тики scheduler уменьшают фактическое число на несколько
процентов.

---

## 4. Статусы и пороги

### 4.1. Статусы

| Статус | Код | Смысл |
|---|---:|---|
| `unknown` | 0 | нет данных / не запускалось |
| `ok` | 1 | норма |
| `warning` | 2 | деградация, сервис работает |
| `critical` | 3 | недоступно / критично |

### 4.2. Пороги

В `config/health.php` для каждой проверки:

- `interval` — минимальный интервал между прогонами, сек;
- `failure_threshold` — сколько подряд не-ok результатов до смены
  эффективного статуса (1 — сразу);
- `recovery_threshold` — сколько подряд ok до возврата в `ok`;
- `cooldown` — зарезервировано под будущую дедупликацию.

### 4.3. Алгоритм эффективного статуса

1. Если состояния ещё нет — эффективный статус равен сырому.
2. Если сырой `ok`:
   - `consecutive_successes + 1 >= recovery_threshold` → `ok`;
   - иначе сохраняется предыдущий эффективный статус.
3. Если сырой `warning`/`critical`/`unknown`:
   - `consecutive_failures + 1 >= failure_threshold` → сырой статус;
   - иначе сохраняется предыдущий эффективный статус.

`consecutive_failures`/`consecutive_successes` обновляются по **сырому**
результату.

### 4.4. Когда эмитится событие

Событие эмитится при любом изменении эффективного статуса
(`is_change = true`), но `shouldNotify()` в событии определяет, нужно ли
уведомление:

| Переход | Уведомление |
|---|---|
| `unknown → ok` | нет |
| `* → unknown` | нет |
| `ok → warning/critical` | да |
| `warning ↔ critical` | да |
| `warning/critical → ok` | да (recovery) |
| `ok → ok` | события нет |

---

## 5. Контракт проверки

```php
namespace App\Domain\Health;

interface HealthCheck
{
    public function run(): HealthCheckResult;
}
```

`HealthCheckResult` — readonly DTO:

```php
final readonly class HealthCheckResult
{
    public function __construct(
        public HealthStatus $status,
        public string $message = '',
        public array $context = [],
        public array $labels = [],
    ) {}
}
```

Правила:

- проверка не должна бросать исключения наружу, если может вернуть
  осмысленный статус;
- `HealthChecker` ловит любое исключение и превращает его в `critical` с
  текстом ошибки и классом исключения;
- `context` не должен содержать пароли/токены/DSN с секретами;
- `labels` — низкокардинальные размерности.

Классы проверок получают options через конструктор:

```php
public function __construct(private array $options = []) {}
```

Реестр собирает их через `app()->makeWith($class, ['options' => $options])`.

---

## 6. Реестр и конфигурация

`App\Infrastructure\Health\HealthCheckRegistry` читает `health.checks` из
`config/health.php`:

```php
'checks' => [
    'db.connection' => [
        'check' => DatabaseConnectionCheck::class,
        'component' => 'database',
        'interval' => 60,
        'failure_threshold' => 2,
        'recovery_threshold' => 2,
        'cooldown' => 900,
        'options' => [],
    ],
    // ...
],
```

- `enabled` (необязательный) — выключить проверку;
- отсутствующий/невалидный класс → warning в лог, проверка пропускается;
- `interval = 0` — запускать при каждом `health:check`;
- due-проверка: `last_checked_at + interval <= now()`.

---

## 7. Перечень проверок v1

| check_key | component | interval | failure | recovery | max_age/пороги | Что проверяет |
|---|---|---:|---:|---:|---|---|
| `app.http` | app | 60 | 2 | 2 | timeout 5s | `GET /up` (local `http://laravel.test/up`, prod `http://app/up`) |
| `db.connection` | database | 60 | 2 | 2 | | `SELECT 1` |
| `db.migrations` | database | 900 | 1 | 2 | | нет pending-миграций |
| `redis.ping` | redis | 60 | 2 | 2 | | `PING` |
| `cache.roundtrip` | cache | 300 | 2 | 2 | | put/get/forget |
| `storage.public` | storage | 300 | 2 | 2 | disk `public` | запись/чтение/удаление |
| `storage.s3` | storage | 900 | 2 | 2 | disk `s3_public` | то же; если бакет не настроен — `ok` |
| `disk.root` | app | 300 | 2 | 2 | warning 10%, critical 5% | свободное место |
| `queue.size` | queue | 60 | 2 | 2 | warning 100, critical 1000 | размер очереди |
| `queue.oldest_job` | queue | 60 | 2 | 2 | warning 300s, critical 900s | возраст старейшей задачи (redis) |
| `queue.failed_24h` | queue | 300 | 1 | 2 | warning 5, critical 50 | `failed_jobs` за 24ч |
| `queue.worker.heartbeat` | queue | 60 | 1 | 2 | max_age 180s | job-heartbeat очереди |
| `scheduler.heartbeat` | scheduler | 60 | 1 | 2 | max_age 180s | `schedule:work` |
| `worker.requested_actions.heartbeat` | worker | 60 | 1 | 2 | max_age 120s, fail_on_status=false, max_failures 3 | существующий heartbeat |
| `worker.pre_grader.heartbeat` | worker | 60 | 1 | 2 | max_age 180s, fail_on_status=false, max_failures 3 | цикл `learn:pre-grade` |
| `cron.learn_make_grades` | cron | 60 | 1 | 2 | max_age 180s | heartbeat `learn:make-grades` |
| `cron.learn_archive` | cron | 300 | 1 | 2 | max_age 93600s (26ч) | heartbeat `learn:archive` |
| `cron.requested_actions_retain` | cron | 300 | 1 | 2 | max_age 7200s (2ч) | heartbeat retention |
| `cron.db_backup` | backup | 900 | 1 | 2 | max_age 93600s | свежесть `*.dump` |
| `mail.smtp` | mail | 300 | 2 | 2 | timeout 5s | TCP + 220-баннер SMTP |
| `tls.certificate` | external | 3600 | 1 | 2 | warning 14д, critical 3д | срок TLS-сертификата |

### 7.1. Поведение проверок

- `app.http`: HTTP 2xx → ok; иначе critical; исключение → critical.
- `db.migrations`: pending 0 → ok; иначе warning (не critical).
- `storage.s3`: пустой bucket → ok «не настроен»; ошибка S3 → critical.
- `queue.oldest_job`: не-redis → ok «не поддерживается»; пустая очередь → ok.
- `queue.failed_24h`: ошибка чтения таблицы → warning.
- `mail.smtp`: mailer не smtp (`log`/`array`) → ok «пропущено».
- `tls.certificate`: не https → ok «пропущено»; сетевая ошибка/таймаут →
  warning; ошибка сертификата (`certificate`) → critical.
- `cron.db_backup`: нет файлов → warning; свежий файл → ok; старый →
  critical.

---

## 8. Heartbeat-протокол

### 8.1. Формат

JSON-файл, атомарная запись через temporary + rename:

```json
{
  "status": "ok",
  "updated_at": "2026-12-10T15:55:00+00:00",
  "pid": 1,
  "host": "queue-worker-1",
  "queue": "default",
  "queue_connection": "redis",
  "consecutive_failures": 0,
  "last_error": null
}
```

Обязательные поля: `status`, `updated_at`. Остальные — опциональны.

### 8.2. Пути

| Heartbeat | Путь | Кто пишет | max_age |
|---|---|---|---:|
| `scheduler` | `storage/framework/health/scheduler.heartbeat` | `health:heartbeat scheduler` | 180s |
| `queue-worker` | `storage/framework/health/queue-worker.heartbeat` | `QueueWorkerHeartbeatJob` | 180s |
| `pre-grader` | `storage/framework/health/pre-grader.heartbeat` | цикл `learn:pre-grade` | 180s |
| `requested-actions` | `storage/framework/requested-actions-worker.heartbeat` (конфигурируемо) | `requested-actions:work` | 120s |
| `cron.learn_make_grades` | `storage/framework/health/cron.learn_make_grades.heartbeat` | команда | 180s |
| `cron.learn_archive` | `storage/framework/health/cron.learn_archive.heartbeat` | команда | 26ч |
| `cron.requested_actions_retain` | `storage/framework/health/cron.requested_actions_retain.heartbeat` | команда | 2ч |

### 8.3. Статусы heartbeat

- нет файла/битый JSON → **warning** (первый деплой/крон ещё не запускался);
- возраст > `max_age` → **critical**;
- `status` ∈ `failed`, `stopped`, `error` и `fail_on_status=true` →
  **critical**;
- `consecutive_failures >= max_consecutive_failures` → **critical**.

### 8.4. Почему файлы

Heartbeat не должен зависеть от Redis/БД: если Redis упал, это не должно
выглядеть как «воркер здоров». В проде `storage` — общий volume для app,
queue-worker, scheduler, pre-grader, requested-actions; локально — bind-mount.

---

## 9. Событие `HealthStatusChanged`

```php
final readonly class HealthStatusChanged
{
    public function __construct(
        public string $checkKey,
        public string $component,
        public HealthStatus $from,
        public HealthStatus $to,
        public string $message,
        public array $context,
        public CarbonImmutable $occurredAt,
    ) {}
}
```

- эмитится **после коммита** транзакции (`DB::afterCommit`);
- `shouldNotify()`: false для `unknown→ok`, `*→unknown`, `from===to`;
  true для деградации и recovery;
- `isRecovery()`: `from` — warning/critical и `to === ok`.

---

## 10. Уведомления

### 10.1. Слушатель

`App\Listeners\Health\NotifyAdminsAboutHealthStatusChange`:

1. если `shouldNotify() === false` — выход;
2. `User::role('admin')->get()`;
3. если роль не найдена/админов нет — warning в лог, выход;
4. `Notification::send($admins, new HealthAlertNotification($event))`;
5. `health_check_states.last_notified_at = now()`;
6. ошибки отправки ловятся и логируются, checker не падает.

### 10.2. `HealthAlertNotification`

- канал: `database` (сейчас);
- payload:

```json
{
  "title": "Health alert: queue — Критично",
  "text": "Heartbeat устарел: 300s > 180s",
  "level": "critical",
  "check": "queue.worker.heartbeat",
  "component": "queue",
  "from": "ok",
  "status": "critical",
  "status_code": 3,
  "context": { "...": "..." },
  "occurred_at": "2026-12-10T15:55:00+00:00",
  "url": "/app/notifications"
}
```

- recovery: `title = "Восстановление: <component>"`, `level = info`;
- browser push отправляется существующим `WebPushServiceProvider` (он слушает
  `NotificationSent` с `channel=database`) — это согласованное поведение;
- Telegram реализован отдельным слушателем `SendTelegramHealthAlert` →
  `TelegramAlertSender`: одно сообщение на событие в каждый
  `HEALTH_TELEGRAM_CHAT_IDS`, без дублей на каждого админа из БД.

---

## 11. Prometheus `/metrics`

### 11.1. Доступ

`GET /metrics`:

- `HEALTH_METRICS_TOKEN` пуст → `404`;
- токен не совпал → `403`;
- `Authorization: Bearer <token>` (или `?token=`) → `200`,
  `Content-Type: text/plain; version=0.0.4; charset=utf-8`.

### 11.2. Метрики

```text
# HELP health_status Current health status (1 for the active status label)
# TYPE health_status gauge
health_status{check="db.connection",component="database",status="ok"} 1

# HELP health_status_code Numeric status: 0=unknown, 1=ok, 2=warning, 3=critical
health_status_code{check="db.connection",component="database"} 1

health_last_check_timestamp_seconds{check="db.connection",component="database"} 1796912674
health_check_duration_seconds{check="db.connection",component="database"} 0.012
health_consecutive_failures{check="db.connection",component="database"} 0
health_consecutive_successes{check="db.connection",component="database"} 2

queue_jobs{queue="default"} 0
queue_oldest_job_age_seconds{queue="default"} 0
```

`queue_*` берутся из `context` проверок `queue.size` и `queue.oldest_job`,
если они присутствуют.

### 11.3. Grafana

- Prometheus scrape `/metrics` с bearer-токеном;
- state timeline по `health_status`;
- график `health_check_duration_seconds`;
- аннотации по `is_change`;
- current status — `health_check_states` / `health_status_code`;
- альтернативно Grafana PostgreSQL datasource: `health_checks` уже совместим
  (`timestamptz`, `status_code`, `labels jsonb`); нужна read-only роль.

---

## 12. Планировщик и команды

### 12.1. Расписание

```php
Schedule::command('health:check')->everyMinute()->runInBackground();

Schedule::command('health:aggregate-daily')->dailyAt('04:00')
    ->withoutOverlapping()->onOneServer()->runInBackground();

Schedule::command('health:prune')->dailyAt('04:30')
    ->withoutOverlapping()->onOneServer();

Schedule::command('health:prune-daily')->monthlyOn(1, '05:00')
    ->withoutOverlapping()->onOneServer();

Schedule::command('health:heartbeat scheduler')->everyMinute();

Schedule::call(fn () => QueueWorkerHeartbeatJob::dispatch())
    ->name('health:queue-worker-heartbeat')
    ->everyMinute()->withoutOverlapping()->onOneServer();
```

`health:check` **не** использует cache-локи (`withoutOverlapping`/
`onOneServer`), потому что должен запускаться и при недоступном Redis.
Защита от наложения — файловый `flock` на
`storage/framework/health/check.lock`.

### 12.2. Команды

| Команда | Назначение |
|---|---|
| `health:check [--force] [--json]` | прогнать due-проверки (или все) |
| `health:heartbeat <name> [--status=ok] [--message=]` | записать файловый heartbeat |
| `health:aggregate-daily [--date=Y-m-d] [--days=N] [--all]` | свернуть завершённые UTC-дни в `health_checks_daily` |
| `health:prune [--days=N]` | доагрегировать пропуски и удалить старые `health_checks` |
| `health:prune-daily [--days=N]` | удалить старые `health_checks_daily` |

### 12.3. Очередь

`QueueWorkerHeartbeatJob`:

- `ShouldQueue`, `ShouldBeUnique`, `uniqueFor=120`, `tries=1`;
- пишет `queue-worker.heartbeat` с `queue`/`queue_connection`;
- если воркер мёртв/очередь стоит — файл стареет, проверка срабатывает.

---

## 13. Конкурентность и ошибки

- `health:check` — один процесс: файловый `flock`;
- `health:aggregate-daily`, `health:prune`, `health:prune-daily` —
  cache-локи `withoutOverlapping`/`onOneServer`, пропуск при недоступном
  Redis допустим (следующий запуск доберёт пропущенные дни);
- `QueueWorkerHeartbeatJob` — `ShouldBeUnique`;
- проверки изолированы: исключение одной не мешает остальным;
- общий сбой `health:check` (например, БД недоступна) → команда возвращает
  `FAILURE`, пишет ошибку в лог; внешний watchdog;
- событие — после коммита, чтобы слушатели не увидели незакоммиченное
  состояние.

---

## 14. Безопасность

- `/metrics` защищён bearer-токеном; пустой токен = endpoint отключён;
- `context` не должен содержать секреты; проверки не логируют пароли;
- уведомления получают только пользователи с ролью `admin`;
- health-история доступна только приложению; Grafana — read-only роль,
  если будет прямое подключение к PostgreSQL;
- внешний watchdog использует syslog; Telegram-токен — только env.

---

## 15. Внешний watchdog

Внутренний checker не может обнаружить полный отказ app/PostgreSQL/
scheduler. На VPS — host-cron:

```bash
* * * * * HEALTH_URL=https://stedam.ru/up HEALTH_METRICS_TOKEN=<token> \
  /usr/local/bin/stedam-health-watchdog.sh
```

Скрипт `docker/prod/health-watchdog.sh`:

1. `GET $HEALTH_URL` (по умолчанию `https://stedam.ru/up`) — 2xx;
2. если задан токен — `GET /metrics`, проверяет
   `health_status{check="scheduler.heartbeat",component="scheduler",status="ok"} 1`;
3. при ошибке — `logger -t stedam-health` + exit 1; позже — прямая отправка
   в Telegram Bot API (Laravel может быть недоступен).

---

## 16. Конфигурация

| env | default | Назначение |
|---|---|---|
| `HEALTH_ENABLED` | `true` | глобальный выключатель |
| `HEALTH_INTERVAL` | `60` | общий интервал checker'а (справочно) |
| `HEALTH_RETENTION_DAYS` | `30` | retention `health_checks`, дней |
| `HEALTH_DAILY_RETENTION_DAYS` | `365` | retention `health_checks_daily`, дней |
| `HEALTH_LOCK_SECONDS` | `55` | зарезервировано/для совместимости |
| `HEALTH_APP_URL` | — | URL для `app.http`; пусто — local `http://laravel.test/up`, prod `http://app/up` |
| `HEALTH_METRICS_TOKEN` | — | bearer для `/metrics`; пусто — 404 |
| `HEALTH_TELEGRAM_ENABLED` | `false` | включает Telegram-дубль алертов |
| `HEALTH_TELEGRAM_BOT_TOKEN` | — | токен бота |
| `HEALTH_TELEGRAM_CHAT_IDS` | — | comma-separated chat_id админов/группы |
| `HEALTH_TLS_URL` | `APP_URL` | URL для TLS-проверки |
| `REQUESTED_ACTIONS_WORKER_HEARTBEAT_PATH` | `storage/framework/requested-actions-worker.heartbeat` | путь heartbeat |
| `BACKUP_DISK` / `BACKUP_PATH` | `local` / `backups` | диск/каталог бэкапов |

После изменения env: `php artisan config:clear`.

---

## 17. Тестирование

Реализованы тесты:

- `tests/Feature/Health/HealthCheckTest.php`:
  - каждый прогон пишется в `health_checks`;
  - состояние обновляется;
  - critical → database-уведомление админу;
  - initial ok не уведомляет;
  - recovery уведомляет;
  - `failure_threshold` применяется.
- `tests/Feature/Health/HealthMetricsTest.php`:
  - `/metrics` 404 без токена, 403 с неверным, 200 с верным;
  - формат Prometheus, ключевые метрики.
- `tests/Feature/Health/HeartbeatCheckTest.php`:
  - missing → warning; fresh → ok; stale → critical.
- `tests/Feature/Health/HealthDailyAggregationTest.php`:
  - суточный агрегат по каждому `check_key`;
  - идемпотентный upsert и явный `--date` для пересборки дня;
  - добор пропущенных дней, `--days`, `--all`, валидация опций;
  - `health:prune` доагрегирует день перед удалением сырья;
  - `health:prune-daily` удаляет агрегаты старше retention.

Прогон:

```bash
php artisan test tests/Feature/Health
```

Текущий результат: **21 passed, 90 assertions**.

### 17.1. Приёмочные критерии

- [x] `health_checks` пишется на каждый прогон, `is_change` корректен.
- [x] `health_check_states` отражает текущий эффективный статус.
- [x] Пороги failure/recovery работают.
- [x] `critical` и recovery дают database-уведомления админам.
- [x] browser push уходит через существующий канал.
- [x] `/metrics` защищён токеном и отдаёт Prometheus-текст.
- [x] heartbeat'ы scheduler/queue/pre-grader/requested-actions/кронов.
- [x] host-cron watchdog проверяет `/up` и `scheduler.heartbeat`.
- [x] `health_checks_daily` заполняется раз в сутки и идемпотентен.
- [x] сырьё хранится 30 дней, агрегаты — год; очистка не теряет историю.
- [x] Документация и env-примеры обновлены.

---

## 18. Ограничения и future work

1. **Полный отказ app/БД/scheduler** внутренним checker'ом не ловится —
   только внешним watchdog.
2. **Несколько реплик queue-worker**: heartbeat job доказывает, что очередь
   разбирается, но не различает каждую реплику. Для масштабирования —
   отдельные heartbeat-очереди/имена.
3. **`cron.learn_archive` / `cron.requested_actions_retain`** могут быть в
   warning до первого запуска после включения мониторинга — это ожидаемо.
4. **TLS-проверка** из контейнера может дать warning при hairpin NAT;
   проверка сертификата — critical, сетевая ошибка — warning.
5. **Telegram** реализован: `SendTelegramHealthAlert` + `TelegramAlertSender`; включается `HEALTH_TELEGRAM_ENABLED`.
6. **Grafana** пока не установлена: контракт `/metrics` готов.
7. **Cooldown** в конфиге зарезервирован, но в v1 не применяется; защита от
   флаппинга — через `failure_threshold`/`recovery_threshold`.
8. **Retention** — простой prune; при росте объёма — партиционирование
   `health_checks` по месяцам.

---

## 19. Rollout

1. `php artisan migrate --force`.
2. `php artisan config:clear`.
3. Задать `HEALTH_METRICS_TOKEN` (если нужен `/metrics`).
4. Перезапустить `queue-worker`, `scheduler`, `pre-grader`,
   `requested-actions-worker` — чтобы загрузился heartbeat-код.
5. Установить host-cron watchdog (см. §15).
6. Проверить `/metrics`, `health:check --force`, записи в
   `health_checks`/`health_check_states`.
7. При появлении Grafana — настроить scrape и дашборд.
8. Для Telegram — задать `HEALTH_TELEGRAM_BOT_TOKEN` и
   `HEALTH_TELEGRAM_CHAT_IDS`, включить `HEALTH_TELEGRAM_ENABLED`.
