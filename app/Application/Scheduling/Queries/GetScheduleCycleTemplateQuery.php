<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Queries;

use App\Application\Scheduling\DTOs\SandboxCycleOverrides;
use App\Application\Scheduling\DTOs\SandboxVirtualPlan;
use App\Application\Scheduling\DTOs\ScheduleCycleTemplate;
use App\Application\Scheduling\DTOs\ScheduleSandboxSlot;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\Services\CycleStampGrid;
use App\Domain\Scheduling\ValueObjects\CycleSlot;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PeriodicityPeriod;
use App\Domain\Scheduling\ValueObjects\TimeInterval;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

/**
 * Образец одного цикла периодичного расписания домена для фронтенда.
 *
 * Использует тот же расчёт и формат слотов/записей, что и песочница, но
 * возвращает ровно n недель цикла без дат: вместо даты — день недели.
 */
final readonly class GetScheduleCycleTemplateQuery
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private GetScheduleSandboxPreviewQuery $previewQuery,
    ) {}

    /**
     * @param list<SandboxVirtualPlan> $virtualPlans
     */
    public function execute(
        LearnDomain $domain,
        array $virtualPlans = [],
        ?SandboxCycleOverrides $virtualCycleOverrides = null,
    ): ScheduleCycleTemplate {
        $rules = $domain->rules();
        $periodical = $rules->periodical();

        if (!$periodical->enabled) {
            throw new InvalidScheduleConstraint(
                'Cycle template is available only for a periodical domain'
            );
        }

        $domainId = $domain->id()
            ?? throw new LogicException('Cycle template requires a saved learn domain');
        $timezone = $domain->timezone();
        $tz = $timezone->toDateTimeZone();

        $earliest = null;
        foreach ($this->plans->listActiveByDomain($domainId) as $plan) {
            $date = LocalDate::fromDateTime($plan->dateFrom(), $tz);
            if ($earliest === null || $date->isBefore($earliest)) {
                $earliest = $date;
            }
        }
        foreach ($virtualPlans as $virtualPlan) {
            $date = LocalDate::fromDateTime($virtualPlan->dateFrom, $tz);
            if ($earliest === null || $date->isBefore($earliest)) {
                $earliest = $date;
            }
        }

        if ($earliest === null) {
            $earliest = LocalDate::fromDateTime(new DateTimeImmutable('now', $tz), $tz);
        }

        $period = $periodical->period;
        $periodLength = $periodical->periodLength;
        $cycleStart = $this->periodStart($earliest, $period);
        $cycleEnd = $this->addPeriodUnits($cycleStart, $period, $periodLength);
        $daysCount = $cycleStart->daysUntil($cycleEnd);
        $weeksCount = max(1, intdiv($daysCount + 6, 7));

        $preview = $this->previewQuery->execute(
            domain: $domain,
            dateFrom: $cycleStart,
            dateTo: $cycleEnd->addDays(-1),
            virtualPlans: $virtualPlans,
            virtualCycleOverrides: $virtualCycleOverrides,
        );

        $grid = CycleStampGrid::fromRules($rules);

        $weeks = [];
        for ($week = 1; $week <= $weeksCount; $week++) {
            $weeks[$week] = [
                'week' => $week,
                'days' => [],
            ];
        }

        foreach ($preview->days as $day) {
            $offset = $cycleStart->daysUntil($day->date);
            $weekIndex = intdiv($offset, 7) + 1;

            if (!isset($weeks[$weekIndex])) {
                continue;
            }

            $weekday = $day->date->weekday();
            $weeks[$weekIndex]['days'][] = [
                'weekday' => $weekday->value,
                'weekday_label' => $weekday->shortLabel(),
                'slots' => array_map(
                    fn (ScheduleSandboxSlot $slot): array => $this->slotToArray(
                        $slot,
                        $grid?->slotForInterval(
                            new TimeInterval($slot->start, $slot->end),
                            $cycleStart,
                            $timezone,
                        ),
                    ),
                    $day->slots,
                ),
            ];
        }

        return new ScheduleCycleTemplate(
            learnDomainId: $domainId->value,
            timezone: $timezone->value,
            period: $period->value,
            periodLength: $periodLength,
            weeks: array_values($weeks),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function slotToArray(ScheduleSandboxSlot $slot, ?CycleSlot $coordinate): array
    {
        return [
            ...($coordinate !== null ? [
                'week' => $coordinate->week,
                'weekday' => $coordinate->weekday->value,
                'slot' => $coordinate->slot,
            ] : []),
            'start_local' => $slot->startLocal,
            'end_local' => $slot->endLocal,
            'entries' => array_map(
                static fn ($entry): array => $entry->toArray(),
                $slot->entries,
            ),
            ...($slot->conflict !== null ? ['conflict' => $slot->conflict] : []),
        ];
    }

    private function periodStart(LocalDate $date, PeriodicityPeriod $period): LocalDate
    {
        return match ($period) {
            PeriodicityPeriod::Week => $date->startOfWeek(),
            PeriodicityPeriod::Month => new LocalDate(substr($date->value, 0, 7) . '-01'),
            PeriodicityPeriod::Year => new LocalDate(substr($date->value, 0, 4) . '-01-01'),
        };
    }

    private function addPeriodUnits(
        LocalDate $date,
        PeriodicityPeriod $period,
        int $units,
    ): LocalDate {
        if ($period === PeriodicityPeriod::Week) {
            return $date->addDays(7 * $units);
        }

        $unit = $period === PeriodicityPeriod::Month ? 'months' : 'years';
        $moment = new DateTimeImmutable(
            $date->value . ' 00:00:00',
            new DateTimeZone('UTC'),
        );

        return new LocalDate(
            $moment->modify(($units >= 0 ? '+' : '') . $units . ' ' . $unit)->format('Y-m-d')
        );
    }
}
