<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Health\HealthDailyAggregator;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

final class HealthAggregateDailyCommand extends Command
{
    protected $signature = 'health:aggregate-daily
                            {--date= : Один завершённый UTC-день в формате YYYY-MM-DD}
                            {--days= : Сколько последних завершённых UTC-дней агрегировать}
                            {--all : Переагрегировать все дни, которые есть в health_checks}';

    protected $description = 'Агрегирует health_checks в health_checks_daily по завершённым UTC-дням';

    public function handle(HealthDailyAggregator $aggregator): int
    {
        $date = $this->option('date');
        $days = $this->option('days');
        $all = (bool) $this->option('all');

        if ($date !== null && ($days !== null || $all)) {
            $this->error('Опции --date, --days и --all взаимоисключающие.');

            return self::FAILURE;
        }

        $today = CarbonImmutable::today('UTC');

        try {
            if ($date !== null) {
                $day = $this->parseDay((string) $date);

                if ($day->greaterThanOrEqualTo($today)) {
                    $this->error('День ещё не завершён. Агрегировать можно только прошедшие UTC-дни.');

                    return self::FAILURE;
                }

                $stats = $aggregator->aggregateDays([$day]);
            } elseif ($all) {
                $from = $aggregator->earliestDay();

                if ($from === null) {
                    $this->info('В health_checks нет данных для агрегации.');

                    return self::SUCCESS;
                }

                $stats = $aggregator->aggregateDays($this->dayRange($from, $today));
            } elseif ($days !== null) {
                $count = filter_var($days, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

                if ($count === false) {
                    $this->error('Опция --days должна быть целым числом не меньше 1.');

                    return self::FAILURE;
                }

                $stats = $aggregator->aggregateDays($this->dayRange($today->subDays($count), $today));
            } else {
                // Штатный ежедневный запуск: добираем все завершённые дни,
                // которых ещё нет в агрегате. Это же лечит пропуски, если
                // scheduler или команда несколько дней не работали.
                $stats = $aggregator->aggregateDays($aggregator->missingCompletedDays($today));
            }
        } catch (Throwable $e) {
            report($e);
            $this->error("health:aggregate-daily упал: {$e->getMessage()}");

            return self::FAILURE;
        }

        if ($stats['days'] === 0) {
            $this->info('Нет завершённых дней для агрегации.');

            return self::SUCCESS;
        }

        $this->info("Агрегировано дней: {$stats['days']}, строк: {$stats['rows']}.");

        return self::SUCCESS;
    }

    private function parseDay(string $value): CarbonImmutable
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');

        if ($day === false || $day->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("Некорректная дата «{$value}»: ожидается YYYY-MM-DD.");
        }

        return $day->startOfDay();
    }

    /**
     * @return Generator<int, CarbonImmutable>
     */
    private function dayRange(CarbonImmutable $from, CarbonImmutable $to): Generator
    {
        for ($day = $from->startOfDay(); $day->lessThan($to); $day = $day->addDay()) {
            yield $day;
        }
    }
}
