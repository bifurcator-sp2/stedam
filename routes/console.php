<?php

use App\Jobs\Health\QueueWorkerHeartbeatJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Удаление temp-файлов старше 24 часов — раз в сутки в 04:00
Schedule::command('files:clean-temp --hours=24')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Прунинг сирот — раз в сутки в 03:00
Schedule::command('files:prune --model=blocks')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Создание недостающих оценок для завершённых прохождений — раз в минуту.
// Без runInBackground(): фоновый процесс при рестарте контейнера может быть
// убит до вызова schedule:finish, и withoutOverlapping-мьютекс останется в
// Redis на 24 часа — команда перестанет запускаться, heartbeat устареет.
Schedule::command('learn:make-grades')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Ежедневное планирование learns: раз в 2 часа. Команда отбирает домены,
// у которых локальный день уже наступил, а scheduled_date отстаёт, и ставит
// PlanDomainDayJob по каждому такому домену (docs/scheduler.md §2.5.4).
Schedule::command('learn-domains:plan-day')
    ->everyTwoHours()
    ->withoutOverlapping()
    ->onOneServer();

// Инкрементальный пересчёт пересечений после изменений доменов и планов.
// Сканирует updated_at доменов/plane_schedules, находит учеников по активным
// записям и преподавателей по teacher_id, ставит задачи анализа в очередь
// (docs/scheduler.md §2.5.5).
Schedule::command('schedule:scan-conflicts')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Системная архивация устаревших прохождений — раз в сутки в 05:00.
// Критерии — в config/learn.php (переопределяются через .env).
Schedule::command('learn:archive')
    ->dailyAt('05:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// RequestedActions: messaging — рассылка запросов приёмщикам (created → pending).
/*Schedule::command('requested-actions:messaging')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();*/

// RequestedActions: handle-approved — физическое выполнение approved.
/*Schedule::command('requested-actions:handle-approved')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();*/

// RequestedActions: retention активной ветки — раз в час (п.20).
Schedule::command('requested-actions:retain')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// RequestedActions: prune завершённой ветки — раз в сутки в 02:30.
Schedule::command('requested-actions:prune-complete')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Логический бэкап PostgreSQL (pg_dump -Fc) — раз в сутки в 01:30.
// Куда и сколько хранить — config/database.php → backup (BACKUP_* в .env).
Schedule::command('db:backup --verify')
    ->dailyAt('01:30')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// RequestedActions: stale-recovery зависших approved — раз в сутки в 02:00.
Schedule::command('requested-actions:stale-recovery')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// ---------------------------------------------------------------------------
// Health checks: история, алерты админам, heartbeat'ы.
// ---------------------------------------------------------------------------
// Без withoutOverlapping/onOneServer: они используют Cache (Redis), а
// health:check должен запускаться и при недоступном Redis. Защита от
// наложения — файловый flock внутри команды.
Schedule::command('health:check')
    ->everyMinute()
    ->runInBackground();

// Сначала сворачиваем завершённый день в health_checks_daily, затем
// чистим сырьё. health:prune сам доагрегирует пропущенные дни, но штатный
// порядок всё равно aggregate → prune.
Schedule::command('health:aggregate-daily')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

Schedule::command('health:prune')
    ->dailyAt('04:30')
    ->withoutOverlapping()
    ->onOneServer();

// Суточные агрегаты живут год; чистим раз в месяц.
Schedule::command('health:prune-daily')
    ->monthlyOn(1, '05:00')
    ->withoutOverlapping()
    ->onOneServer();

// Scheduler жив, даже если отдельные проверки падают. Без cache-локов:
// heartbeat должен писаться и при недоступном Redis.
Schedule::command('health:heartbeat scheduler')
    ->everyMinute();

// Доказательство, что queue-worker разбирает очередь: job пишет heartbeat.
Schedule::call(static fn () => QueueWorkerHeartbeatJob::dispatch())
    ->name('health:queue-worker-heartbeat')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Импорт курсов из файлов: раз в сутки удаляем папки старше 7 дней
// (docs/courses-extarctor.md). Запускается после очистки temp и health.
Schedule::command('courses-imports:cleanup')
    ->dailyAt('04:45')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();
