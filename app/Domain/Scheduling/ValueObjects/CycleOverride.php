<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Одна ручная правка n-недельного штампа периодичного домена
 * (learn_domains.rules.cycleOverrides).
 *
 * Хранит курс (course_id), план (plane_schedule_id) и номер урока, а также
 * слоты «откуда» и «куда». Формат намеренно избыточен, чтобы по записи было
 * понятно, что именно и откуда перенесено:
 *
 *   move   — from и to заданы;
 *   remove — from задан, to = null;
 *   add    — from = null, to задан.
 *
 * Номер урока — 1-based позиция в штампе (для первого цикла она совпадает с
 * порядковым номером урока курса). Для add это позиция, в которую
 * вставляется новый слот.
 */
final readonly class CycleOverride implements CycleStampOperation
{
    public function __construct(
        public int $planeScheduleId,
        public int $courseId,
        public int $lessonNumber,
        public CycleOverrideAction $action,
        public ?CycleSlot $from,
        public ?CycleSlot $to,
    ) {
        if ($planeScheduleId < 1) {
            throw new InvalidScheduleConstraint('cycle override plane_schedule_id must be positive');
        }
        if ($courseId < 1) {
            throw new InvalidScheduleConstraint('cycle override course_id must be positive');
        }
        if ($lessonNumber < 1) {
            throw new InvalidScheduleConstraint('cycle override lesson_number must be positive');
        }

        $valid = match ($action) {
            CycleOverrideAction::Move => $from !== null && $to !== null,
            CycleOverrideAction::Remove => $from !== null && $to === null,
            CycleOverrideAction::Add => $from === null && $to !== null,
        };

        if (! $valid) {
            throw new InvalidScheduleConstraint(
                'cycle override slots do not match its action (move: from+to, remove: from, add: to)'
            );
        }
    }

    public static function fromArray(mixed $data): self
    {
        if (! is_array($data)) {
            throw new InvalidScheduleConstraint('cycle override must be an object');
        }

        TimeWindow::assertKnownKeys($data, [
            'plane_schedule_id',
            'course_id',
            'lesson_number',
            'action',
            'from',
            'to',
        ]);

        $planeScheduleId = $data['plane_schedule_id'] ?? null;
        if (! is_int($planeScheduleId) || $planeScheduleId < 1) {
            throw new InvalidScheduleConstraint('cycle override plane_schedule_id must be a positive integer');
        }

        $courseId = $data['course_id'] ?? null;
        if (! is_int($courseId) || $courseId < 1) {
            throw new InvalidScheduleConstraint('cycle override course_id must be a positive integer');
        }

        $lessonNumber = $data['lesson_number'] ?? null;
        if (! is_int($lessonNumber) || $lessonNumber < 1) {
            throw new InvalidScheduleConstraint('cycle override lesson_number must be a positive integer');
        }

        $actionValue = $data['action'] ?? null;
        $action = is_string($actionValue) ? CycleOverrideAction::tryFrom($actionValue) : null;
        if ($action === null) {
            throw new InvalidScheduleConstraint('cycle override action must be move, remove or add');
        }

        $from = array_key_exists('from', $data) && $data['from'] !== null
            ? CycleSlot::fromArray($data['from'])
            : null;
        $to = array_key_exists('to', $data) && $data['to'] !== null
            ? CycleSlot::fromArray($data['to'])
            : null;

        return new self($planeScheduleId, $courseId, $lessonNumber, $action, $from, $to);
    }

    public function cycleLessonNumber(): int
    {
        return $this->lessonNumber;
    }

    public function cycleAction(): CycleOverrideAction
    {
        return $this->action;
    }

    public function cycleFrom(): ?CycleSlot
    {
        return $this->from;
    }

    public function cycleTo(): ?CycleSlot
    {
        return $this->to;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'plane_schedule_id' => $this->planeScheduleId,
            'course_id' => $this->courseId,
            'lesson_number' => $this->lessonNumber,
            'action' => $this->action->value,
            'from' => $this->from?->toArray(),
            'to' => $this->to?->toArray(),
        ];
    }
}
