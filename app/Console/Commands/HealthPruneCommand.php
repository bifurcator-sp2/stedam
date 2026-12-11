<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\HealthCheck;
use Illuminate\Console\Command;

final class HealthPruneCommand extends Command
{
    protected $signature = 'health:prune
                            {--days= : Сколько дней истории хранить (по умолчанию config health.retention_days)}';

    protected $description = 'Удаляет старые записи health_checks';

    public function handle(): int
    {
        $days = max(1, (int) ($this->option('days') ?: config('health.retention_days', 90)));
        $cutoff = now()->subDays($days);

        $deleted = HealthCheck::query()
            ->where('checked_at', '<', $cutoff)
            ->delete();

        $this->info("Удалено health_checks старше {$days} дн.: {$deleted}");

        return self::SUCCESS;
    }
}
