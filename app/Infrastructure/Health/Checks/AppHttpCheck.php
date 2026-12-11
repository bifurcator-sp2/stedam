<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * HTTP-проверка самого приложения через /up.
 *
 * В scheduler-контейнере нет своего веб-сервера, поэтому по умолчанию идём
 * на соседний сервис: local — laravel.test, prod — app. Явно задаётся
 * HEALTH_APP_URL (например, https://stedam.ru/up для внешней проверки).
 */
final readonly class AppHttpCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        $url = $this->options['url'] ?? null;

        if (! is_string($url) || $url === '') {
            $url = app()->environment('local')
                ? 'http://laravel.test/up'
                : 'http://app/up';
        }

        $timeout = max(1, (int) ($this->options['timeout'] ?? 5));
        $startedAt = hrtime(true);

        try {
            $response = Http::timeout($timeout)
                ->connectTimeout($timeout)
                ->get($url);
        } catch (Throwable $e) {
            return HealthCheckResult::critical(
                "HTTP-проверка не удалась: {$e->getMessage()}",
                ['url' => $url, 'exception' => $e::class],
                ['url' => $url],
            );
        }

        $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
        $context = [
            'url' => $url,
            'http_status' => $response->status(),
            'duration_ms' => $durationMs,
        ];
        $labels = ['url' => $url];

        if ($response->successful()) {
            return HealthCheckResult::ok("HTTP {$response->status()} за {$durationMs} ms", $context, $labels);
        }

        return HealthCheckResult::critical("HTTP {$response->status()} за {$durationMs} ms", $context, $labels);
    }
}
