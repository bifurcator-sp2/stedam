<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;

final readonly class DiskSpaceCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        $path = (string) ($this->options['path'] ?? base_path());
        $warningPercent = (float) ($this->options['warning_percent'] ?? 10);
        $criticalPercent = (float) ($this->options['critical_percent'] ?? 5);

        $free = @disk_free_space($path);
        $total = @disk_total_space($path);

        if ($free === false || $total === false || $total <= 0) {
            return HealthCheckResult::warning('Не удалось определить свободное место', ['path' => $path]);
        }

        $freePercent = ($free / $total) * 100;
        $context = [
            'path' => $path,
            'free_bytes' => (int) $free,
            'total_bytes' => (int) $total,
            'free_percent' => round($freePercent, 2),
        ];

        if ($freePercent <= $criticalPercent) {
            return HealthCheckResult::critical(
                sprintf('Критически мало места: %.2f%% свободно', $freePercent),
                $context,
            );
        }

        if ($freePercent <= $warningPercent) {
            return HealthCheckResult::warning(
                sprintf('Мало места: %.2f%% свободно', $freePercent),
                $context,
            );
        }

        return HealthCheckResult::ok(sprintf('Свободно %.2f%%', $freePercent), $context);
    }
}
