<?php

declare(strict_types=1);

use App\Domain\Health\Enums\HealthStatus;
use App\Models\HealthCheck as HealthCheckModel;
use App\Models\HealthCheckDaily;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $overrides
 */
function dailyTestHealthCheck(CarbonImmutable $at, array $overrides = []): HealthCheckModel
{
    return HealthCheckModel::query()->create(array_merge([
        'check_key' => 'db.connection',
        'component' => 'database',
        'status' => 'ok',
        'status_code' => 1,
        'previous_status' => 'ok',
        'previous_status_code' => 1,
        'is_change' => false,
        'message' => 'ok',
        'context' => [],
        'labels' => [],
        'duration_ms' => 10,
        'checked_at' => $at,
        'created_at' => $at,
    ], $overrides));
}

function dailyTestAggregate(CarbonImmutable $day): HealthCheckDaily
{
    return HealthCheckDaily::query()->create([
        'day' => $day->toDateString(),
        'check_key' => 'db.connection',
        'component' => 'database',
        'runs' => 10,
        'ok_count' => 10,
        'last_status' => 'ok',
        'last_status_code' => 1,
    ]);
}

it('aggregates a completed utc day per check', function (): void {
    $day = CarbonImmutable::today('UTC')->subDay();

    dailyTestHealthCheck($day->setTime(10, 0), ['duration_ms' => 10, 'message' => 'ok-10']);
    dailyTestHealthCheck($day->setTime(11, 0), ['duration_ms' => 20, 'message' => 'ok-20']);
    dailyTestHealthCheck($day->setTime(12, 0), [
        'status' => 'warning',
        'status_code' => 2,
        'is_change' => true,
        'duration_ms' => 50,
        'message' => 'slow',
    ]);
    dailyTestHealthCheck($day->setTime(13, 0), ['duration_ms' => 30, 'message' => 'ok-13']);
    dailyTestHealthCheck($day->setTime(23, 0), [
        'status' => 'critical',
        'status_code' => 3,
        'is_change' => true,
        'duration_ms' => null,
        'message' => 'down',
    ]);

    dailyTestHealthCheck($day->setTime(10, 0), [
        'check_key' => 'redis.ping',
        'component' => 'redis',
        'duration_ms' => 5,
        'message' => 'pong-1',
    ]);
    dailyTestHealthCheck($day->setTime(11, 0), [
        'check_key' => 'redis.ping',
        'component' => 'redis',
        'duration_ms' => 15,
        'message' => 'pong-2',
    ]);

    $this->artisan('health:aggregate-daily')->assertSuccessful();

    expect(HealthCheckDaily::query()->count())->toBe(2);

    $daily = HealthCheckDaily::query()
        ->where('check_key', 'db.connection')
        ->where('day', $day->toDateString())
        ->firstOrFail();

    expect($daily->day->toDateString())->toBe($day->toDateString())
        ->and($daily->component)->toBe('database')
        ->and($daily->runs)->toBe(5)
        ->and($daily->ok_count)->toBe(3)
        ->and($daily->warning_count)->toBe(1)
        ->and($daily->critical_count)->toBe(1)
        ->and($daily->unknown_count)->toBe(0)
        ->and($daily->changes_count)->toBe(2)
        ->and($daily->avg_duration_ms)->toBe(28)
        ->and($daily->min_duration_ms)->toBe(10)
        ->and($daily->max_duration_ms)->toBe(50)
        ->and($daily->first_checked_at?->toDateTimeString())->toBe($day->setTime(10, 0)->toDateTimeString())
        ->and($daily->last_checked_at?->toDateTimeString())->toBe($day->setTime(23, 0)->toDateTimeString())
        ->and($daily->last_status)->toBe(HealthStatus::Critical)
        ->and($daily->last_status_code)->toBe(3)
        ->and($daily->last_message)->toBe('down');

    $redis = HealthCheckDaily::query()
        ->where('check_key', 'redis.ping')
        ->firstOrFail();

    expect($redis->runs)->toBe(2)
        ->and($redis->ok_count)->toBe(2)
        ->and($redis->last_message)->toBe('pong-2');
});

