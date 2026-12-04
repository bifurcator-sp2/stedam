<?php

declare(strict_types=1);

/**
 * Настройки контекста Learn.
 *
 * Здесь — управляемые критерии системной архивации прохождений.
 * Всё переопределяется через .env без деплоя.
 */
return [
    /*
    | Резолвер снапшота урока (для start).
    |
    | Диск S3 (приватный), кэш lessonId→hash в Redis, distributed lock
    | на генерацию.
    */
    'snapshot' => [
        // driver: 's3' — боевой (Redis+S3+lock), 'hash' — лёгкий (только Redis).
        'driver'      => env('LEARN_SNAPSHOT_DRIVER', 's3'),
        'disk'        => env('LEARN_SNAPSHOT_DISK', 's3_private'),
        'prefix'      => env('LEARN_SNAPSHOT_PREFIX', 'learns/snapshots'),
        'cache_ttl'   => (int) env('LEARN_SNAPSHOT_CACHE_TTL', 3600),
        'lock_ttl'    => (int) env('LEARN_SNAPSHOT_LOCK_TTL', 10),
        'lock_wait'   => (int) env('LEARN_SNAPSHOT_LOCK_WAIT', 5),
    ],

    'archive' => [
        // Глобальный выключатель архивации.
        'enabled' => (bool) env('LEARN_ARCHIVE_ENABLED', true),

        // Сколько записей обрабатывать за один батч.
        'chunk' => (int) env('LEARN_ARCHIVE_CHUNK', 500),

        // Критерии по статусу: сколько дней держать прохождение в этом
        // статусе, прежде чем отправить в архив.
        //
        // Отсчёт ведётся от даты, соответствующей статусу (см. <date_field>):
        //   graded    → complete_date (fallback: status_date)
        //   created   → created_at
        //   scheduled → created_at
        //
        // Статусы БЕЗ записи не архивируются:
        //   done        — сдан, ждёт оценки учителя (нельзя терять);
        //   in_progress — ученик может вернуться (не архивируем авто).
        'after_days' => [
            'graded'    => (int) env('LEARN_ARCHIVE_GRADED_DAYS', 365),
            'created'   => (int) env('LEARN_ARCHIVE_CREATED_DAYS', 90),
            'scheduled' => (int) env('LEARN_ARCHIVE_SCHEDULED_DAYS', 90),
        ],
    ],
];
