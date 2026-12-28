<?php

declare(strict_types=1);

namespace App\Domain\RequestedActions\Exceptions;

/**
 * У приглашённого пользователя уже есть связь ученика с этим преподавателем:
 * приглашение бессмысленно. Несёт данные ученика для фронта: в `message` —
 * токен `$user`, в `user` — `{id, name}` для подстановки ссылкой.
 * HTTP-маппинг — 409 (bootstrap/app.php).
 */
final class AlreadyTeacherOfStudentException extends RequestedActionDomainException
{
    public function __construct(
        public readonly int $studentId,
        public readonly string $studentName,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function forStudent(int $studentId, string $studentName): self
    {
        return new self(
            studentId: $studentId,
            studentName: $studentName,
            message: 'Пользователь $user уже является вашим учеником',
        );
    }
}
