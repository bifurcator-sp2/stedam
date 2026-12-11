<?php

declare(strict_types=1);

use App\Enums\NotificationType;
use App\Models\User;
use App\Notifications\Courses\CourseAssignmentNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function courseNotifUser(string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);

    /** @var User $user */
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function courseNotifCourse(User $teacher, string $title = 'Основы Python'): int
{
    Sanctum::actingAs($teacher);

    return test()->postJson('/api/courses', [
        'title' => $title,
        'description' => 'Курс для 8 класса',
        'locale' => 'ru',
        'threshold_multipler' => 1.0,
        'time_gap_multipler' => 1.0,
    ])->assertCreated()->json('id');
}

it('уведомляет ученика о записи на курс с расшифровкой токенов', function () {
    Notification::fake();

    $teacher = courseNotifUser('teacher');
    $teacher->userData()->create(['first_name' => 'Иван', 'last_name' => 'Петров']);
    $student = courseNotifUser('student');

    $courseId = courseNotifCourse($teacher);

    Sanctum::actingAs($teacher);
    $this->postJson("/api/courses/{$courseId}/assignments", ['students' => [$student->id]])
        ->assertCreated();

    Notification::assertSentTo(
        $student,
        CourseAssignmentNotification::class,
        function (CourseAssignmentNotification $notification) use ($student, $teacher, $courseId): bool {
            return $notification->payload['title'] === 'Вы записаны на курс'
                && $notification->payload['text'] === 'Преподаватель $user записал Вас на курс $course.'
                // $user — как в остальных уведомлениях: id + ФИО.
                && $notification->payload['user'] === [
                    'id' => $teacher->id,
                    'name' => $teacher->getFullName(),
                ]
                // $course — специальный метод: id + title для ссылки на курс.
                && $notification->payload['course'] === [
                    'id' => $courseId,
                    'title' => 'Основы Python',
                ]
                && $notification->via($student) === ['database'];
        },
    );

    Notification::assertNotSentTo($teacher, CourseAssignmentNotification::class);

    // Класс зарегистрирован в реестре типов и имеет перевод.
    app()->setLocale('ru');

    expect(NotificationType::shortNameOf(CourseAssignmentNotification::class))->toBe('CourseAssignment')
        ->and(NotificationType::labels()['CourseAssignment'])->toBe('Запись на курс');
});

it('уведомляет ученика о снятии с курса с расшифровкой токенов', function () {
    Notification::fake();

    $teacher = courseNotifUser('teacher');
    $teacher->userData()->create(['first_name' => 'Иван', 'last_name' => 'Петров']);
    $student = courseNotifUser('student');

    $courseId = courseNotifCourse($teacher);

    Sanctum::actingAs($teacher);
    $this->postJson("/api/courses/{$courseId}/assignments", ['students' => [$student->id]])
        ->assertCreated();

    $this->deleteJson("/api/courses/{$courseId}/assignments/{$student->id}")->assertNoContent();

    Notification::assertSentTo(
        $student,
        CourseAssignmentNotification::class,
        function (CourseAssignmentNotification $notification) use ($teacher, $courseId): bool {
            return $notification->payload['title'] === 'Вы сняты с курса'
                && $notification->payload['text'] === 'Преподаватель $user снял Вас с курса $course.'
                && $notification->payload['user'] === [
                    'id' => $teacher->id,
                    'name' => $teacher->getFullName(),
                ]
                && $notification->payload['course'] === [
                    'id' => $courseId,
                    'title' => 'Основы Python',
                ];
        },
    );
});
