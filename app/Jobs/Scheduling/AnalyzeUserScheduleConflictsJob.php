<?php

declare(strict_types=1);

namespace App\Jobs\Scheduling;

use App\Application\Scheduling\Actions\AnalyzeUserScheduleConflictsAction;
use App\Domain\LearningDomains\ValueObjects\UserId;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Пересчёт пересечений расписания одного пользователя после изменения
 * домена или plane_schedule (сканер schedule:scan-conflicts).
 */
final class AnalyzeUserScheduleConflictsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $userId) {}

    public function handle(AnalyzeUserScheduleConflictsAction $action): void
    {
        // Сканер обрабатывает изменения пачками; не дублируем уведомление,
        // если конфликты у пользователя не изменились.
        $action->execute(new UserId($this->userId), notifyIfUnchanged: false);
    }
}
