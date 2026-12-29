<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use App\Domain\Lessons\Enums\LessonTypeKind;

/**
 * Урок в составе курса для планирования и последовательной выдачи.
 *
 * kind берётся из справочника lesson_types по коду `lessons.type`.
 */
final readonly class CourseLessonEntry
{
    public function __construct(
        public int $lessonId,
        public LessonTypeKind $kind,
    ) {}

    public function isScheduled(): bool
    {
        return $this->kind->isScheduled();
    }
}
