<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class DatabaseConnectionCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        $startedAt = hrtime(true);

        try {
            DB::select('select 1');
        } catch (Throwable $e) {
            return HealthCheckResult::critical(
                "БД недоступна: {$e->getMessage()}",
                ['exception' => $e::class],
            );
        }

        $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        return HealthCheckResult::ok("SELECT 1 за {$durationMs} ms", [
            'connection' => DB::getDefaultConnection(),
            'duration_ms' => $durationMs,
        ]);
    }
}
