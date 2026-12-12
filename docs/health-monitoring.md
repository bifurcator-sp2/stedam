# Health checks и мониторинг

Встроенный мониторинг приложения, воркеров и кронов. Пишет историю каждого
прогона, эмитит события при смене статуса, рассылает database-уведомления
админам и отдаёт Prometheus-совместимый `/metrics`.

> Формальная спецификация контрактов и модели данных —
> [`health-monitoring-spec.md`](health-monitoring-spec.md).

Grafana пока нет — формат метрик и схема БД уже стабильны, дашборд добавим
позже. Telegram-алерты работают: `chat_id` читаются из env, отправка — через
`TelegramAlertSender`.

---

## 1. Как это работает

```text
Scheduler → health:check (раз в минуту)
              │
              ├─ config/health.php → HealthCheckRegistry
              ├─ HealthChecker:
              │    ├─ выполняет due-проверки
              │    ├─ пишет КАЖДЫЙ прогон в health_checks
              │    ├─ обновляет health_check_states
              │    └─ при смене эффективного статуса:
              │         event HealthStatusChanged
              │
              └─ NotifyAdminsAboutHealthStatusChange
                    ├─ database-уведомление всем User::role('admin')
                    ├─ browser push (существующий WebPushServiceProvider)
                    └─ telegram (позже)
```

Слушатель зарегистрирован **явно** в `App\Providers\HealthServiceProvider`,
потому что в `bootstrap/app.php` стоит `withEvents(discover: false)`.

---

## 2. Таблицы

### `health_checks` — append-only история каждого прогона

| колонка | назначение |
|---|---|
| `check_key` | стабильный ключ, например `db.connection` |
| `component` | `app`, `database`, `redis`, `queue`, `scheduler`, `worker`, `cron`, `storage`, `backup`, `mail`, `external` |
| `status` | `ok` / `warning` / `critical` / `unknown` |
| `status_code` | `1` / `2` / `3` / `0` — для Grafana |
| `previous_status` / `previous_status_code` | предыдущий эффективный статус |
| `is_change` | это строка-событие смены статуса |
| `message` | короткое описание |
| `context` | JSONB с деталями (без секретов) |
| `labels` | JSONB (queue, heartbeat, url и т.п.) |
| `duration_ms` | длительность проверки |
| `checked_at` | время прогона (UTC, timestamptz) |

Индексы:

- `(check_key, checked_at)`;
- `(component, checked_at)`;
- частичный `(checked_at) WHERE is_change` для алертов/аннотаций;
- BRIN по `checked_at` для больших объёмов.

### `health_check_states` — текущее состояние

Одна строка на `check_key`: `status`, `status_code`, `previous_status`,
`changed_at`, `last_checked_at`, `consecutive_failures`,
`consecutive_successes`, `last_duration_ms`, `message`, `context`, `labels`.

Нужна для `/metrics`, быстрых запросов «что сейчас» и порогов
`failure_threshold` / `recovery_threshold`.

### `health_checks_daily` — суточный агрегат

Одна строка на `check_key` за UTC-сутки. Заполняется командой
`health:aggregate-daily` из `health_checks`; после этого сырые строки
можно удалять.

| колонка | назначение |
|---|---|
| `day` | UTC-день |
| `check_key` / `component` | проверка и компонент |
| `runs` | сколько раз проверка прогналась за день |
| `ok_count` / `warning_count` / `critical_count` / `unknown_count` | распределение эффективных статусов |
| `changes_count` | сколько раз менялся эффективный статус |
| `avg_duration_ms` / `min_duration_ms` / `max_duration_ms` | длительность за день |
| `first_checked_at` / `last_checked_at` | границы прогонов |
| `last_status` / `last_status_code` / `last_message` | последний результат дня |

Уникальный индекс `(check_key, day)` делает повторную агрегацию
идемпотентной: строка обновляется через upsert, дублей нет.

### Retention

- `health:aggregate-daily` — ежедневно в 04:00 UTC сворачивает все
  завершённые UTC-дни, которых ещё нет в агрегате. Это же добирает
  пропуски, если scheduler несколько дней не работал.
- `health:prune` — ежедневно в 04:30 удаляет `health_checks` старше
  `HEALTH_RETENTION_DAYS` (по умолчанию **30 дней**). Перед удалением
  доагрегирует пропущенные дни, поэтому сырьё не теряется, даже если
  агрегация отставала.
- `health:prune-daily` — 1-го числа каждого месяца в 05:00 удаляет
  `health_checks_daily` старше `HEALTH_DAILY_RETENTION_DAYS`
  (по умолчанию **365 дней**).

`health_check_states` не прунится: это текущее состояние известных проверок.

