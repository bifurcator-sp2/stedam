<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\RequestedActions\Actions\DropOrphanLeavesAction;
use App\Application\RequestedActions\Actions\HandleApprovedAction;
use App\Application\RequestedActions\Actions\PruneCompleteLeavesAction;
use App\Application\RequestedActions\Actions\RecoverStaleApprovedAction;
use App\Application\RequestedActions\Actions\RetainActiveLeavesAction;
use App\Application\RequestedActions\Actions\SendRequestNotificationsAction;
use App\Application\RequestedActions\Ports\RequestedActionRepositoryInterface;
use App\Infrastructure\RequestedActions\WorkerHeartbeat;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Долгоживущий воркер RequestedActions: горячий путь + обслуживание (2.12).
 *
 * Заменяет shell-цикл `while true; php artisan ...; done`, у которого PID 1 —
 * это `/bin/sh`. С ним любая ошибка artisan оставалась внутри итерации:
 * контейнер навсегда оставался `Up`, `restart: unless-stopped` не срабатывал,
 * healthcheck было не к чему привязать. Здесь процессом-«единицей» является
 * сам PHP: цикл живёт внутри команды, а наружу торчат только наблюдаемые
 * сигналы:
 *
 *   — `SIGTERM`/`SIGINT` → `stopRequested`: цикл доходит до конца, после чего
 *     процесс завершается штатно (Docker не рвёт транзакцию посреди батча);
 *   — подряд `max_consecutive_failures` неудачных циклов → выход с кодом 1,
 *     чтобы `restart: unless-stopped` перезапустил контейнер;
 *   — `--max-time` (по умолчанию 3600 с) → штатный выход для планового
 *     перезапуска: сбрасывает возможные утечки памяти и протухшие коннекты;
 *   — каждый цикл пишет {@see WorkerHeartbeat}, по нему `requested-actions:health`
 *     отличает «жив» от «крутится, но падает» и «завис».
 *
 * Состав цикла:
 *   быстрый (каждые `--sleep` секунд): `messaging` (created → pending) и
 *   `handle-approved` (approved → done/error);
 *   обслуживание (каждые `--maintenance-interval` секунд): retention активной
 *   ветки, prune завершённой, stale-recovery approved и добивание сирот.
 *
 * Команда рассчитана на ОДИН экземпляр: батчи `messaging` берутся без
 * удержания блокировки на время обработки, поэтому два параллельных процесса
 * могут разослать одно уведомление дважды. `handle-approved` от гонки
 * защищён переходом статуса, но для горячего пути это не отменяет правила
 * «один воркер».
 */
final class RequestedActionsWorkCommand extends Command
{
    protected $signature = 'requested-actions:work
                            {--sleep= : Пауза между быстрыми циклами, сек (по умолчанию из конфига)}
                            {--maintenance-interval= : Интервал retention/stale, сек (по умолчанию из конфига)}
                            {--max-time= : Время жизни процесса, сек; 0 — без ограничения (по умолчанию из конфига)}
                            {--once : Один быстрый цикл и выход (тесты/ручной прогон)}';

    protected $description = 'Долгоживущий воркер RequestedActions: уведомления, handle-approved, retention';

    /** Запрошен ли останов по сигналу. */
    private bool $stopRequested = false;

    private int $cycle = 0;

    private int $consecutiveFailures = 0;

    private ?string $lastError = null;

    private ?string $lastErrorAt = null;

    private int $sleepSeconds = 5;

    private int $maintenanceInterval = 60;

    private int $maxConsecutiveFailures = 12;

    private int $batchSize = 100;

    private int $nextMaintenanceAt = 0;

    private Carbon $startedAt;

    private WorkerHeartbeat $heartbeat;

