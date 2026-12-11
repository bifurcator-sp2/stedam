<?php

declare(strict_types=1);

use App\Application\Health\HealthChecker;
use App\Domain\Health\Enums\HealthStatus;
use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;
use App\Models\HealthCheck as HealthCheckModel;
use App\Models\HealthCheckState;
use App\Models\Role;
use App\Models\User;
use App\Notifications\Health\HealthAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

final class FakeHealthCheck implements HealthCheck
{
    /** @var list<HealthCheckResult> */
    public static array $results = [];

    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        return array_shift(self::$results) ?? HealthCheckResult::ok('default');
    }
}

function configureFakeHealthCheck(int $failureThreshold = 1, int $recoveryThreshold = 1): void
{
    config([
        'health.enabled' => true,
        'health.checks' => [
            'fake.check' => [
                'check' => FakeHealthCheck::class,
                'component' => 'test',
                'interval' => 0,
                'failure_threshold' => $failureThreshold,
                'recovery_threshold' => $recoveryThreshold,
                'cooldown' => 0,
                'options' => [],
            ],
        ],
        'webpush.enabled' => false,
    ]);
}

function createAdmin(): User
{
    Role::create(['name' => 'admin', 'guard_name' => 'web']);

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

beforeEach(function (): void {
    FakeHealthCheck::$results = [];
    configureFakeHealthCheck();
    Notification::fake();
});

it('stores every run and updates the current state', function (): void {
    FakeHealthCheck::$results = [
        HealthCheckResult::ok('first'),
        HealthCheckResult::ok('second'),
    ];

    $checker = app(HealthChecker::class);
    $checker->run(true);
    $checker->run(true);

    expect(HealthCheckModel::count())->toBe(2);

    $state = HealthCheckState::query()->firstOrFail();

    expect($state->status)->toBe(HealthStatus::Ok)
        ->and($state->consecutive_successes)->toBe(2)
        ->and($state->last_checked_at)->not->toBeNull();

    $rows = HealthCheckModel::query()->orderBy('id')->get();

    expect($rows[0]->is_change)->toBeTrue()
        ->and($rows[1]->is_change)->toBeFalse();
});

it('notifies admins when status becomes critical', function (): void {
    $admin = createAdmin();
    FakeHealthCheck::$results = [HealthCheckResult::critical('database down')];

    app(HealthChecker::class)->run(true);

    Notification::assertSentTo($admin, HealthAlertNotification::class);
    expect(HealthCheckState::query()->firstOrFail()->status)->toBe(HealthStatus::Critical);
});

it('does not notify on the initial ok status', function (): void {
    createAdmin();
    FakeHealthCheck::$results = [HealthCheckResult::ok('healthy')];

    app(HealthChecker::class)->run(true);

    Notification::assertNothingSent();
});

it('notifies on recovery', function (): void {
    $admin = createAdmin();
    FakeHealthCheck::$results = [
        HealthCheckResult::critical('down'),
        HealthCheckResult::ok('up'),
    ];

    $checker = app(HealthChecker::class);
    $checker->run(true);
    $checker->run(true);

    expect(Notification::sent($admin, HealthAlertNotification::class))->toHaveCount(2);
    expect(HealthCheckState::query()->firstOrFail()->status)->toBe(HealthStatus::Ok);
});

it('applies the failure threshold before changing the effective status', function (): void {
    configureFakeHealthCheck(failureThreshold: 2, recoveryThreshold: 1);

    FakeHealthCheck::$results = [
        HealthCheckResult::ok('healthy'),
        HealthCheckResult::critical('first failure'),
        HealthCheckResult::critical('second failure'),
    ];

    $checker = app(HealthChecker::class);
    $checker->run(true);
    $checker->run(true);
    $checker->run(true);

    $rows = HealthCheckModel::query()->orderBy('id')->get();

    expect($rows[1]->status)->toBe(HealthStatus::Ok)
        ->and($rows[1]->is_change)->toBeFalse()
        ->and($rows[2]->status)->toBe(HealthStatus::Critical)
        ->and($rows[2]->is_change)->toBeTrue();
});
