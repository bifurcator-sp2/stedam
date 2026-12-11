<?php

declare(strict_types=1);

namespace App\Infrastructure\Course\Notifications;

use App\Application\Course\Ports\CourseEnrollmentNotifierInterface;
use App\Domain\Course\Entities\Course;
use App\Domain\Course\ValueObjects\UserId;
use App\Models\User;
use App\Notifications\Courses\CourseAssignmentNotification;
use Illuminate\Support\Facades\Log;

/**
 * Laravel-реализация уведомлений о записи на курс.
 *
 * Application-слой передаёт доменный `Course` (id + title) и участников;
 * здесь — чтение моделей (ФИО преподавателя) и отправка database-уведомления.
 * Тексты и расшифровки токенов — в CourseAssignmentNotification.
 */
final readonly class CourseEnrollmentNotifier implements CourseEnrollmentNotifierInterface
{
    public function assigned(Course $course, UserId $studentId, UserId $teacherId): void
    {
        $this->send($course, $studentId, $teacherId, assigned: true);
    }

    public function removed(Course $course, UserId $studentId, UserId $teacherId): void
    {
        $this->send($course, $studentId, $teacherId, assigned: false);
    }

    private function send(Course $course, UserId $studentId, UserId $teacherId, bool $assigned): void
    {
        $student = User::query()->find($studentId->value);

        // Ученик мог быть удалён между назначением и отправкой — уведомлять
        // некого, операция при этом не должна падать.
        if ($student === null) {
            return;
        }

        $teacher = User::query()->with('userData')->find($teacherId->value);

        if ($teacher === null) {
            Log::warning('Course enrollment notification: teacher not found', [
                'courseId' => $course->id()?->value,
                'studentId' => $studentId->value,
                'teacherId' => $teacherId->value,
            ]);

            return;
        }

        $student->notify(
            $assigned
                ? CourseAssignmentNotification::assigned($course, $teacher)
                : CourseAssignmentNotification::removed($course, $teacher),
        );
    }
}
