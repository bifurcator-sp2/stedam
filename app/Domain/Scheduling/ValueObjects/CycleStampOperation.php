<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

/**
 * Операция ручной правки штампа цикла. Реализуется как операциями
 * cycleOverrides реального домена (CycleOverride), так и операциями
 * виртуальных планов песочницы (SandboxCycleOverride).
 */
interface CycleStampOperation
{
    public function cycleLessonNumber(): int;

    public function cycleAction(): CycleOverrideAction;

    public function cycleFrom(): ?CycleSlot;

    public function cycleTo(): ?CycleSlot;
}
