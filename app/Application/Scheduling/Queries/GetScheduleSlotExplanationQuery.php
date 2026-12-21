<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Queries;

use App\Application\Scheduling\DTOs\SandboxVirtualPlan;
use App\Application\Scheduling\DTOs\ScheduleSandboxEntry;
use App\Application\Scheduling\DTOs\ScheduleSandboxSlot;
use App\Application\Scheduling\DTOs\ScheduleSlotExplanation;
use App\Application\Scheduling\DTOs\ScheduleSlotExplanationEntry;
use App\Application\Scheduling\DTOs\ScheduleTraceCollection;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\Scheduling\Exceptions\ScheduleSlotNotFound;
use App\Domain\Scheduling\Trace\BlockSearchTrace;
use App\Domain\Scheduling\Trace\ScheduleTrace;
use App\Domain\Scheduling\ValueObjects\LocalDate;

/**
 * Объяснение конкретного слота расписания по требованию.
 *
 * Переиспользует обычный расчёт песочницы/домена, но с включённой
 * трассировкой. Трассировка не участвует в штатном планировании.
 */
final readonly class GetScheduleSlotExplanationQuery
{
    public function __construct(
        private GetScheduleSandboxPreviewQuery $previewQuery,
    ) {}

    /**
     * @param list<SandboxVirtualPlan> $virtualPlans
     */
    public function execute(
        LearnDomain $domain,
        LocalDate $date,
        string $startLocal,
        array $virtualPlans,
    ): ScheduleSlotExplanation {
        $traces = new ScheduleTraceCollection();
        $preview = $this->previewQuery->execute(
            domain: $domain,
            dateFrom: $date,
            dateTo: $date,
            virtualPlans: $virtualPlans,
            traces: $traces,
        );

        $targetDay = null;
        foreach ($preview->days as $day) {
            if ($day->date->value === $date->value) {
                $targetDay = $day;
                break;
            }
        }

        if ($targetDay === null) {
            throw ScheduleSlotNotFound::forSlot($date->value, $startLocal);
        }

        $targetSlot = null;
        foreach ($targetDay->slots as $slot) {
            if ($slot->startLocal === $startLocal) {
                $targetSlot = $slot;
                break;
            }
        }

        if ($targetSlot === null || $targetSlot->entries === []) {
            throw ScheduleSlotNotFound::forSlot($date->value, $startLocal);
        }

        $entries = [];
        foreach ($targetSlot->entries as $entry) {
            $trace = $this->traceForEntry($traces, $entry);
            $explanation = $trace !== null
                ? $this->buildExplanation($trace, $entry, $targetSlot, $date)
                : $this->fallbackExplanation($entry, $targetSlot);

            $entries[] = new ScheduleSlotExplanationEntry($entry, $explanation);
        }

        return new ScheduleSlotExplanation(
            learnDomainId: $domain->id()->value,
            timezone: $domain->timezone()->value,
            date: $date,
            startLocal: $targetSlot->startLocal,
            endLocal: $targetSlot->endLocal,
            start: $targetSlot->start,
            end: $targetSlot->end,
            entries: $entries,
        );
    }

    private function traceForEntry(
        ScheduleTraceCollection $traces,
        ScheduleSandboxEntry $entry,
    ): ?ScheduleTrace {
        if ($entry->kind === 'background') {
            return $entry->planeScheduleId !== null
                ? $traces->background($entry->planeScheduleId)
                : null;
        }

        return $entry->planKey !== null
            ? $traces->sandbox($entry->planKey)
            : null;
    }

    /**
     * @return array{summary: string, steps: list<string>, algorithm: array<string, mixed>}
     */
    private function buildExplanation(
        ScheduleTrace $trace,
        ScheduleSandboxEntry $entry,
        ScheduleSandboxSlot $slot,
        LocalDate $date,
    ): array {
        $manual = null;
        foreach ($trace->manualStarts() as $manualStart) {
            if ($manualStart['lesson_number'] === $entry->lessonNumber) {
                $manual = $manualStart;
                break;
            }
        }

        if ($manual !== null || $entry->manual) {
            return $this->manualExplanation($trace, $manual, $entry, $slot);
        }

        return $this->automaticExplanation($trace, $entry, $slot, $date);
    }

    /**
     * @param array{lesson_number: int, start_local: string, end_local: string, start: string, end: string}|null $manual
     * @return array{summary: string, steps: list<string>, algorithm: array<string, mixed>}
     */
    private function manualExplanation(
        ScheduleTrace $trace,
        ?array $manual,
        ScheduleSandboxEntry $entry,
        ScheduleSandboxSlot $slot,
    ): array {
        $lessonNumber = $entry->lessonNumber;

        if ($manual === null) {
            $summary = "Урок №{$lessonNumber} закреплён ручной постановкой в слоте {$slot->startLocal}–{$slot->endLocal}.";
            $steps = [
                'Урок закреплён ручной постановкой, поэтому автоматический поиск слота для него не выполнялся.',
                'Подробная трасса ручной постановки для этого плана недоступна.',
            ];

            return [
                'summary' => $summary,
                'steps' => $steps,
                'algorithm' => [
                    'manual_starts' => $trace->manualStarts(),
                    'blocks' => [],
                ],
            ];
        }

        $summary = "Урок №{$lessonNumber} закреплён ручной постановкой на {$manual['start_local']} (местное время домена).";
        $steps = [
            "Урок №{$lessonNumber} имеет ручную постановку и наивысший приоритет: он не подчиняется правилам доступности, лимитам и агрегации.",
            "Ручной слот: {$manual['start_local']}–{$manual['end_local']}.",
        ];

        $manualStarts = $trace->manualStarts();
        if ($manualStarts !== []) {
            $steps[] = 'Ручные уроки плана: ' . $this->formatManualStarts($manualStarts) . '.';
        }

        $steps[] = $trace->hasWeeklyRhythm()
            ? 'При недельной ритмичности ручной урок заменяет только своё автоматическое вхождение: остальные автоматические уроки не сдвигаются, в исходном месте ручного урока остаётся свободный слот.'
            : 'Автоматические уроки сохраняют естественный порядок и раскладываются до/после ручных; агрегаты не пересекают ручные уроки.';
        $steps[] = 'Автоматический поиск слота для этого урока не выполнялся.';

        return [
            'summary' => $summary,
            'steps' => $steps,
            'algorithm' => [
                'manual_starts' => $manualStarts,
                'blocks' => [],
            ],
        ];
    }

    /**
     * @return array{summary: string, steps: list<string>, algorithm: array<string, mixed>}
     */
    private function automaticExplanation(
        ScheduleTrace $trace,
        ScheduleSandboxEntry $entry,
        ScheduleSandboxSlot $slot,
        LocalDate $date,
    ): array {
        $lessonNumber = $entry->lessonNumber;
        $relevantBlocks = [];

        foreach ($trace->blocks() as $block) {
            if (in_array($lessonNumber, $block->requestedLessonNumbers, true)
                || in_array($lessonNumber, $block->placedLessonNumbers(), true)
            ) {
                $relevantBlocks[] = $block;
            }
        }

        $placingBlock = null;
        foreach ($relevantBlocks as $block) {
            if (in_array($lessonNumber, $block->placedLessonNumbers(), true)) {
                $placingBlock = $block;
            }
        }

        if ($placingBlock === null) {
            return $this->automaticFallback($lessonNumber, $slot, $trace, $relevantBlocks);
        }

        $selected = $this->selectedCandidate($placingBlock);
        $placedLessonNumbers = $placingBlock->placedLessonNumbers();
        $position = array_search($lessonNumber, $placedLessonNumbers, true);
        $positionText = $position === false ? '—' : (string) ($position + 1);

        $requestedRange = $this->formatLessonRange($placingBlock->requestedLessonNumbers);
        $blockStart = $selected !== null
            ? "{$selected['candidate']['date']} {$selected['candidate']['start_local']}–{$selected['candidate']['end_local']}"
            : "{$date->value} {$slot->startLocal}–{$slot->endLocal}";

        $selectionRule = 'первый допустимый вариант';
        if ($selected !== null) {
            $selectionRule = $selected['attempt']['scoring']
                ? 'максимальный score, при равенстве — более ранний вариант'
                : 'первый допустимый вариант';

            if ($selected['attempt']['kind'] === 'week_remainder') {
                $selectionRule .= ', попытка заполнения остатка недели';
            }
        }

        $summary = "Урок №{$lessonNumber} — {$positionText}-й в агрегате уроков {$requestedRange}; агрегат размещён {$blockStart} ({$selectionRule}).";

        $steps = [
            "Урок №{$lessonNumber} — автоматический (не ручной).",
            "Целевой слот: {$date->value} {$slot->startLocal}–{$slot->endLocal}; урок №{$lessonNumber} — {$positionText}-й в выбранном блоке.",
        ];

        $manualStarts = $trace->manualStarts();
        if ($manualStarts !== []) {
            $steps[] = 'В плане есть ручные уроки: ' . $this->formatManualStarts($manualStarts)
                . ($trace->hasWeeklyRhythm()
                    ? '. Они имеют приоритет; ручные уроки заменяют только свои автоматические вхождения, остальные автоматические уроки не сдвигаются.'
                    : '. Они имеют приоритет; автоматические уроки раскладываются вокруг них, агрегаты не пересекают ручные уроки.');
        }

        foreach ($relevantBlocks as $block) {
            $blockData = $block->toArray();
            $step = "Агрегат уроков {$this->formatLessonRange($blockData['requested_lessons'])}: запрошено {$blockData['requested_size']}, размещено " . count($blockData['placed_lessons']) . '.';

            if (!in_array($lessonNumber, $blockData['placed_lessons'], true)) {
                $step .= " Урок №{$lessonNumber} в этом заходе не размещён — поиск продолжен следующим агрегатом.";
            } else {
                $step .= " Урок №{$lessonNumber} размещён в этом агрегате.";
            }

            $steps[] = $step;

            foreach ($blockData['attempts'] as $attempt) {
                foreach ($this->attemptSteps($attempt, $blockData['requested_size']) as $attemptStep) {
                    $steps[] = $attemptStep;
                }
            }
        }

        return [
            'summary' => $summary,
            'steps' => $steps,
            'algorithm' => [
                'manual_starts' => $manualStarts,
                'blocks' => array_map(
                    static fn (BlockSearchTrace $block): array => $block->toArray(),
                    $relevantBlocks,
                ),
            ],
        ];
    }

    /**
     * @param list<BlockSearchTrace> $relevantBlocks
     * @return array{summary: string, steps: list<string>, algorithm: array<string, mixed>}
     */
    private function automaticFallback(
        int $lessonNumber,
        ScheduleSandboxSlot $slot,
        ScheduleTrace $trace,
        array $relevantBlocks,
    ): array {
        return [
            'summary' => "Урок №{$lessonNumber} размещён автоматически в слоте {$slot->startLocal}–{$slot->endLocal}, но подробная трасса этого размещения не найдена.",
            'steps' => [
                "Урок №{$lessonNumber} не указан как ручной.",
                'Планировщик не вернул трассу автоматического блока для этого урока.',
            ],
            'algorithm' => [
                'manual_starts' => $trace->manualStarts(),
                'blocks' => array_map(
                    static fn (BlockSearchTrace $block): array => $block->toArray(),
                    $relevantBlocks,
                ),
            ],
        ];
    }

    /**
     * @return array{summary: string, steps: list<string>, algorithm: array<string, mixed>}
     */
    private function fallbackExplanation(
        ScheduleSandboxEntry $entry,
        ScheduleSandboxSlot $slot,
    ): array {
        if ($entry->manual) {
            return [
                'summary' => "Урок №{$entry->lessonNumber} закреплён ручной постановкой в слоте {$slot->startLocal}–{$slot->endLocal}.",
                'steps' => ['Подробная трасса этого плана недоступна.'],
                'algorithm' => [
                    'manual_starts' => [],
                    'blocks' => [],
                ],
            ];
        }

        return [
            'summary' => "Урок №{$entry->lessonNumber} размещён в слоте {$slot->startLocal}–{$slot->endLocal}, но подробная трасса этого плана недоступна.",
            'steps' => ['Подробная трасса этого плана недоступна.'],
            'algorithm' => [
                'manual_starts' => [],
                'blocks' => [],
            ],
        ];
    }

    /**
     * @return array{attempt: array<string, mixed>, candidate: array<string, mixed>}|null
     */
    private function selectedCandidate(BlockSearchTrace $block): ?array
    {
        foreach ($block->toArray()['attempts'] as $attempt) {
            foreach ($attempt['candidates'] as $candidate) {
                if ($candidate['selected']) {
                    return [
                        'attempt' => $attempt,
                        'candidate' => $candidate,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $attempt
     * @return list<string>
     */
    private function attemptSteps(array $attempt, int $requestedSize): array
    {
        $kind = $attempt['kind'] === 'week_remainder'
            ? 'частичное размещение в остатке недели'
            : 'обычный поиск';

        $header = "Попытка ({$kind}): размер блока {$attempt['block_size']}";
        if ($attempt['block_size'] !== $requestedSize) {
            $header .= " (запрошено {$requestedSize})";
        }

        $header .= "; поиск с {$attempt['search_start_date']} до {$attempt['horizon_end']}";
        if ($attempt['previous_date'] !== null) {
            $header .= "; предыдущий агрегат — {$attempt['previous_date']}";
        }
        $header .= '; not_before — ' . $attempt['not_before'];
        if ($attempt['not_after'] !== null) {
            $header .= '; not_after — ' . $attempt['not_after'];
        }
        $header .= $attempt['scoring'] ? '; мягкие предпочтения включены.' : '; мягкие предпочтения не заданы.';

        $steps = [$header];

        foreach ($attempt['skipped_dates'] as $skipped) {
            $steps[] = "{$skipped['date']} ({$skipped['weekday']}): {$skipped['reason']}";
        }

        foreach ($attempt['slot_rejections'] as $rejection) {
            $steps[] = "{$rejection['date']} ({$rejection['weekday']}) старт {$rejection['start_local']}–{$rejection['end_local']}, блок {$rejection['effective_size']}: {$rejection['reason']}";
        }

        $selected = null;
        foreach ($attempt['candidates'] as $candidate) {
            $scoreText = $candidate['score'] !== null ? ', score ' . $candidate['score'] : '';
            $selectedText = $candidate['selected'] ? ' — выбран' : '';
            $steps[] = "Кандидат {$candidate['date']} ({$candidate['weekday']}) {$candidate['start_local']}–{$candidate['end_local']}, блок {$candidate['effective_size']}{$scoreText}{$selectedText}.";

            if ($candidate['selected']) {
                $selected = $candidate;
            }
        }

        if ($selected !== null) {
            $rule = $attempt['scoring']
                ? 'с максимальным score (при равенстве — более ранний)'
                : 'первый допустимый';

            $steps[] = "Итог попытки: выбран вариант {$selected['date']} {$selected['start_local']}–{$selected['end_local']} ({$rule}).";
        } else {
            $steps[] = 'Итог попытки: подходящих вариантов нет.';
        }

        return $steps;
    }

    /**
     * @param list<int> $lessons
     */
    private function formatLessonRange(array $lessons): string
    {
        if ($lessons === []) {
            return '—';
        }

        sort($lessons, SORT_NUMERIC);
        $parts = [];
        $start = $lessons[0];
        $previous = $lessons[0];

        foreach (array_slice($lessons, 1) as $lesson) {
            if ($lesson === $previous + 1) {
                $previous = $lesson;
                continue;
            }

            $parts[] = $start === $previous ? "№{$start}" : "№{$start}–{$previous}";
            $start = $lesson;
            $previous = $lesson;
        }

        $parts[] = $start === $previous ? "№{$start}" : "№{$start}–{$previous}";

        return implode(', ', $parts);
    }

    /**
     * @param list<array{lesson_number: int, start_local: string, end_local: string, start: string, end: string}> $manualStarts
     */
    private function formatManualStarts(array $manualStarts): string
    {
        return implode(
            '; ',
            array_map(
                static fn (array $manual): string => "№{$manual['lesson_number']} — {$manual['start_local']}–{$manual['end_local']}",
                $manualStarts,
            ),
        );
    }
}
