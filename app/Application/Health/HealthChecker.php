<?php

declare(strict_types=1);

namespace App\Application\Health;

use App\Domain\Health\Enums\HealthStatus;
use App\Domain\Health\HealthCheckDefinition;
use App\Domain\Health\HealthCheckResult;
use App\Events\HealthStatusChanged;
use App\Infrastructure\Health\HealthCheckRegistry;
use App\Models\HealthCheck;
use App\Models\HealthCheckState;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Прогоняет due-проверки, пишет КАЖДЫЙ результат в health_checks,
 * обновляет health_check_states и эмитит HealthStatusChanged только при
 * смене эффективного статуса.
 */
final readonly class HealthChecker
{
    public function __construct(private HealthCheckRegistry $registry) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function run(bool $force = false): array
    {
        /** @var array<string, HealthCheckState> $states */
        $states = HealthCheckState::query()->get()->keyBy('check_key')->all();
        $results = [];

        foreach ($this->registry->all() as $definition) {
            $state = $states[$definition->key] ?? null;

            if (! $force && ! $this->isDue($definition, $state)) {
                continue;
            }

            $results[] = $this->runOne($definition, $state);
        }

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    private function runOne(HealthCheckDefinition $definition, ?HealthCheckState $state): array
    {
        $startedAt = hrtime(true);

        try {
            $result = $definition->check->run();
        } catch (Throwable $e) {
            $result = HealthCheckResult::critical(
                "Проверка упала: {$e->getMessage()}",
                ['exception' => $e::class],
            );
        }

        $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        $previousStatus = $state?->status ?? HealthStatus::Unknown;
        $effectiveStatus = $this->effectiveStatus($definition, $state, $result->status);
        $isChange = $state === null || $previousStatus !== $effectiveStatus;

        $consecutiveFailures = $result->status === HealthStatus::Ok
            ? 0
            : (int) ($state?->consecutive_failures ?? 0) + 1;
        $consecutiveSuccesses = $result->status === HealthStatus::Ok
            ? (int) ($state?->consecutive_successes ?? 0) + 1
            : 0;

        $checkedAt = now();
        $event = $isChange
            ? new HealthStatusChanged(
                checkKey: $definition->key,
                component: $definition->component,
                from: $previousStatus,
                to: $effectiveStatus,
                message: $result->message,
                context: $result->context,
                occurredAt: $checkedAt->toImmutable(),
            )
            : null;

        DB::transaction(function () use (
            $definition,
            $state,
            $result,
            $durationMs,
            $previousStatus,
            $effectiveStatus,
            $isChange,
            $consecutiveFailures,
            $consecutiveSuccesses,
            $checkedAt,
            $event,
        ): void {
            HealthCheck::query()->create([
                'check_key' => $definition->key,
                'component' => $definition->component,
                'status' => $effectiveStatus->value,
                'status_code' => $effectiveStatus->code(),
                'previous_status' => $previousStatus->value,
                'previous_status_code' => $previousStatus->code(),
                'is_change' => $isChange,
                'message' => $result->message,
                'context' => $result->context,
                'labels' => $result->labels,
                'duration_ms' => $durationMs,
                'checked_at' => $checkedAt,
                'created_at' => $checkedAt,
            ]);

            HealthCheckState::query()->updateOrCreate(
                ['check_key' => $definition->key],
                [
                    'component' => $definition->component,
                    'status' => $effectiveStatus->value,
                    'status_code' => $effectiveStatus->code(),
                    'previous_status' => $previousStatus->value,
                    'changed_at' => $isChange ? $checkedAt : $state?->changed_at,
                    'last_checked_at' => $checkedAt,
                    'consecutive_failures' => $consecutiveFailures,
                    'consecutive_successes' => $consecutiveSuccesses,
                    'last_duration_ms' => $durationMs,
                    'message' => $result->message,
                    'context' => $result->context,
                    'labels' => $result->labels,
                ],
            );

            if ($event !== null) {
                // Событие — после коммита, чтобы слушатели не увидели
                // состояние, которого ещё нет в БД.
                DB::afterCommit(static fn () => event($event));
            }
        });

        return [
            'key' => $definition->key,
            'component' => $definition->component,
            'status' => $effectiveStatus->value,
            'status_code' => $effectiveStatus->code(),
            'previous_status' => $previousStatus->value,
            'is_change' => $isChange,
            'message' => $result->message,
            'duration_ms' => $durationMs,
        ];
    }

    private function isDue(HealthCheckDefinition $definition, ?HealthCheckState $state): bool
    {
        if ($state === null) {
            return true;
        }

        return $state->last_checked_at->copy()->addSeconds($definition->interval)->lte(now());
    }

    private function effectiveStatus(
        HealthCheckDefinition $definition,
        ?HealthCheckState $state,
        HealthStatus $rawStatus,
    ): HealthStatus {
        if ($state === null) {
            return $rawStatus;
        }

        if ($rawStatus === HealthStatus::Ok) {
            return $state->consecutive_successes + 1 >= $definition->recoveryThreshold
                ? HealthStatus::Ok
                : $state->status;
        }

        return $state->consecutive_failures + 1 >= $definition->failureThreshold
            ? $rawStatus
            : $state->status;
    }
}
