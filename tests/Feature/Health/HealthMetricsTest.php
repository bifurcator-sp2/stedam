<?php

declare(strict_types=1);

use App\Models\HealthCheckState;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('returns 404 when the metrics token is not configured', function (): void {
    config(['health.metrics.token' => '']);

    $this->get('/metrics')->assertNotFound();
});

it('rejects requests without the metrics token', function (): void {
    config(['health.metrics.token' => 'secret']);

    $this->get('/metrics')->assertForbidden();
});

it('exposes prometheus metrics with the bearer token', function (): void {
    config(['health.metrics.token' => 'secret']);

    HealthCheckState::query()->create([
        'check_key' => 'db.connection',
        'component' => 'database',
        'status' => 'ok',
        'status_code' => 1,
        'last_checked_at' => now(),
        'consecutive_failures' => 0,
        'consecutive_successes' => 2,
        'last_duration_ms' => 12,
        'message' => 'SELECT 1',
        'context' => ['duration_ms' => 12],
        'labels' => [],
    ]);

    $response = $this->withHeader('Authorization', 'Bearer secret')->get('/metrics');

    $response->assertOk();
    $response->assertHeader('Content-Type', 'text/plain; version=0.0.4; charset=utf-8');
    $response->assertSee('health_status{check="db.connection",component="database",status="ok"} 1', false);
    $response->assertSee('health_status_code{check="db.connection",component="database"} 1', false);
    $response->assertSee('health_check_duration_seconds{check="db.connection",component="database"} 0.012', false);
});
