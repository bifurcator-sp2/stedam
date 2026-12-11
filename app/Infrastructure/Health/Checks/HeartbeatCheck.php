<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;
use App\Infrastructure\Health\HeartbeatFile;

/**
 * Универсальная проверка файлового heartbeat'а воркера/крона.
 *
 * options:
 *   path                   — абсолютный путь к heartbeat-файлу (обязателен);
 *   max_age                — допустимый возраст, сек;
 *   fail_on_status         — считать status=failed/stopped/error критичным;
 *   max_consecutive_failures — порог consecutive_failures из состояния.
 */
final readonly class HeartbeatCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        $path = $this->options['path'] ?? null;

        if (! is_string($path) || $path === '') {
            return HealthCheckResult::critical('Не задан путь heartbeat-файла');
        }

        $maxAge = max(1, (int) ($this->options['max_age'] ?? 180));
        $failOnStatus = (bool) ($this->options['fail_on_status'] ?? true);
        $maxConsecutiveFailures = isset($this->options['max_consecutive_failures'])
            ? max(1, (int) $this->options['max_consecutive_failures'])
            : null;

        $heartbeat = new HeartbeatFile($path);
        $state = $heartbeat->read();
        $labels = ['heartbeat' => basename($path)];

        if ($state === null) {
            // Для только что добавленной проверки/ещё не запускавшегося крона
            // это warning, а не critical: иначе первый деплой спамит алертами.
            // После первого heartbeat исчезновение файла станет critical по
            // возрасту (см. ниже).
            $missingStatus = (string) ($this->options['missing_status'] ?? 'warning');

            return match ($missingStatus) {
                'critical' => HealthCheckResult::critical('Heartbeat не найден или повреждён', ['path' => $path], $labels),
                'ok' => HealthCheckResult::ok('Heartbeat ещё не создан (проверка пропущена)', ['path' => $path], $labels),
                default => HealthCheckResult::warning('Heartbeat не найден или повреждён', ['path' => $path], $labels),
            };
        }

        $age = $heartbeat->ageSeconds($state);

        if ($age === null) {
            return HealthCheckResult::critical('В heartbeat нет корректного updated_at', [
                'path' => $path,
            ], $labels);
        }

        $context = [
            'path' => $path,
            'age_seconds' => $age,
            'max_age_seconds' => $maxAge,
            'status' => $state['status'] ?? null,
            'pid' => $state['pid'] ?? null,
            'host' => $state['host'] ?? null,
            'last_error' => $state['last_error'] ?? $state['message'] ?? null,
        ];

        if ($age > $maxAge) {
            return HealthCheckResult::critical(
                "Heartbeat устарел: {$age}s > {$maxAge}s",
                $context,
                $labels,
            );
        }

        $status = (string) ($state['status'] ?? 'ok');

        if ($failOnStatus && in_array($status, ['failed', 'stopped', 'error'], true)) {
            return HealthCheckResult::critical(
                "Heartbeat сообщает status={$status}",
                $context,
                $labels,
            );
        }

        $failures = (int) ($state['consecutive_failures'] ?? 0);

        if ($maxConsecutiveFailures !== null && $failures >= $maxConsecutiveFailures) {
            return HealthCheckResult::critical(
                "Подряд ошибок: {$failures} (порог {$maxConsecutiveFailures})",
                $context,
                $labels,
            );
        }

        return HealthCheckResult::ok("Heartbeat {$age}s назад (status={$status})", $context, $labels);
    }
}
