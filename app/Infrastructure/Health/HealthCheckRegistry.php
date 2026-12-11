<?php

declare(strict_types=1);

namespace App\Infrastructure\Health;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckDefinition;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Собирает проверки из config/health.php.
 *
 * Класс проверки получает options через конструктор: все проверки имеют
 * сигнатуру __construct(array $options = []), поэтому контейнер собирает
 * их одинаково.
 */
final class HealthCheckRegistry
{
    /**
     * @return array<string, HealthCheckDefinition>
     */
    public function all(): array
    {
        $definitions = [];

        foreach ((array) config('health.checks', []) as $key => $config) {
            if (! is_string($key) || ! is_array($config)) {
                continue;
            }

            if (($config['enabled'] ?? true) === false) {
                continue;
            }

            $class = $config['check'] ?? null;

            if (! is_string($class) || ! class_exists($class)) {
                Log::warning('Health check class not found', ['check' => $key, 'class' => $class]);

                continue;
            }

            try {
                $check = app()->makeWith($class, [
                    'options' => (array) ($config['options'] ?? []),
                ]);
            } catch (Throwable $e) {
                Log::warning('Health check cannot be instantiated', [
                    'check' => $key,
                    'class' => $class,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            if (! $check instanceof HealthCheck) {
                Log::warning('Health check does not implement HealthCheck', ['check' => $key, 'class' => $class]);

                continue;
            }

            $definitions[$key] = new HealthCheckDefinition(
                key: $key,
                component: (string) ($config['component'] ?? 'app'),
                check: $check,
                interval: max(0, (int) ($config['interval'] ?? 60)),
                failureThreshold: max(1, (int) ($config['failure_threshold'] ?? 1)),
                recoveryThreshold: max(1, (int) ($config['recovery_threshold'] ?? 1)),
                cooldown: max(0, (int) ($config['cooldown'] ?? 0)),
            );
        }

        return $definitions;
    }
}