### Объём

При текущем `config/health.php` — 21 проверка: 10 с `interval=60`,
7 с `interval=300`, 3 с `interval=900`, 1 с `interval=3600`. Оценка —
для непрерывно работающего scheduler; если отдельные тики пропускаются,
фактическое число будет на несколько процентов меньше.

```text
10 × 1440 = 14 400
 7 ×  288 =  2 016
 3 ×   96 =    288
 1 ×   24 =     24
---------------------
за сутки    16 728
за 30 дней 501 840
```

То есть в `health_checks` за 30 дней накапливается около **502 тысяч
строк**. В `health_checks_daily` за 30 дней будет всего 630 строк
(21 × 30), а за год — около 7 665 строк.

---

## 3. Статусы и пороги

| статус | code | смысл |
|---|---:|---|
| `unknown` | 0 | нет данных |
| `ok` | 1 | норма |
| `warning` | 2 | деградация |
| `critical` | 3 | недоступно |

В `config/health.php` для каждой проверки:

```php
'interval' => 60,             // минимальный интервал между прогонами, сек
'failure_threshold' => 2,     // сколько подряд не-ok до смены статуса
'recovery_threshold' => 2,    // сколько подряд ok до возврата в ok
'cooldown' => 900,            // зарезервировано под будущую дедупликацию
```

Событие эмитится только при смене **эффективного** статуса. Первый
`unknown → ok` не уведомляет; `unknown → warning/critical` и recovery —
уведомляют. Потеря данных (`→ unknown`) не спамит.

---

## 4. Проверки

Список — в `config/health.php`. Реализации —
`app/Infrastructure/Health/Checks`.

| check_key | что проверяет |
|---|---|
| `app.http` | `GET /up` (local: `http://laravel.test/up`, prod: `http://app/up`) |
| `db.connection` | `SELECT 1` |
| `db.migrations` | нет ли pending-миграций |
| `redis.ping` | `PING` |
| `cache.roundtrip` | put/get/forget |
| `storage.public` | запись/чтение/удаление файла на `public` |
| `storage.s3` | то же на `s3_public` (если бакет настроен) |
| `disk.root` | свободное место |
| `queue.size` | размер очереди |
| `queue.oldest_job` | возраст старейшей задачи (redis) |
| `queue.failed_24h` | `failed_jobs` за 24 часа |
| `queue.worker.heartbeat` | job-heartbeat, обработанный queue-worker |
| `scheduler.heartbeat` | жив ли `schedule:work` |
| `worker.requested_actions.heartbeat` | существующий heartbeat `requested-actions:work` |
| `worker.pre_grader.heartbeat` | цикл `learn:pre-grade` |
| `cron.learn_make_grades` | последний запуск `learn:make-grades` |
| `cron.learn_archive` | последний запуск `learn:archive` |
| `cron.requested_actions_retain` | последний запуск retention |
| `cron.db_backup` | свежесть файла `*.dump` |
| `mail.smtp` | TCP + 220-баннер SMTP (без отправки письма) |
| `tls.certificate` | срок TLS-сертификата (если `APP_URL` — https) |

### Heartbeat'ы

Файлы лежат в `storage/framework/health/*.heartbeat` (общий storage-volume
в проде, bind-mount локально).

- `scheduler` — `health:heartbeat scheduler` раз в минуту;
- `queue-worker` — `QueueWorkerHeartbeatJob` раз в минуту через очередь;
- `pre-grader` — пишет сам цикл `learn:pre-grade`;
- `requested-actions` — существующий `WorkerHeartbeat`;
- кроны — `HealthHeartbeatWriter` в конце успешного запуска.

Если heartbeat отсутствует, проверка отдаёт **warning** (чтобы первый деплой
не спамил critical). Если файл есть, но устарел — **critical**.

---

## 5. Уведомления

`HealthStatusChanged` → `NotifyAdminsAboutHealthStatusChange`:

- получатели — `User::role('admin')`;
- канал — `database` (`HealthAlertNotification`);
- существующий `WebPushServiceProvider` дополнительно отправляет browser push;
- recovery тоже уведомляется.

Если роль `admin` ещё не создана, listener пишет warning в лог и не роняет
health-check.

### Telegram

Алерты дублируются в Telegram отдельным слушателем
`SendTelegramHealthAlert` → `TelegramAlertSender`. Это не канал
`HealthAlertNotification`: нотификация идёт каждому админу из БД, и канал
разослал бы одинаковый текст в одни и те же чаты по разу на админа.

```dotenv
HEALTH_TELEGRAM_ENABLED=true
HEALTH_TELEGRAM_BOT_TOKEN=<token>
HEALTH_TELEGRAM_CHAT_IDS=123456789,-1001234567890
```