    public function handle(
        SendRequestNotificationsAction $messaging,
        HandleApprovedAction $handleApproved,
        RequestedActionRepositoryInterface $repository,
        RetainActiveLeavesAction $retain,
        PruneCompleteLeavesAction $prune,
        DropOrphanLeavesAction $orphans,
        RecoverStaleApprovedAction $recovery,
    ): int {
        $this->sleepSeconds = max(1, (int) ($this->option('sleep') ?? config('requested_actions.worker.sleep_seconds', 5)));
        $this->maintenanceInterval = max(1, (int) ($this->option('maintenance-interval') ?? config('requested_actions.worker.maintenance_interval_seconds', 60)));
        $this->maxConsecutiveFailures = max(1, (int) config('requested_actions.worker.max_consecutive_failures', 12));
        $this->batchSize = max(1, (int) config('requested_actions.workers.batch_size', 100));

        $maxTime = max(0, (int) ($this->option('max-time') ?? config('requested_actions.worker.max_time_seconds', 3600)));
        $once = (bool) $this->option('once');

        $this->heartbeat = WorkerHeartbeat::fromConfig();
        $this->startedAt = now();

        $this->registerSignalHandlers();

        $this->heartbeat->write($this->heartbeatState('starting'));

        $this->info(sprintf(
            'RequestedActions worker started: pid=%d, sleep=%ds, maintenance=%ds, max-time=%s.',
            getmypid() ?: 0,
            $this->sleepSeconds,
            $this->maintenanceInterval,
            $maxTime > 0 ? "{$maxTime}s" : 'off',
        ));

        $startedAt = time();

        while (! $this->stopRequested) {
            if ($maxTime > 0 && (time() - $startedAt) >= $maxTime) {
                $this->info("max-time {$maxTime}s reached — exiting for scheduled restart.");

                break;
            }

            $this->cycle++;
            $this->heartbeat->write($this->heartbeatState('running'));

            $ok = $this->runCycle(
                $messaging,
                $handleApproved,
                $repository,
                $retain,
                $prune,
                $orphans,
                $recovery,
                $once,
            );

            if ($ok) {
                $this->consecutiveFailures = 0;
                $this->lastError = null;
                $this->lastErrorAt = null;
            } else {
                $this->consecutiveFailures++;
            }

            $this->heartbeat->write($this->heartbeatState($ok ? 'idle' : 'failing'));

            if ($this->consecutiveFailures >= $this->maxConsecutiveFailures) {
                $this->error(sprintf(
                    'Подряд неудачных циклов: %d — выходим для перезапуска контейнера. Последняя ошибка: %s',
                    $this->consecutiveFailures,
                    $this->lastError ?? 'неизвестно',
                ));

                $this->heartbeat->write($this->heartbeatState('failed'));

                return self::FAILURE;
            }

            if ($once) {
                break;
            }

            $this->sleepInterruptibly($this->sleepSeconds);
        }

        $this->heartbeat->write($this->heartbeatState('stopped'));
        $this->info('RequestedActions worker stopped.');

        return self::SUCCESS;
    }

    /**
     * Один проход: горячий путь всегда, обслуживание — по расписанию
     * (и только не в `--once`, чтобы ручной прогон не запускал DDL).
     *
     * @return bool true — все шаги прошли без ошибок
     */
    private function runCycle(
        SendRequestNotificationsAction $messaging,
        HandleApprovedAction $handleApproved,
        RequestedActionRepositoryInterface $repository,
        RetainActiveLeavesAction $retain,
        PruneCompleteLeavesAction $prune,
        DropOrphanLeavesAction $orphans,
        RecoverStaleApprovedAction $recovery,
        bool $once,
    ): bool {
        $ok = true;

        if (! $this->attempt('messaging', function () use ($messaging): void {
            $processed = $messaging->execute($this->batchSize);

            if ($processed > 0) {
                $this->info("[messaging] обработано запросов: {$processed}");
            }
        })) {
            $ok = false;
        }

        if (! $this->attempt('handle-approved', function () use ($handleApproved, $repository): void {
            $this->processApproved($handleApproved, $repository);
        })) {
            $ok = false;
        }

        if ($once || time() < $this->nextMaintenanceAt) {
            return $ok;
        }

        $this->nextMaintenanceAt = time() + $this->maintenanceInterval;

        if (! $this->attempt('retain', function () use ($retain, $orphans): void {
            $orphans->execute();
            $dropped = $retain->execute();

            if ($dropped !== []) {
                $this->info(sprintf('[retain] удалено листьев: %d', count($dropped)));
            }
        })) {
            $ok = false;
        }

        if (! $this->attempt('prune-complete', function () use ($prune, $orphans): void {
            $orphans->execute();
            $dropped = $prune->execute();

            if ($dropped !== []) {
                $this->info(sprintf('[prune-complete] удалено листьев: %d', count($dropped)));
            }
        })) {
            $ok = false;
        }

        if (! $this->attempt('stale-recovery', function () use ($recovery): void {
            $stats = $recovery->execute($this->batchSize);

            if ($stats['T1'] > 0 || $stats['T2'] > 0) {
                $this->warn(sprintf(
                    '[stale-recovery] T1 (не начинались): %d, T2 (retry исчерпан): %d',
                    $stats['T1'],
                    $stats['T2'],
                ));
            }
        })) {
            $ok = false;
        }

        if (! $this->attempt('drop-orphans', function () use ($orphans): void {
            $dropped = $orphans->execute();

            if ($dropped !== []) {
                $this->info(sprintf('[orphans] удалено сирот: %d', count($dropped)));
            }
        })) {
            $ok = false;
        }

        return $ok;
    }

