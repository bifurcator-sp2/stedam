<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Services;

use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\CycleOverrideAction;
use App\Domain\Scheduling\ValueObjects\CycleSlot;
use App\Domain\Scheduling\ValueObjects\CycleStampOperation;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\TimeInterval;
use DateTimeImmutable;

/**
 * Применяет ручные правки к штампу цикла.
 *
 * Базовый штамп — упорядоченный список ячеек (слотов) одного цикла; уроки
 * курса всегда раскладываются по ячейкам последовательно и повторяются по
 * циклам. Ячейка — это «урок курса вообще», а не конкретный номер урока:
 * номера показываются пользователю только для понимания. Временной порядок
 * ячеек может не совпадать с порядком уроков курса.
 *
 * Правки адресуются слотами:
 *  - move меняет слот ячейки, найденной по from;
 *  - remove удаляет ячейку, найденную по from;
 *  - add добавляет новую ячейку в слот to так, чтобы она получила следующий
 *    урок последовательности (в первом цикле, если слот виден в нём, иначе
 *    в следующем; при этом уроки остаются в реальной последовательности).
 *
 * В строгом режиме отсутствие ячейки в from, несуществующий слот назначения
 * и добавление сверх числа уроков курса — ошибка. В нестрогом (при
 * отрисовке) такие устаревшие правки пропускаются.
 */
final readonly class CycleStampPatcher
{
    /**
     * @param  list<array{interval: TimeInterval, manual: bool}>  $cells
     * @param  list<CycleStampOperation>  $overrides
     * @return list<array{interval: TimeInterval, manual: bool}>
     */
    public function apply(
        array $cells,
        array $overrides,
        CycleStampGrid $grid,
        LocalDate $cycleStart,
        Timezone $timezone,
        DateTimeImmutable $dateFrom,
        int $totalLessons,
        bool $strict = false,
    ): array {
        $cells = array_values($cells);

        foreach ($overrides as $override) {
            $lessonNumber = $override->cycleLessonNumber();
            $action = $override->cycleAction();

            if ($action === CycleOverrideAction::Add) {
                $target = $override->cycleTo();
                if ($target === null) {
                    if ($strict) {
                        throw new InvalidScheduleConstraint('cycle override target slot is required');
                    }

                    continue;
                }

                $interval = $grid->intervalFor($target, $cycleStart, $timezone);
                if ($interval === null) {
                    if ($strict) {
                        throw new InvalidScheduleConstraint(
                            'cycle override target slot does not exist in the domain grid'
                        );
                    }

                    continue;
                }

                if ($totalLessons > 0 && count($cells) >= $totalLessons) {
                    if ($strict) {
                        throw new InvalidScheduleConstraint(
                            'cycle override cannot add a lesson: all course lessons are already in the stamp'
                        );
                    }

                    continue;
                }

                $index = $this->addIndex($cells, $interval, $dateFrom);
                array_splice($cells, $index, 0, [[
                    'interval' => $interval,
                    'manual' => true,
                ]]);

                continue;
            }

            $index = $this->sourceIndex(
                cells: $cells,
                from: $override->cycleFrom(),
                lessonNumber: $lessonNumber,
                grid: $grid,
                cycleStart: $cycleStart,
                timezone: $timezone,
                dateFrom: $dateFrom,
            );

            if ($index === null) {
                if ($strict) {
                    throw new InvalidScheduleConstraint(
                        "cycle override lesson {$lessonNumber} does not match the source slot"
                    );
                }

                continue;
            }

            if ($action === CycleOverrideAction::Remove) {
                array_splice($cells, $index, 1);

                continue;
            }

            $target = $override->cycleTo();
            if ($target === null) {
                if ($strict) {
                    throw new InvalidScheduleConstraint('cycle override target slot is required');
                }

                continue;
            }

            $interval = $grid->intervalFor($target, $cycleStart, $timezone);
            if ($interval === null) {
                if ($strict) {
                    throw new InvalidScheduleConstraint(
                        'cycle override target slot does not exist in the domain grid'
                    );
                }

                continue;
            }

            $cells[$index] = [
                'interval' => $interval,
                'manual' => true,
            ];
        }

        return array_values($cells);
    }

    /**
     * Индекс ячейки, которую нужно вставить, чтобы она получила следующий
     * урок последовательности.
     *
     * Если целевой слот виден в первом цикле, новая ячейка ставится после
     * последней видимой ячейки; иначе — в начало списка, чтобы в следующем
     * цикле она первой получила следующий урок.
     *
     * @param  list<array{interval: TimeInterval, manual: bool}>  $cells
     */
    private function addIndex(array $cells, TimeInterval $target, DateTimeImmutable $dateFrom): int
    {
        if ($target->start->getTimestamp() < $dateFrom->getTimestamp()) {
            return 0;
        }

        $visible = $this->visibleIndices($cells, $dateFrom);

        return $visible === [] ? 0 : $visible[count($visible) - 1] + 1;
    }

    /**
     * Найти ячейку по слоту from. Номер урока не является адресом: он
     * используется только как подсказка, если несколько ячеек оказались в
     * одном слоте.
     *
     * @param  list<array{interval: TimeInterval, manual: bool}>  $cells
     */
    private function sourceIndex(
        array $cells,
        ?CycleSlot $from,
        int $lessonNumber,
        CycleStampGrid $grid,
        LocalDate $cycleStart,
        Timezone $timezone,
        DateTimeImmutable $dateFrom,
    ): ?int {
        if ($from === null) {
            return null;
        }

        $matches = [];
        foreach ($cells as $index => $cell) {
            $slot = $grid->slotForInterval(
                $cell['interval'],
                $cycleStart,
                $timezone,
            );

            if ($slot !== null && $slot->equals($from)) {
                $matches[] = $index;
            }
        }

        if ($matches === []) {
            return null;
        }
        if (count($matches) === 1) {
            return $matches[0];
        }

        $visible = $this->visibleIndices($cells, $dateFrom);
        $visibleCount = count($visible);

        foreach ($matches as $index) {
            $position = array_search($index, $visible, true);
            $displayedNumber = $position !== false
                ? $position + 1
                : $visibleCount + $index + 1;

            if ($displayedNumber === $lessonNumber) {
                return $index;
            }
        }

        return $matches[0];
    }

    /**
     * @param  list<array{interval: TimeInterval, manual: bool}>  $cells
     * @return list<int>
     */
    private function visibleIndices(array $cells, DateTimeImmutable $dateFrom): array
    {
        $dateFromTimestamp = $dateFrom->getTimestamp();
        $visible = [];

        foreach ($cells as $index => $cell) {
            if ($cell['interval']->start->getTimestamp() >= $dateFromTimestamp) {
                $visible[] = $index;
            }
        }

        return $visible;
    }
}
