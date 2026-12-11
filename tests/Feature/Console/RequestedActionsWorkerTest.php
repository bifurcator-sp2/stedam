<?php

declare(strict_types=1);

use App\Application\RequestedActions\Actions\CreateRequestedActionAction;
use App\Domain\RequestedActions\ValueObjects\UserId;
use App\Infrastructure\RequestedActions\WorkerHeartbeat;
use App\Models\User;
use App\Notifications\RequestedActions\RequestedActionNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function raWorkerHeartbeatPath(): string
{
    return storage_path('framework/testing/ra-worker.heartbeat');
}

beforeEach(function (): void {
    $path = raWorkerHeartbeatPath();

    @unlink($path);
    @unlink($path.'.tmp');

    config(['requested_actions.worker.heartbeat_path' => $path]);
});

afterEach(function (): void {
    $path = raWorkerHeartbeatPath();

    @unlink($path);
    @unlink($path.'.tmp');
});

it('--once переводит created в pending и уведомляет приёмщика', function () {
    Notification::fake();

    $student = User::factory()->create();
    $teacher = User::factory()->create();

    $action = app(CreateRequestedActionAction::class)->execute(
        new UserId($student->id),
        [
            'action' => 'StudentToTeacher',
            'user_id' => $student->id,
            'teacher_id' => $teacher->id,
            'approve' => true,
        ],
        'StudentToTeacher',
    );

    $id = $action->id()->value;

    $this->artisan('requested-actions:work', ['--once' => true])->assertExitCode(0);

    expect(DB::table('requested_actions')->where('id', $id)->value('status'))->toBe('pending');

    Notification::assertSentTo(
        $teacher,
        RequestedActionNotification::class,
        fn (RequestedActionNotification $notification): bool => $notification->payload['type'] === 'request'
            && $notification->payload['requested_action_id'] === $id
            && $notification->via === ['database'],
    );

    expect(DB::table('notifications')->where('notifiable_id', $student->id)->count())->toBe(0);

    $state = json_decode((string) file_get_contents(raWorkerHeartbeatPath()), true);

    expect($state)->toBeArray()
        ->and($state['phase'])->toBe('stopped')
        ->and($state['cycle'])->toBe(1)
        ->and($state['consecutive_failures'])->toBe(0);
});

it('--once не запускает maintenance-команды (без DDL в ручном прогоне)', function () {
    $this->artisan('requested-actions:work', ['--once' => true])->assertExitCode(0);

    $state = json_decode((string) file_get_contents(raWorkerHeartbeatPath()), true);

    expect($state['cycle'])->toBe(1)
        ->and($state['phase'])->toBe('stopped');
});

it('health: свежий heartbeat — healthy', function () {
    (new WorkerHeartbeat(raWorkerHeartbeatPath()))->write([
        'pid' => 123,
        'phase' => 'idle',
        'cycle' => 7,
        'consecutive_failures' => 0,
    ]);

    $this->artisan('requested-actions:health')->assertExitCode(0);
});

it('health: без heartbeat — unhealthy', function () {
    $this->artisan('requested-actions:health')->assertExitCode(1);
});

it('health: устаревший heartbeat — unhealthy', function () {
    (new WorkerHeartbeat(raWorkerHeartbeatPath()))->write([
        'pid' => 123,
        'phase' => 'idle',
        'cycle' => 7,
        'consecutive_failures' => 0,
        'updated_at' => now()->subMinutes(10)->toIso8601String(),
    ]);

    $this->artisan('requested-actions:health')->assertExitCode(1);
});

it('health: слишком много ошибок подряд — unhealthy', function () {
    (new WorkerHeartbeat(raWorkerHeartbeatPath()))->write([
        'pid' => 123,
        'phase' => 'failing',
        'cycle' => 7,
        'consecutive_failures' => 3,
        'last_error' => 'messaging: SQLSTATE[08006] connection refused',
    ]);

    $this->artisan('requested-actions:health')->assertExitCode(1);
});

it('health: --json отдаёт машинночитаемое состояние', function () {
    (new WorkerHeartbeat(raWorkerHeartbeatPath()))->write([
        'pid' => 123,
        'phase' => 'idle',
        'cycle' => 7,
        'consecutive_failures' => 0,
    ]);

    $this->artisan('requested-actions:health', ['--json' => true])
        ->expectsOutputToContain('"healthy":true')
        ->assertExitCode(0);
});