    /**
     * Физическое выполнение approved-агрегатов (2.12).
     *
     * Бизнес-ошибка одного агрегата — не сбой воркера: `HandleApprovedAction`
     * фиксирует её в error/attempt, поэтому в счётчик неудачных циклов она не
     * идёт. Сюда попадают только неожидаемые ошибки (БД, кодировка, OOM).
     */
    private function processApproved(
        HandleApprovedAction $handleApproved,
        RequestedActionRepositoryInterface $repository,
    ): void {
        $batch = $repository->nextApprovedBatch($this->batchSize);

        if ($batch === []) {
            return;
        }

        $done = 0;
        $failed = 0;

        foreach ($batch as $action) {
            $id = $action->id()?->value;

            if ($id === null) {
                continue;
            }

            try {
                if ($handleApproved->execute($id)) {
                    $done++;
                }
            } catch (Throwable $e) {
                $failed++;
                $this->warn("[handle-approved] агрегат {$id}: {$e->getMessage()}");
                Log::warning('RequestedActions handle-approved: ошибка агрегата', [
                    'requested_action_id' => $id,
                    'exception' => $e,
                ]);
            }
        }

        if ($done > 0 || $failed > 0) {
            $this->info(sprintf('[handle-approved] выполнено: %d, ошибок: %d', $done, $failed));
        }
    }

    /**
     * Выполнить шаг цикла, не давая одной ошибке остановить остальные.
     *
     * @param  callable():void  $callback
     */
    private function attempt(string $step, callable $callback): bool
    {
        try {
            $callback();

            return true;
        } catch (Throwable $e) {
            $this->lastError = "{$step}: {$e->getMessage()}";
            $this->lastErrorAt = now()->toIso8601String();

            $this->error("[{$step}] {$e->getMessage()}");

            Log::error('RequestedActions worker: шаг завершился ошибкой', [
                'step' => $step,
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * Останов по SIGTERM/SIGINT: цикл доигрывается, процесс выходит штатно.
     * Повторный сигнал — принудительный выход (как у queue:work).
     */
    private function registerSignalHandlers(): void
    {
        if (! function_exists('pcntl_signal') || ! defined('SIGTERM')) {
            $this->warn('pcntl недоступен — graceful shutdown по SIGTERM отключён.');

            return;
        }

        $this->trap([SIGTERM, SIGINT], function (int $signal): void {
            if ($this->stopRequested) {
                $this->warn('Повторный сигнал — принудительный выход.');

                exit(130);
            }

            $this->stopRequested = true;
            $this->warn("Получен сигнал {$signal}: завершаю текущий цикл и выхожу.");
        });
    }

    /**
     * Пауза, прерываемая сигналом: ждём кусками, а не одним sleep().
     */
    private function sleepInterruptibly(int $seconds): void
    {
        $deadline = microtime(true) + $seconds;

        while (! $this->stopRequested && microtime(true) < $deadline) {
            usleep(250_000);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function heartbeatState(string $phase): array
    {
        return [
            'pid' => getmypid() ?: 0,
            'phase' => $phase,
            'cycle' => $this->cycle,
            'started_at' => $this->startedAt->toIso8601String(),
            'consecutive_failures' => $this->consecutiveFailures,
            'last_error' => $this->lastError,
            'last_error_at' => $this->lastErrorAt,
        ];
    }
}
