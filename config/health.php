<?php

declare(strict_types=1);

use App\Infrastructure\Health\Checks\AppHttpCheck;
use App\Infrastructure\Health\Checks\BackupAgeCheck;
use App\Infrastructure\Health\Checks\CacheRoundtripCheck;
use App\Infrastructure\Health\Checks\DatabaseConnectionCheck;
use App\Infrastructure\Health\Checks\DatabaseMigrationsCheck;
use App\Infrastructure\Health\Checks\DiskSpaceCheck;
use App\Infrastructure\Health\Checks\HeartbeatCheck;
use App\Infrastructure\Health\Checks\MailSmtpCheck;
use App\Infrastructure\Health\Checks\QueueFailedJobsCheck;
use App\Infrastructure\Health\Checks\QueueOldestJobCheck;
use App\Infrastructure\Health\Checks\QueueSizeCheck;
use App\Infrastructure\Health\Checks\RedisPingCheck;
use App\Infrastructure\Health\Checks\StorageCheck;
use App\Infrastructure\Health\Checks\TlsCertificateCheck;

$healthRoot = storage_path('framework/health');
$heartbeat = static fn (string $name): string => $healthRoot.'/'.$name.'.heartbeat';

return [

    /*
    |--------------------------------------------------------------------------
    | Health checks
    |--------------------------------------------------------------------------
    |
    | Каждая проверка возвращает сырой статус (ok/warning/critical/unknown).
    | HealthChecker применяет failure_threshold/recovery_threshold и пишет
    | КАЖДЫЙ прогон в health_checks, а событие HealthStatusChanged эмитит
    | только при смене эффективного статуса.
    |
    | interval — минимальный интервал между прогонами одной проверки, сек.
    | failure_threshold — сколько подряд не-ok результатов нужно до смены
    |   эффективного статуса (1 — реагировать сразу).
    | recovery_threshold — сколько подряд ok нужно для возврата в ok.
    | cooldown — зарезервировано под будущую дедупликацию уведомлений.
    |
    */

    'enabled' => (bool) env('HEALTH_ENABLED', true),

    // Общий интервал запуска health:check (обычно раз в минуту).
    'interval' => (int) env('HEALTH_INTERVAL', 60),

    // Сырые прогоны (health_checks) храним 30 дней. Раз в сутки они
    // сворачиваются в health_checks_daily, поэтому дольше держать сырьё
    // незачем.
    'retention_days' => (int) env('HEALTH_RETENTION_DAYS', 30),

    // Суточные агрегаты (health_checks_daily) храним год. Чистятся раз в
    // месяц.
    'daily_retention_days' => (int) env('HEALTH_DAILY_RETENTION_DAYS', 365),

    // Блокировка, чтобы health:check не наложился сам на себя.
    'lock_seconds' => (int) env('HEALTH_LOCK_SECONDS', 55),

    // URL приложения для app.http. Пусто — local: http://laravel.test/up,
    // иначе http://app/up (сервис app в docker-сети).
    'app_url' => env('HEALTH_APP_URL'),

    /*
    | Prometheus endpoint /metrics. Пустой токен — endpoint отключён (404).
    | Grafana/Prometheus будут ходить с Authorization: Bearer <token>.
    */
    'metrics' => [
        'token' => (string) env('HEALTH_METRICS_TOKEN', ''),
    ],

    /*
    | Telegram-дубль health-алертов. chat_ids — запятая-разделённый список
    | админских чатов (личный chat_id или группа). Бот должен быть добавлен
    | в чат; для личного чата админ должен сначала нажать /start.
    | Отправку выполняет App\Infrastructure\Telegram\TelegramAlertSender
    | через слушатель SendTelegramHealthAlert (одно сообщение на событие).
    */
    'telegram' => [
        'enabled' => (bool) env('HEALTH_TELEGRAM_ENABLED', false),
        'bot_token' => (string) env('HEALTH_TELEGRAM_BOT_TOKEN', ''),
        'chat_ids' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('HEALTH_TELEGRAM_CHAT_IDS', '')),
        ))),
    ],

    'checks' => [

        'app.http' => [
            'check' => AppHttpCheck::class,
            'component' => 'app',
            'interval' => 60,
            'failure_threshold' => 2,
            'recovery_threshold' => 2,
            'cooldown' => 900,
            'options' => [
                'url' => env('HEALTH_APP_URL'),
                'timeout' => 5,
            ],
        ],

        'db.connection' => [
            'check' => DatabaseConnectionCheck::class,
            'component' => 'database',
            'interval' => 60,
            'failure_threshold' => 2,
            'recovery_threshold' => 2,
            'cooldown' => 900,
            'options' => [],
        ],

        'db.migrations' => [
            'check' => DatabaseMigrationsCheck::class,
            'component' => 'database',
            'interval' => 900,
            'failure_threshold' => 1,
            'recovery_threshold' => 2,
            'cooldown' => 3600,
            'options' => [],
        ],

        'redis.ping' => [
            'check' => RedisPingCheck::class,
            'component' => 'redis',
            'interval' => 60,
            'failure_threshold' => 2,
            'recovery_threshold' => 2,
            'cooldown' => 900,
            'options' => [],
        ],

        'cache.roundtrip' => [
            'check' => CacheRoundtripCheck::class,
            'component' => 'cache',
            'interval' => 300,
            'failure_threshold' => 2,
            'recovery_threshold' => 2,
            'cooldown' => 900,
            'options' => [],
        ],

        'storage.public' => [
            'check' => StorageCheck::class,
            'component' => 'storage',
            'interval' => 300,
            'failure_threshold' => 2,
            'recovery_threshold' => 2,
            'cooldown' => 900,
            'options' => ['disk' => 'public'],
        ],

        'storage.s3' => [
            'check' => StorageCheck::class,
            'component' => 'storage',
            'interval' => 900,
            'failure_threshold' => 2,
            'recovery_threshold' => 2,
            'cooldown' => 1800,
            'options' => ['disk' => 's3_public'],
        ],

        'disk.root' => [
            'check' => DiskSpaceCheck::class,
            'component' => 'app',
            'interval' => 300,
            'failure_threshold' => 2,
            'recovery_threshold' => 2,
            'cooldown' => 1800,
            'options' => [
                'path' => base_path(),
                'warning_percent' => 10,
                'critical_percent' => 5,
            ],
        ],

        'queue.size' => [
            'check' => QueueSizeCheck::class,
            'component' => 'queue',
            'interval' => 60,
            'failure_threshold' => 2,
            'recovery_threshold' => 2,
            'cooldown' => 900,
            'options' => [
                'warning' => 100,
                'critical' => 1000,
            ],
        ],

        'queue.oldest_job' => [
            'check' => QueueOldestJobCheck::class,
            'component' => 'queue',
            'interval' => 60,
            'failure_threshold' => 2,
            'recovery_threshold' => 2,
            'cooldown' => 900,
            'options' => [
                'warning_seconds' => 300,
                'critical_seconds' => 900,
            ],
        ],

        'queue.failed_24h' => [
            'check' => QueueFailedJobsCheck::class,
            'component' => 'queue',
            'interval' => 300,
            'failure_threshold' => 1,
            'recovery_threshold' => 2,
            'cooldown' => 1800,
            'options' => [
                'warning' => 5,
                'critical' => 50,
            ],
        ],

        'queue.worker.heartbeat' => [
            'check' => HeartbeatCheck::class,
            'component' => 'queue',
            'interval' => 60,
            'failure_threshold' => 1,
            'recovery_threshold' => 2,
            'cooldown' => 900,
            'options' => [
                'path' => $heartbeat('queue-worker'),
                'max_age' => 180,
            ],
        ],

        'scheduler.heartbeat' => [
            'check' => HeartbeatCheck::class,
            'component' => 'scheduler',
            'interval' => 60,
            'failure_threshold' => 1,
            'recovery_threshold' => 2,
            'cooldown' => 900,
            'options' => [
                'path' => $heartbeat('scheduler'),
                'max_age' => 180,
            ],
        ],

        'worker.requested_actions.heartbeat' => [
            'check' => HeartbeatCheck::class,
            'component' => 'worker',
            'interval' => 60,
            'failure_threshold' => 1,
            'recovery_threshold' => 2,
            'cooldown' => 900,
            'options' => [
                'path' => env(
                    'REQUESTED_ACTIONS_WORKER_HEARTBEAT_PATH',
                    storage_path('framework/requested-actions-worker.heartbeat'),
                ),
                'max_age' => 120,
                'fail_on_status' => false,
                'max_consecutive_failures' => 3,
            ],
        ],

        'worker.pre_grader.heartbeat' => [
            'check' => HeartbeatCheck::class,
            'component' => 'worker',
            'interval' => 60,
            'failure_threshold' => 1,
            'recovery_threshold' => 2,
            'cooldown' => 900,
            'options' => [
                'path' => $heartbeat('pre-grader'),
                'max_age' => 180,
                'fail_on_status' => false,
                'max_consecutive_failures' => 3,
            ],
        ],

        'cron.learn_make_grades' => [
            'check' => HeartbeatCheck::class,
            'component' => 'cron',
            'interval' => 60,
            'failure_threshold' => 1,
            'recovery_threshold' => 2,
            'cooldown' => 900,
            'options' => [
                'path' => $heartbeat('cron.learn_make_grades'),
                'max_age' => 180,
            ],
        ],

        'cron.learn_archive' => [
            'check' => HeartbeatCheck::class,
            'component' => 'cron',
            'interval' => 300,
            'failure_threshold' => 1,
            'recovery_threshold' => 2,
            'cooldown' => 3600,
            'options' => [
                'path' => $heartbeat('cron.learn_archive'),
                'max_age' => 93600,
            ],
        ],

        'cron.requested_actions_retain' => [
            'check' => HeartbeatCheck::class,
            'component' => 'cron',
            'interval' => 300,
            'failure_threshold' => 1,
            'recovery_threshold' => 2,
            'cooldown' => 3600,
            'options' => [
                'path' => $heartbeat('cron.requested_actions_retain'),
                'max_age' => 7200,
            ],
        ],

        'cron.db_backup' => [
            'check' => BackupAgeCheck::class,
            'component' => 'backup',
            'interval' => 900,
            'failure_threshold' => 1,
            'recovery_threshold' => 2,
            'cooldown' => 3600,
            'options' => [
                'disk' => env('BACKUP_DISK', 'local'),
                'path' => env('BACKUP_PATH', 'backups'),
                'max_age' => 93600,
            ],
        ],

        'mail.smtp' => [
            'check' => MailSmtpCheck::class,
            'component' => 'mail',
            'interval' => 300,
            'failure_threshold' => 2,
            'recovery_threshold' => 2,
            'cooldown' => 1800,
            'options' => [
                'timeout' => 5,
            ],
        ],

        'tls.certificate' => [
            'check' => TlsCertificateCheck::class,
            'component' => 'external',
            'interval' => 3600,
            'failure_threshold' => 1,
            'recovery_threshold' => 2,
            'cooldown' => 86400,
            'options' => [
                'url' => env('HEALTH_TLS_URL', env('APP_URL')),
                'warning_days' => 14,
                'critical_days' => 3,
            ],
        ],
    ],
];
