<?php

declare(strict_types=1);

use App\Domain\Health\Enums\HealthStatus;
use App\Infrastructure\Health\Checks\HeartbeatCheck;
use App\Infrastructure\Health\HeartbeatFile;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function heartbeatPath(string $name): string
{
    return storage_path('framework/testing/health/'.$name.'.heartbeat');
}

afterEach(function (): void {
    foreach (glob(storage_path('framework/testing/health/*.heartbeat')) ?: [] as $file) {
        @unlink($file);
    }
});

it('returns warning when a heartbeat is missing', function (): void {
    $result = (new HeartbeatCheck([
        'path' => heartbeatPath('missing'),
        'max_age' => 60,
    ]))->run();

    expect($result->status)->toBe(HealthStatus::Warning);
});

it('returns ok for a fresh heartbeat', function (): void {
    $path = heartbeatPath('fresh');
    (new HeartbeatFile($path))->write(['status' => 'ok']);

    $result = (new HeartbeatCheck([
        'path' => $path,
        'max_age' => 60,
    ]))->run();

    expect($result->status)->toBe(HealthStatus::Ok);
});

it('returns critical for a stale heartbeat', function (): void {
    $path = heartbeatPath('stale');
    (new HeartbeatFile($path))->write([
        'status' => 'ok',
        'updated_at' => now()->subMinutes(10)->toIso8601String(),
    ]);

    $result = (new HeartbeatCheck([
        'path' => $path,
        'max_age' => 60,
    ]))->run();

    expect($result->status)->toBe(HealthStatus::Critical);
});
