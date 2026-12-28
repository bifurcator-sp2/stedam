<?php

declare(strict_types=1);

use App\Application\Scheduling\Ports\StudentEnrollmentNotifierInterface;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Models\Course as CourseModel;
use App\Models\User;
use App\Notifications\Scheduling\ScheduleNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function enrollmentNotifierPlan(User $owner, CourseModel $course): PlaneSchedule
{
    $now = new DateTimeImmutable('2026-12-28 10:00:00 UTC');

    return PlaneSchedule::restore(
        id: new PlaneScheduleId(1),
        userId: new UserId($owner->id),
        teacherId: null,
        dateFrom: $now,
        duration: 1,
        dateTo: $now->modify('+1 hour'),
        object: PlanObject::course($course->id),
        learnDomainId: new LearnDomainId(1),
        rules: PlanRules::none(),
        createdAt: $now,
        updatedAt: $now,
    );
}

function enrollmentNotifierCourse(): CourseModel
{
    return CourseModel::query()->create([
        'title' => 'Основы Python',
        'description' => 'Описание',
        'locale' => 'ru',
        'next_lesson_threshold' => 0.6,
        'user_id' => null,
    ]);
}

it('самостоятельная запись присылает отдельное уведомление без пользователя-инициатора', function () {
    Notification::fake();

    $student = User::factory()->create(['name' => 'Иван Ученик']);
    $course = enrollmentNotifierCourse();
    $plan = enrollmentNotifierPlan($student, $course);

    app(StudentEnrollmentNotifierInterface::class)->studentEnrolled(
        $plan,
        new UserId($student->id),
        new UserId($student->id),
    );

    Notification::assertSentTo(
        $student,
        ScheduleNotification::class,
        fn (ScheduleNotification $n) => $n->payload['type'] === 'CourseAddedToSchedule'
            && $n->payload['title'] === 'Курс добавлен в расписание'
            && $n->payload['text'] === 'Вы добавили курс $course в свое расписание'
            && $n->payload['course'] === ['id' => $course->id, 'title' => 'Основы Python']
            && ! array_key_exists('user', $n->payload),
    );
});

it('запись другим пользователем присылает уведомление с токеном преподавателя', function () {
    Notification::fake();

    $teacher = User::factory()->create(['name' => 'Пётр Учитель']);
    $student = User::factory()->create(['name' => 'Иван Ученик']);
    $course = enrollmentNotifierCourse();
    $plan = enrollmentNotifierPlan($teacher, $course);

    app(StudentEnrollmentNotifierInterface::class)->studentEnrolled(
        $plan,
        new UserId($student->id),
        new UserId($teacher->id),
    );

    Notification::assertSentTo(
        $student,
        ScheduleNotification::class,
        fn (ScheduleNotification $n) => $n->payload['type'] === 'StudentEnrolled'
            && $n->payload['title'] === 'Вы записаны на курс'
            && $n->payload['text'] === 'Пользователь $user записал Вас $course'
            && $n->payload['user'] === ['id' => $teacher->id, 'name' => 'Пётр Учитель']
            && $n->payload['course'] === ['id' => $course->id, 'title' => 'Основы Python'],
    );
    Notification::assertNotSentTo($teacher, ScheduleNotification::class);
});
