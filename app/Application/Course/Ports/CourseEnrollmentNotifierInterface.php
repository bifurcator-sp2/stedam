<?php

declare(strict_types=1);

namespace App\Application\Course\Ports;

use App\Domain\Course\Entities\Course;
use App\Domain\Course\ValueObjects\UserId;

/**
 * Уведомления ученику об изменении его записи на курс.
 *
 * Порт Application-слоя: Action знает только «кого и о чём уведомить», а
 * выбор каналов, текстов и расшифровка токенов $user/$course — в
 * Infrastructure (Laravel notifications).
 */
interface CourseEnrollmentNotifierInterface
{
    /**
     * «Преподаватель $user записал Вас на курс $course».
     */
    public function assigned(Course $course, UserId $studentId, UserId $teacherId): void;

    /**
     * «Преподаватель $user снял Вас с курса $course».
     */
    public function removed(Course $course, UserId $studentId, UserId $teacherId): void;
}
