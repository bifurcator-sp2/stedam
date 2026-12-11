<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Infrastructure\RequestedActions\WorkerHeartbeat;
use Illuminate\Console\Command;

/**
 * Healthcheck воркера RequestedActions (2.12).
 *
 * Рассчитан на использование как Docker healthcheck:
 *
 *     test: ["CMD", "php", "artisan", "requested-actions:health"]
 *
 * Проверяет не «контейнер запущен», а «воркер действительно работает»:
 *
 *   1. файл heartbeat существует и читается — иначе воркер не стартовал
 *      или упал до первой записи;
 *   2. `updated_at` свежий — цикл не завис (порог
 *      `requested_actions.worker.health_max_age_seconds`, по умолчанию 30 с
 *      при цикле 5 с);
 *   3. подряд ошибок меньше порога
 *      (`health_max_consecutive_failures`) — процесс крутится, но не падает
 *      каждый цикл (БД/redis недоступны, битая миграция и т.п.).
 *
 * Код выхода 0 — healthy, 1 — unhealthy. Проверка намеренно не ходит в БД:
 * healthcheck должен падать из-за воркера, а не из-за общей недоступности
 * инфраструктуры (для этого есть healthcheck'и pgsql/redis).
 */
final class RequestedActionsHealthCommand extends Command
{
    protected $signature = 'requested-actions:health
                            {--json : Вывести состояние в JSON (для мониторинга)}';

    protected $description = 'Проверяет heartbeat воркера requested-actions:work';

    public function handle(): int
    {
        $heartbeat = WorkerHeartbeat::fromConfig();
        $state = $heartbeat->read();

        $maxAge = max(1, (int) config('requested_actions.worker.health_max_age_seconds', 30));
        $maxFailures = max(1, (int) config('requested_actions.worker.health_max_consecutive_failures', 3));

        $age = $state === null ? null : $heartbeat->ageSeconds($state);
        $failures = $state === null ? 0 : (int) ($state['consecutive_failures'] ?? 0);

        [$healthy, $message] = $this->evaluate($state, $age, $maxAge, $failures, $maxFailures);

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode([
                'healthy' => $healthy,
                'message' => $message,
                'heartbeat_path' => $heartbeat->path(),
                'age_seconds' => $age,
                'max_age_seconds' => $maxAge,
                'consecutive_failures' => $failures,
                'max_consecutive_failures' => $maxFailures,
                'cycle' => $state['cycle'] ?? null,
                'phase' => $state['phase'] ?? null,
                'pid' => $state['pid'] ?? null,
                'last_error' => $state['last_error'] ?? null,
                'updated_at' => $state['updated_at'] ?? null,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } elseif ($healthy) {
            $this->info($message);
        } else {
            $this->error($message);
        }

        return $healthy ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>|null  $state
     * @return array{0: bool, 1: string}
     */
    private function evaluate(?array $state, ?int $age, int $maxAge, int $failures, int $maxFailures): array
    {
        if ($state === null) {
            return [false, 'unhealthy: heartbeat не найден или повреждён — воркер не запускался'];
        }

        if ($age === null) {
            return [false, 'unhealthy: в heartbeat нет корректного updated_at'];
        }

        if ($age > $maxAge) {
            return [false, sprintf(
                'unhealthy: heartbeat устарел (%ds > %ds) — цикл воркера не выполняется',
                $age,
                $maxAge,
            )];
        }

        if ($failures >= $maxFailures) {
            return [false, sprintf(
                'unhealthy: %d ошибок подряд (порог %d). Последняя: %s',
                $failures,
                $maxFailures,
                (string) ($state['last_error'] ?? 'неизвестно'),
            )];
        }

        return [true, sprintf(
            'ok: heartbeat %ds назад, цикл %d, pid %s',
            $age,
            (int) ($state['cycle'] ?? 0),
            (string) ($state['pid'] ?? '?'),
        )];
    }
}