it('aggregates only completed days by default and can refresh a day explicitly', function (): void {
    $yesterday = CarbonImmutable::today('UTC')->subDay();
    $today = CarbonImmutable::today('UTC');

    dailyTestHealthCheck($yesterday->setTime(10, 0), ['message' => 'first']);
    dailyTestHealthCheck($today->setTime(10, 0), ['message' => 'today']);

    $this->artisan('health:aggregate-daily')->assertSuccessful();

    $daily = HealthCheckDaily::query()->firstOrFail();

    expect($daily->runs)->toBe(1)
        ->and($daily->last_message)->toBe('first')
        ->and(HealthCheckDaily::query()->where('day', $today->toDateString())->exists())->toBeFalse();

    // Поздняя запись за уже закрытый день не подхватывается штатным
    // «добором пропусков»: день уже есть в агрегате.
    dailyTestHealthCheck($yesterday->setTime(20, 0), [
        'status' => 'warning',
        'status_code' => 2,
        'is_change' => true,
        'message' => 'later',
    ]);

    $this->artisan('health:aggregate-daily')->assertSuccessful();

    expect(HealthCheckDaily::query()->firstOrFail()->runs)->toBe(1)
        ->and(HealthCheckDaily::query()->count())->toBe(1);

    // Явный --date пересобирает день через upsert, без дубля.
    $this->artisan('health:aggregate-daily', ['--date' => $yesterday->toDateString()])
        ->assertSuccessful();

    $daily->refresh();

    expect(HealthCheckDaily::query()->count())->toBe(1)
        ->and($daily->runs)->toBe(2)
        ->and($daily->warning_count)->toBe(1)
        ->and($daily->last_status)->toBe(HealthStatus::Warning)
        ->and($daily->last_message)->toBe('later');
});

it('backfills the requested number of completed days', function (): void {
    $today = CarbonImmutable::today('UTC');

    foreach ([3, 2, 1] as $daysAgo) {
        dailyTestHealthCheck($today->subDays($daysAgo)->setTime(12, 0));
    }

    $this->artisan('health:aggregate-daily', ['--days' => 2])->assertSuccessful();

    expect(HealthCheckDaily::query()->count())->toBe(2)
        ->and(HealthCheckDaily::query()->where('day', $today->subDays(1)->toDateString())->exists())->toBeTrue()
        ->and(HealthCheckDaily::query()->where('day', $today->subDays(2)->toDateString())->exists())->toBeTrue()
        ->and(HealthCheckDaily::query()->where('day', $today->subDays(3)->toDateString())->exists())->toBeFalse();

    // Штатный запуск добирает оставшийся пропущенный день.
    $this->artisan('health:aggregate-daily')->assertSuccessful();

    expect(HealthCheckDaily::query()->count())->toBe(3)
        ->and(HealthCheckDaily::query()->where('day', $today->subDays(3)->toDateString())->exists())->toBeTrue();
});

it('validates aggregation options', function (): void {
    $today = CarbonImmutable::today('UTC');

    $this->artisan('health:aggregate-daily', ['--date' => $today->toDateString()])->assertFailed();
    $this->artisan('health:aggregate-daily', ['--date' => 'not-a-date'])->assertFailed();
    $this->artisan('health:aggregate-daily', ['--date' => $today->subDay()->toDateString(), '--days' => 2])->assertFailed();
    $this->artisan('health:aggregate-daily', ['--days' => 0])->assertFailed();
});

it('aggregates a day before pruning raw rows older than retention', function (): void {
    $today = CarbonImmutable::today('UTC');
    $old = $today->subDays(40);
    $recent = $today->subDays(10);

    dailyTestHealthCheck($old->setTime(12, 0), ['message' => 'old']);
    dailyTestHealthCheck($recent->setTime(12, 0), ['message' => 'recent']);

    $this->artisan('health:prune', ['--days' => 30])->assertSuccessful();

    expect(HealthCheckModel::query()->where('checked_at', '<', $today->subDays(30))->exists())->toBeFalse()
        ->and(HealthCheckModel::query()->count())->toBe(1);

    $daily = HealthCheckDaily::query()
        ->where('day', $old->toDateString())
        ->firstOrFail();

    expect($daily->runs)->toBe(1)
        ->and($daily->last_message)->toBe('old')
        ->and(HealthCheckDaily::query()->where('day', $recent->toDateString())->exists())->toBeFalse();

    // Повторный prune не должен дублировать агрегат.
    $this->artisan('health:prune', ['--days' => 30])->assertSuccessful();

    expect(HealthCheckDaily::query()->count())->toBe(1)
        ->and($daily->fresh()?->runs)->toBe(1);
});

it('prunes daily aggregates older than the configured retention', function (): void {
    $today = CarbonImmutable::today('UTC');
    dailyTestAggregate($today->subDays(400));
    dailyTestAggregate($today->subDays(100));

    $this->artisan('health:prune-daily', ['--days' => 365])->assertSuccessful();

    expect(HealthCheckDaily::query()->count())->toBe(1)
        ->and(HealthCheckDaily::query()->where('day', $today->subDays(100)->toDateString())->exists())->toBeTrue()
        ->and(HealthCheckDaily::query()->where('day', $today->subDays(400)->toDateString())->exists())->toBeFalse();
});
