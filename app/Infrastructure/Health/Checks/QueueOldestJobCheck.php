<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;
use Illuminate\Support\Facades\Redis;
use Throwable;

final readonly class QueueOldestJobCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        $connection = (string) ($this->options['connection'] ?? config('queue.default'));
        $driver = config("queue.connections.{$connection}.driver");

        if ($driver !== 'redis') {
            return HealthCheckResult::ok('Возраст старейшей задачи проверяется только для redis-очереди', [
                'connection' => $connection,
                'driver' => $driver,
            ]);
        }

        $queue = (string) ($this->options['queue'] ?? config("queue.connections.{$connection}.queue", 'default'));
        $redisConnection = (string) config("queue.connections.{$connection}.connection", 'default');
        $warningSeconds = (int) ($this->options['warning_seconds'] ?? 300);
        $criticalSeconds = (int) ($this->options['critical_seconds'] ?? 900);

        try {
            $payload = Redis::connection($redisConnection)->lindex('queues:'.$queue, -1);
        } catch (Throwable $e) {
            return HealthCheckResult::critical(
                "Не удалось прочитать очередь: {$e->getMessage()}",
                ['connection' => $connection, 'queue' => $queue, 'exception' => $e::class],
            );
        }

        if ($payload === null || $payload === false || $payload === '') {
            return HealthCheckResult::ok("Очередь {$queue} пуста", [
                'connection' => $connection,
                'queue' => $queue,
                'age_seconds' => 0,
            ]);
        }

        $decoded = json_decode((string) $payload, true);
        $createdAt = is_array($decoded) ? ($decoded['createdAt'] ?? $decoded['pushedAt'] ?? null) : null;

        if (! is_numeric($createdAt)) {
            return HealthCheckResult::warning('Не удалось определить возраст старейшей задачи', [
                'connection' => $connection,
                'queue' => $queue,
            ]);
        }

        $age = max(0, now()->getTimestamp() - (int) $createdAt);
        $context = [
            'connection' => $connection,
            'queue' => $queue,
            'age_seconds' => $age,
            'warning_seconds' => $warningSeconds,
            'critical_seconds' => $criticalSeconds,
        ];
        $labels = ['queue' => $queue];

        if ($age >= $criticalSeconds) {
            return HealthCheckResult::critical("Старейшая задача в {$queue} ждёт {$age} с", $context, $labels);
        }

        if ($age >= $warningSeconds) {
            return HealthCheckResult::warning("Старейшая задача в {$queue} ждёт {$age} с", $context, $labels);
        }

        return HealthCheckResult::ok("Старейшая задача в {$queue} ждёт {$age} с", $context, $labels);
    }
}
