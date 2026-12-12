<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Health\HealthDailyAggregator;
use App\Models\HealthCheck;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

final class HealthPruneCommand extends Command
{
    protected $signature = 'health:prune
                            {--days= : Сколько дней сырой истории хранить (по умолчанию config health.retention_days)}';

    protected $description = 'Удаляет старые записи health_checks, предварительно доагрегируя пропущенные дни';

    public function handle(HealthDailyAggregator $aggregator): int
    {
        $days = max(1, (int) ($this->option('days') ?: config('health.retention_days', 30)));
        $cutoff = CarbonImmutable::today('UTC')->subDays($days);

        try {
            // Страховка от потери истории: если daily-агрегат по каким-то
            // причинам не успел забрать день, сначала агрегируем его, и
            // только потом удаляем сырые строки.
            $stats = $aggregator->aggregateDays($aggregator->missingCompletedDays($cutoff));
        } catch (Throwable $e) {
            report($e);
            $this->error("Не удалось доагрегировать health_checks перед удалением: {$e->getMessage()}");

            return self::FAILURE;
        }

        if ($stats['days'] > 0) {
            $this->info("Перед удалением доагрегировано дней: {$stats['days']}, строк: {$stats['rows']}.");
        }

        $deleted = HealthCheck::query()
            ->where('checked_at', '<', $cutoff->toIso8601String())
            ->delete();

        $this->info("Удалено health_checks старше {$days} дн.: {$deleted}");

        return self::SUCCESS;
    }
}
