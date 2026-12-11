<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\HealthCheckState;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Prometheus-совместимый /metrics.
 *
 * Grafana пока нет, но формат уже стабилен: scrape с
 * Authorization: Bearer <HEALTH_METRICS_TOKEN>. Пустой токен — endpoint
 * отключён (404), чтобы не светить состояние наружу.
 */
final class HealthMetricsController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $token = (string) config('health.metrics.token', '');

        if ($token === '') {
            abort(404);
        }

        $provided = $request->bearerToken() ?: $request->query('token');

        if (! is_string($provided) || ! hash_equals($token, $provided)) {
            abort(403);
        }

        $states = HealthCheckState::query()
            ->orderBy('component')
            ->orderBy('check_key')
            ->get();

        $lines = [
            '# HELP health_status Current health status (1 for the active status label)',
            '# TYPE health_status gauge',
        ];

        foreach ($states as $state) {
            $labels = $this->labels([
                'check' => (string) $state->check_key,
                'component' => (string) $state->component,
                'status' => $state->status->value,
            ]);

            $lines[] = "health_status{$labels} 1";
        }

        $lines[] = '# HELP health_status_code Numeric status: 0=unknown, 1=ok, 2=warning, 3=critical';
        $lines[] = '# TYPE health_status_code gauge';
        $lines[] = '# HELP health_last_check_timestamp_seconds Unix timestamp of the last check';
        $lines[] = '# TYPE health_last_check_timestamp_seconds gauge';
        $lines[] = '# HELP health_check_duration_seconds Duration of the last check';
        $lines[] = '# TYPE health_check_duration_seconds gauge';
        $lines[] = '# HELP health_consecutive_failures Consecutive non-ok results';
        $lines[] = '# TYPE health_consecutive_failures gauge';
        $lines[] = '# HELP health_consecutive_successes Consecutive ok results';
        $lines[] = '# TYPE health_consecutive_successes gauge';

        $queueMetrics = [];

        foreach ($states as $state) {
            $labels = $this->labels([
                'check' => (string) $state->check_key,
                'component' => (string) $state->component,
            ]);

            $lines[] = "health_status_code{$labels} {$state->status->code()}";
            $lines[] = "health_last_check_timestamp_seconds{$labels} ".($state->last_checked_at?->getTimestamp() ?? 0);
            $lines[] = "health_check_duration_seconds{$labels} ".round(((int) $state->last_duration_ms) / 1000, 6);
            $lines[] = "health_consecutive_failures{$labels} {$state->consecutive_failures}";
            $lines[] = "health_consecutive_successes{$labels} {$state->consecutive_successes}";

            $context = $state->context ?? [];

            if ($state->check_key === 'queue.size' && isset($context['size'], $context['queue'])) {
                $queueMetrics['queue_jobs'][(string) $context['queue']] = (int) $context['size'];
            }

            if ($state->check_key === 'queue.oldest_job' && isset($context['age_seconds'], $context['queue'])) {
                $queueMetrics['queue_oldest_job_age_seconds'][(string) $context['queue']] = (int) $context['age_seconds'];
            }
        }

        if (isset($queueMetrics['queue_jobs'])) {
            $lines[] = '# HELP queue_jobs Number of jobs waiting in a queue';
            $lines[] = '# TYPE queue_jobs gauge';

            foreach ($queueMetrics['queue_jobs'] as $queue => $value) {
                $lines[] = 'queue_jobs'.$this->labels(['queue' => $queue])." {$value}";
            }
        }

        if (isset($queueMetrics['queue_oldest_job_age_seconds'])) {
            $lines[] = '# HELP queue_oldest_job_age_seconds Age of the oldest waiting job';
            $lines[] = '# TYPE queue_oldest_job_age_seconds gauge';

            foreach ($queueMetrics['queue_oldest_job_age_seconds'] as $queue => $value) {
                $lines[] = 'queue_oldest_job_age_seconds'.$this->labels(['queue' => $queue])." {$value}";
            }
        }

        return response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
        ]);
    }

    /**
     * @param  array<string, string>  $labels
     */
    private function labels(array $labels): string
    {
        $parts = [];

        foreach ($labels as $name => $value) {
            $parts[] = $name.'="'.$this->escape($value).'"';
        }

        return '{'.implode(',', $parts).'}';
    }

    private function escape(string $value): string
    {
        return str_replace(
            ['\\', '"', "\n"],
            ['\\\\', '\\"', '\\n'],
            $value,
        );
    }
}
