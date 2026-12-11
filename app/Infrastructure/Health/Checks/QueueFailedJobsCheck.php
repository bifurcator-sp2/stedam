<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class QueueFailedJobsCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        $warning = (int) ($this->options['warning'] ?? 5);
        $critical = (int) ($this->options['critical'] ?? 50);

        try {
            $count = DB::table('failed_jobs')
                ->where('failed_at', '>=', now()->subDay())
                ->count();
        } catch (Throwable $e) {
            return HealthCheckResult::warning(
                "Не удалось прочитать failed_jobs: {$e->getMessage()}",
                ['exception' => $e::class],
            );
        }

        $context = [
            'failed_24h' => $count,
            'warning' => $warning,
            'critical' => $critical,
        ];

        if ($count >= $critical) {
            return HealthCheckResult::critical("Failed jobs за 24ч: {$count} (порог {$critical})", $context);
        }

        if ($count >= $warning) {
            return HealthCheckResult::warning("Failed jobs за 24ч: {$count} (порог {$warning})", $context);
        }

        return HealthCheckResult::ok("Failed jobs за 24ч: {$count}", $context);
    }
}
