<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;
use Illuminate\Support\Facades\Queue;
use Throwable;

final readonly class QueueSizeCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        $connection = (string) ($this->options['connection'] ?? config('queue.default'));
        $queue = (string) ($this->options['queue'] ?? config("queue.connections.{$connection}.queue", 'default'));
        $warning = (int) ($this->options['warning'] ?? 100);
        $critical = (int) ($this->options['critical'] ?? 1000);

        try {
            $size = Queue::connection($connection)->size($queue);
        } catch (Throwable $e) {
            return HealthCheckResult::critical(
                "Не удалось получить размер очереди: {$e->getMessage()}",
                ['connection' => $connection, 'queue' => $queue, 'exception' => $e::class],
            );
        }

        $context = [
            'connection' => $connection,
            'queue' => $queue,
            'size' => $size,
            'warning' => $warning,
            'critical' => $critical,
        ];
        $labels = ['queue' => $queue];

        if ($size >= $critical) {
            return HealthCheckResult::critical("Очередь {$queue}: {$size} задач (порог {$critical})", $context, $labels);
        }

        if ($size >= $warning) {
            return HealthCheckResult::warning("Очередь {$queue}: {$size} задач (порог {$warning})", $context, $labels);
        }

        return HealthCheckResult::ok("Очередь {$queue}: {$size} задач", $context, $labels);
    }
}
