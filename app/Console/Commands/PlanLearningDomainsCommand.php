<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Actions\PlanDomainDayAction;
use App\Application\Shared\Clock;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Jobs\Scheduling\PlanDomainDayJob;
use Illuminate\Console\Command;
use Throwable;

/**
 * Отбор доменов для ежедневного планирования по timezone и scheduled_date
 * (docs/scheduler.md §2.5.4, S5).
 *
 * Каждые 2 часа (routes/console.php) ставит в очередь PlanDomainDayJob для
 * доменов, у которых локальный день уже наступил, а маркер отстаёт.
 * --sync позволяет выполнить планирование немедленно в текущем процессе
 * (удобно для ручного запуска и отладки).
 */
final class PlanLearningDomainsCommand extends Command
{
    protected $signature = 'learn-domains:plan-day
                            {--sync : Выполнить планирование синхронно, без очереди}';

    protected $description = 'Планирует learns на локальный день для доменов с отставшим scheduled_date';

    public function handle(
        LearnDomainRepositoryInterface $domains,
        Clock $clock,
        PlanDomainDayAction $action,
    ): int {
        $due = $domains->listDueForDailyPlanning($clock->now());

        if ($due === []) {
            $this->info('Доменов, требующих планирования, нет.');

            return self::SUCCESS;
        }

        $failed = 0;
        $count = 0;

        foreach ($due as $domain) {
            $domainId = $domain->id();
            $count++;

            if ($this->option('sync')) {
                try {
                    $result = $action->execute($domainId);
                    $this->line(sprintf(
                        'Домен #%d: обработано дней — %d.',
                        $domainId->value,
                        $result->daysProcessed,
                    ));
                } catch (Throwable $e) {
                    $failed++;
                    $this->warn(sprintf(
                        'Домен #%d: ошибка — %s',
                        $domainId->value,
                        $e->getMessage(),
                    ));
                }

                continue;
            }

            PlanDomainDayJob::dispatch($domainId->value);
        }

        if (!$this->option('sync')) {
            $this->info(sprintf('Поставлено в очередь задач: %d.', $count));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Готово: доменов — %d, ошибок — %d.',
            $count,
            $failed,
        ));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
