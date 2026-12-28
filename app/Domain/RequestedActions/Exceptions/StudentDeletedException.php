<?php

declare(strict_types=1);

namespace App\Domain\RequestedActions\Exceptions;

/**
 * Приглашённый ученик больше не существует (`handle()` не может создать
 * UserRelation).
 *
 * Постоянная ошибка: retry бессмыслен → *→error, error_code `StudentDeleted`.
 */
final class StudentDeletedException extends RequestedActionFatalException
{
    public static function withId(int $studentId): self
    {
        return new self("Student {$studentId} no longer exists");
    }
}
