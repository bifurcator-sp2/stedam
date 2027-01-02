<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\Enums;

/**
 * Качественная оценка сложности курса. Используется в estimate и в UI.
 */
enum CourseImportDifficulty: string
{
    case Easy = 'easy';
    case Medium = 'medium';
    case Hard = 'hard';

    public static function fromScore(int $score): self
    {
        return match (true) {
            $score <= 2 => self::Easy,
            $score === 3 => self::Medium,
            default => self::Hard,
        };
    }

    public function defaultScore(): int
    {
        return match ($this) {
            self::Easy => 2,
            self::Medium => 3,
            self::Hard => 4,
        };
    }
}
