<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

final readonly class CacheRoundtripCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        $key = 'health:cache:'.Str::uuid()->toString();
        $value = 'ok';
        $startedAt = hrtime(true);

        try {
            Cache::put($key, $value, 30);
            $actual = Cache::get($key);
        } catch (Throwable $e) {
            return HealthCheckResult::critical(
                "Cache недоступен: {$e->getMessage()}",
                ['exception' => $e::class],
            );
        } finally {
            try {
                Cache::forget($key);
            } catch (Throwable) {
                // не мешаем основной проверке
            }
        }

        $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        return $actual === $value
            ? HealthCheckResult::ok("Cache roundtrip за {$durationMs} ms", ['duration_ms' => $durationMs])
            : HealthCheckResult::critical('Cache вернул не то значение', ['actual' => $actual]);
    }
}
