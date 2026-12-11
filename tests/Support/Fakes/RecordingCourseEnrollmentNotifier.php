<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\Course\Ports\CourseEnrollmentNotifierInterface;
use App\Domain\Course\Entities\Course;
use App\Domain\Course\ValueObjects\UserId;

/**
 * Запоминает вызовы уведомлений вместо отправки — для тестов Application-слоя.
 */
final class RecordingCourseEnrollmentNotifier implements CourseEnrollmentNotifierInterface
{
    /** @var list<array{course: Course, studentId: UserId, teacherId: UserId}> */
    public array $assigned = [];

    /** @var list<array{course: Course, studentId: UserId, teacherId: UserId}> */
    public array $removed = [];

    public function assigned(Course $course, UserId $studentId, UserId $teacherId): void
    {
        $this->assigned[] = [
            'course' => $course,
            'studentId' => $studentId,
            'teacherId' => $teacherId,
        ];
    }

    public function removed(Course $course, UserId $studentId, UserId $teacherId): void
    {
        $this->removed[] = [
            'course' => $course,
            'studentId' => $studentId,
            'teacherId' => $teacherId,
        ];
    }
}
