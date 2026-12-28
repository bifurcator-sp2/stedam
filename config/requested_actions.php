<?php

declare(strict_types=1);
use App\Domain\RequestedActions\Handlers\RequestedActionStudentToPlaneSchedule;
use App\Domain\RequestedActions\Handlers\RequestedActionStudentToTeacher;
use App\Domain\RequestedActions\Handlers\RequestedActionTeacherInviteStudent;

/*
 * Конфигурация механизма «действий по запросу» (RequestedAction).
 *
 * handlers — карта alias → FQCN обработчика. Alias хранится в колонке
 * `handler` агрегата; неизвестный alias → HandlerNotFoundException.
 *
 * retention — границы жизни помесячных партиций:
 *   active_months        — N: сколько месяцев хранится активная ветка (complete=false);
 *   complete_days        — M: сколько дней хранится завершённая ветка (complete=true);
 *   lock_timeout_seconds — lock_timeout сессии retention-воркеров.
 *
 * stale — пороги stale-recovery для approved-агрегатов:
 *   not_started_hours — T1: handle() ни разу не запускался;
 *   retry_exhausted_days — T2: handle() запускался и падал.
 *
 * workers — размеры батчей воркеров.
 *
 * worker — долгоживущий `requested-actions:work` и его healthcheck:
 *   sleep_seconds                  — пауза между горячими циклами (messaging +
 *                                    handle-approved), сек;
 *   maintenance_interval_seconds   — как часто гонять retention/prune/stale, сек;
 *   max_time_seconds               — время жизни процесса до планового
 *                                    перезапуска (0 — не перезапускать), сек;
 *   max_consecutive_failures       — сколько неудачных циклов подряд терпеть
 *                                    до выхода с кодом 1 (перезапуск Docker'ом);
 *   heartbeat_path                 — файл состояния; null → storage/framework;
 *   health_max_age_seconds         — допустимый возраст heartbeat для
 *                                    `requested-actions:health`;
 *   health_max_consecutive_failures — порог ошибок, при котором healthcheck
 *                                    считает воркер нездоровым.
 */

return [
    'handlers' => [
        'StudentToTeacher' => RequestedActionStudentToTeacher::class,
        'TeacherInviteStudent' => RequestedActionTeacherInviteStudent::class,
        'StudentToPlaneSchedule' => RequestedActionStudentToPlaneSchedule::class,
    ],

    'retention' => [
        'active_months' => (int) env('REQUESTED_ACTIONS_ACTIVE_MONTHS', 6),
        'complete_days' => (int) env('REQUESTED_ACTIONS_COMPLETE_DAYS', 30),
        'lock_timeout_seconds' => (int) env('REQUESTED_ACTIONS_LOCK_TIMEOUT', 5),
    ],

    'stale' => [
        'not_started_hours' => (int) env('REQUESTED_ACTIONS_STALE_T1_HOURS', 24),
        'retry_exhausted_days' => (int) env('REQUESTED_ACTIONS_STALE_T2_DAYS', 7),
    ],

    'workers' => [
        'batch_size' => (int) env('REQUESTED_ACTIONS_BATCH_SIZE', 100),
    ],

    'worker' => [
        'sleep_seconds' => (int) env('REQUESTED_ACTIONS_WORKER_SLEEP', 5),
        'maintenance_interval_seconds' => (int) env('REQUESTED_ACTIONS_WORKER_MAINTENANCE_INTERVAL', 60),
        'max_time_seconds' => (int) env('REQUESTED_ACTIONS_WORKER_MAX_TIME', 3600),
        'max_consecutive_failures' => (int) env('REQUESTED_ACTIONS_WORKER_MAX_FAILURES', 12),
        'heartbeat_path' => env('REQUESTED_ACTIONS_WORKER_HEARTBEAT_PATH'),
        'health_max_age_seconds' => (int) env('REQUESTED_ACTIONS_WORKER_HEALTH_MAX_AGE', 30),
        'health_max_consecutive_failures' => (int) env('REQUESTED_ACTIONS_WORKER_HEALTH_MAX_FAILURES', 3),
    ],
];
