<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Exceptions;

use RuntimeException;

final class LessonNotAvailable extends RuntimeException
{
    public static function forLesson(int $lessonId): self
    {
        return new self("Lesson {$lessonId} is not published or does not exist");
    }
}