- `chat_ids` — личные chat_id админов или id группы, куда добавлен бот;
- для личного чата админ должен сначала нажать `/start`;
- одно событие = одно сообщение на каждый chat_id;
- ошибки Telegram логируются, health-check не падает.

---

## 6. Prometheus / Grafana

Endpoint: `GET /metrics`, формат Prometheus text `0.0.4`.

Защита:

```dotenv
HEALTH_METRICS_TOKEN=<random>
```

Запрос:

```bash
curl -H "Authorization: Bearer $HEALTH_METRICS_TOKEN" https://stedam.ru/metrics
```

Метрики:

```text
health_status{check="db.connection",component="database",status="ok"} 1
health_status_code{check="db.connection",component="database"} 1
health_last_check_timestamp_seconds{check="db.connection",component="database"} 1796912674
health_check_duration_seconds{check="db.connection",component="database"} 0.012
health_consecutive_failures{check="db.connection",component="database"} 0
health_consecutive_successes{check="db.connection",component="database"} 2
queue_jobs{queue="default"} 0
queue_oldest_job_age_seconds{queue="default"} 0
```

Prometheus scrape:

```yaml
scrape_configs:
  - job_name: stedam
    metrics_path: /metrics
    authorization:
      credentials: <HEALTH_METRICS_TOKEN>
    static_configs:
      - targets: ['stedam.ru']
```

Grafana потом: state timeline по `health_status`, график
`health_check_duration_seconds`, аннотации по `is_change`, current status из
`health_check_states`.

Если Grafana будет подключаться к PostgreSQL напрямую — `health_checks` уже
совместим: `checked_at timestamptz`, `status_code smallint`, `labels jsonb`.
Нужна read-only роль `grafana_ro` и view при необходимости.

---

## 7. Внешний watchdog

Внутренний checker не может сообщить, если упали app/PostgreSQL/scheduler.
На VPS — host cron:

```bash
install -m 0755 docker/prod/health-watchdog.sh /usr/local/bin/stedam-health-watchdog.sh

crontab -e
* * * * * HEALTH_URL=https://stedam.ru/up HEALTH_METRICS_TOKEN=<token> /usr/local/bin/stedam-health-watchdog.sh
```

Скрипт проверяет `/up` и (если токен задан) статус `scheduler.heartbeat` в
`/metrics`. Сейчас пишет в syslog (`logger -t stedam-health`); когда появится
Telegram-бот, туда добавляется прямая отправка в Bot API — Laravel при этом
может быть уже недоступен.

---

## 8. Команды

```bash
php artisan health:check            # раз в минуту из scheduler
php artisan health:check --force    # прогнать всё, игнорируя interval
php artisan health:check --json     # машинный вывод

php artisan health:heartbeat scheduler
php artisan health:heartbeat cron.learn_make_grades --status=ok

php artisan health:aggregate-daily              # добрать все пропущенные дни
php artisan health:aggregate-daily --days=7     # последние 7 завершённых дней
php artisan health:aggregate-daily --date=2026-12-10
php artisan health:aggregate-daily --all        # переагрегировать всё

php artisan health:prune --days=30               # сырьё: 30 дней
php artisan health:prune-daily --days=365        # агрегаты: год
```

---

## 9. Эксплуатация

- `HEALTH_ENABLED=false` полностью выключает checker.
- `HEALTH_APP_URL` — явный URL для `app.http`; пусто — local
  `http://laravel.test/up`, prod `http://app/up`.
- `HEALTH_RETENTION_DAYS` — retention сырых `health_checks`, по умолчанию
  30 дней.
- `HEALTH_DAILY_RETENTION_DAYS` — retention `health_checks_daily`, по
  умолчанию 365 дней.
- `HEALTH_METRICS_TOKEN` — без него `/metrics` отдаёт 404.
- `HEALTH_TLS_URL` — URL для проверки сертификата; пусто — `APP_URL`.

После изменения `.env`: `php artisan config:clear`.
После деплоя кода: перезапустить `queue-worker`, `scheduler`, `pre-grader`,
`requested-actions-worker` (heartbeat-код должен загрузиться).

### Ограничения

- Внутренний checker не ловит полный отказ app/БД/scheduler — для этого
  внешний watchdog.
- `queue.worker.heartbeat` доказывает, что очередь разбирается, но при
  нескольких репликах не различает каждую конкретную. Для текущего одного
  `queue-worker` достаточно.
- `cron.learn_archive` / `retain` могут быть в warning до первого запуска
  после включения мониторинга — это ожидаемо.
- Секреты в `context` не пишем; проверки не логируют пароли/DSN.
