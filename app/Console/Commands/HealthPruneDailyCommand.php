<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\HealthCheckDaily;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

final class HealthPruneDailyCommand extends Command
{
    protected $signature = 'health:prune-daily
                            {--days= : Сколько дней хранить health_checks_daily (по умолчанию config health.daily_retention_days)}';

    protected $description = 'Удаляет суточные агрегаты health_checks_daily старше года';

    public function handle(): int
    {
        $days = max(1, (int) ($this->option('days') ?: config('health.daily_retention_days', 365)));
        $cutoff = CarbonImmutable::today('UTC')->subDays($days);

        $deleted = HealthCheckDaily::query()
            ->where('day', '<', $cutoff->toDateString())
            ->delete();

        $this->info("Удалено health_checks_daily старше {$days} дн.: {$deleted}");

        return self::SUCCESS;
    }
}
