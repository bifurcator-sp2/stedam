<?php

declare(strict_types=1);

namespace App\Jobs\Scheduling;

use App\Application\Scheduling\Actions\PlanDomainDayAction;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Дневное планирование одного домена (docs/scheduler.md §2.5.4, S5).
 *
 * Unique по домену: повторный запуск крона, пока предыдущая задача ещё в
 * очереди/выполняется, не создаст параллельный дубль. Идемпотентность
 * результата дополнительно обеспечивают блокировка строки домена и
 * идемпотентное создание Learns.
 */
final class PlanDomainDayJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 7200;

    public function __construct(public readonly int $domainId) {}

    public function uniqueId(): string
    {
        return 'plan-domain-day:' . $this->domainId;
    }

    public function handle(PlanDomainDayAction $action): void
    {
        $action->execute(new LearnDomainId($this->domainId));
    }
}
