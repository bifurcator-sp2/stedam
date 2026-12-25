<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\CycleOverrideAction;
use App\Domain\Scheduling\ValueObjects\CycleSlot;
use App\Domain\Scheduling\ValueObjects\CycleStampOperation;
use App\Domain\Scheduling\ValueObjects\TimeWindow;

/**
 * Ручная правка штампа виртуального плана песочницы.
 *
 * В отличие от CycleOverride реального домена, виртуальный план не имеет
 * plane_schedule_id/course_id — он адресуется клиентским plan_key. Правка
 * живёт только в запросе песочницы (virtual_cycle_overrides) и никогда не
 * сохраняется в реальный домен.
 */
final readonly class SandboxCycleOverride implements CycleStampOperation
{
    public function __construct(
        public string $planKey,
        public int $lessonNumber,
        public CycleOverrideAction $action,
        public ?CycleSlot $from,
        public ?CycleSlot $to,
    ) {
        if (trim($planKey) === '') {
            throw new InvalidScheduleConstraint('virtual cycle override plan_key must not be empty');
        }
        if ($lessonNumber < 1) {
            throw new InvalidScheduleConstraint('virtual cycle override lesson_number must be positive');
        }

        $valid = match ($action) {
            CycleOverrideAction::Move => $from !== null && $to !== null,
            CycleOverrideAction::Remove => $from !== null && $to === null,
            CycleOverrideAction::Add => $from === null && $to !== null,
        };

        if (! $valid) {
            throw new InvalidScheduleConstraint(
                'virtual cycle override slots do not match its action (move: from+to, remove: from, add: to)'
            );
        }
    }

    public static function fromArray(mixed $data): self
    {
        if (! is_array($data)) {
            throw new InvalidScheduleConstraint('virtual cycle override must be an object');
        }

        TimeWindow::assertKnownKeys($data, [
            'plan_key',
            'lesson_number',
            'action',
            'from',
            'to',
        ]);

        $planKey = $data['plan_key'] ?? null;
        if (! is_string($planKey) || trim($planKey) === '') {
            throw new InvalidScheduleConstraint('virtual cycle override plan_key must be a non-empty string');
        }

        $lessonNumber = $data['lesson_number'] ?? null;
        if (! is_int($lessonNumber) || $lessonNumber < 1) {
            throw new InvalidScheduleConstraint('virtual cycle override lesson_number must be a positive integer');
        }

        $actionValue = $data['action'] ?? null;
        $action = is_string($actionValue) ? CycleOverrideAction::tryFrom($actionValue) : null;
        if ($action === null) {
            throw new InvalidScheduleConstraint(
                'virtual cycle override action must be move, remove or add'
            );
        }

        $from = array_key_exists('from', $data) && $data['from'] !== null
            ? CycleSlot::fromArray($data['from'])
            : null;
        $to = array_key_exists('to', $data) && $data['to'] !== null
            ? CycleSlot::fromArray($data['to'])
            : null;

        return new self($planKey, $lessonNumber, $action, $from, $to);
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
}
