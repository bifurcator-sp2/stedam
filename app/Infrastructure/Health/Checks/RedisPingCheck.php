<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;
use Illuminate\Support\Facades\Redis;
use Throwable;

final readonly class RedisPingCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        $startedAt = hrtime(true);

        try {
            $pong = Redis::connection()->ping();
        } catch (Throwable $e) {
            return HealthCheckResult::critical(
                "Redis недоступен: {$e->getMessage()}",
                ['exception' => $e::class],
            );
        }

        $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
        $healthy = $pong === true || $pong === '+PONG' || $pong === 'PONG';

        $context = [
            'connection' => config('database.redis.default.connection', 'default'),
            'duration_ms' => $durationMs,
        ];

        return $healthy
            ? HealthCheckResult::ok("PONG за {$durationMs} ms", $context)
            : HealthCheckResult::critical('Redis ответил неожиданно: '.json_encode($pong), $context);
    }
}
