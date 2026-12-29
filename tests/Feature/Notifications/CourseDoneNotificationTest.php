<?php

declare(strict_types=1);

use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\Events\LearnDone;
use App\Domain\Learn\Events\LearnStatusChanged;
use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\UserId;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Infrastructure\WebPush\WebPushResult;
use App\Infrastructure\WebPush\WebPushTransportInterface;
use App\Listeners\Course\SendCourseDoneNotification;
use App\Listeners\Notifications\SendBrowserPushForDatabaseNotifications;
use App\Models\Course;
use App\Models\CourseTheme;
use App\Models\CourseThemeLesson;
use App\Models\Learn as LearnModel;
use App\Models\LearnDomain;
use App\Models\Lesson;
use App\Models\PlaneSchedule;
use App\Models\User;
use App\Notifications\Courses\CourseDoneNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

final class CdnRecordingTransport implements WebPushTransportInterface
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    public function send(array $subscription, array $payload): WebPushResult
    {
        $this->sent[] = $payload;

        return WebPushResult::success(201);
    }
}

function cdnUserWithRole(string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);

    /** @var User $user */
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function cdnLesson(User $author, string $title): Lesson
{
    $lesson = new Lesson;
    $lesson->user_id = $author->id;
    $lesson->title = $title;
    $lesson->locale = 'ru';
    $lesson->published = true;
    $lesson->save();

    return $lesson;
}

/**
 * @return array{course: Course, domain: LearnDomain, plan: PlaneSchedule, lessons: list<Lesson>, learns: list<LearnModel>}
 */
function cdnCourseScene(User $teacher, User $student, int $lessonCount = 2): array
{
    $course = Course::query()->create([
        'user_id' => $teacher->id,
        'title' => 'Основы Python',
        'description' => '',
        'locale' => 'ru',
        'next_lesson_threshold' => 1.0,
        'published' => true,
    ]);

    // Назначение роли teacher могло автоматически создать group.teacher-домен.
    $domain = LearnDomain::query()->firstOrCreate(
        ['user_id' => $teacher->id, 'type' => DomainType::GroupTeacher],
        [
            'timezone' => 'Europe/Moscow',
            'title' => 'Домен курса',
            'description' => '',
        ],
    );

    $plan = PlaneSchedule::query()->create([
        'user_id' => $teacher->id,
        'teacher_id' => $teacher->id,
        'date_from' => now()->subDay(),
        'duration' => 1,
        'date_to' => now()->addMonth(),
        'object' => 'course',
        'object_id' => $course->id,
        'learn_domain_id' => $domain->id,
        'rules' => [],
    ]);

    $theme = CourseTheme::query()->create([
        'course_id' => $course->id,
        'title' => 'Тема 1',
        'order' => 1,
    ]);

    $lessons = [];
    $learns = [];

    for ($index = 1; $index <= $lessonCount; $index++) {
        $lesson = cdnLesson($teacher, "Урок {$index}");
        $lessons[] = $lesson;

        CourseThemeLesson::query()->create([
            'theme_id' => $theme->id,
            'lesson_id' => $lesson->id,
            'order' => $index,
        ]);

        $learns[] = LearnModel::query()->create([
            'user_id' => $student->id,
            'lesson_id' => $lesson->id,
            'learn_domain_id' => $domain->id,
            'plane_schedule_id' => $plan->id,
            'lesson_snapshot' => str_repeat('a', 64),
            'status' => LearnStatus::InProgress,
            'status_date' => now(),
            'answers' => [],
            'questions' => [],
        ]);
    }

    return [
        'course' => $course,
        'domain' => $domain,
        'plan' => $plan,
        'lessons' => $lessons,
        'learns' => $learns,
    ];
}

function cdnRegisterListeners(): void
{
    // Под artisan test провайдер мог зарегистрировать слушатели дважды —
    // оставляем ровно по одной регистрации на каждое событие.
    Event::forget(LearnStatusChanged::class);
    Event::forget(LearnDone::class);
    Event::listen(LearnStatusChanged::class, SendCourseDoneNotification::class);
    Event::listen(LearnDone::class, SendCourseDoneNotification::class);

    Event::forget(NotificationSent::class);
    Event::listen(NotificationSent::class, SendBrowserPushForDatabaseNotifications::class);
}

it('шлёт CourseDone только после прохождения последнего урока курса', function (): void {
    cdnRegisterListeners();

    $teacher = cdnUserWithRole('teacher');
    $student = cdnUserWithRole('student');
    $scene = cdnCourseScene($teacher, $student, 2);

    $student->pushSubscriptions()->create([
        'endpoint' => 'https://fcm.googleapis.com/wp/course-done',
        'public_key' => 'p256dh',
        'auth_token' => 'auth',
        'content_encoding' => 'aes128gcm',
    ]);

    $transport = new CdnRecordingTransport;
    $this->app->instance(WebPushTransportInterface::class, $transport);

    Sanctum::actingAs($student);

    // Первый (не последний) урок курса: CourseDone ещё не положен.
    $this->postJson('/api/learns/'.$scene['learns'][0]->id.'/done');

    expect($student->notifications()->count())->toBe(0)
        ->and($transport->sent)->toBeEmpty();

    // Последний урок курса: все уроки в done → уведомление и push CourseDone.
    $this->postJson('/api/learns/'.$scene['learns'][1]->id.'/done');

    expect($student->notifications()->count())->toBe(1);

    /** @var DatabaseNotification $notification */
    $notification = $student->notifications()->first();

    expect($notification->type)->toBe(CourseDoneNotification::class)
        ->and($notification->data['title'])->toBe('Курс пройден')
        ->and($notification->data['text'])->toBe('Вы прошли курс $course в домене $domain')
        ->and($notification->data['course'])->toEqual([
            'id' => $scene['course']->id,
            'title' => 'Основы Python',
        ])
        ->and($notification->data['domain'])->toEqual([
            'id' => $scene['domain']->id,
            'title' => $scene['domain']->title,
        ]);

    // API отдаёт короткое имя типа CourseDone и его перевод.
    $this->getJson('/api/notifications')
        ->assertOk()
        ->assertJsonPath('data.0.type', 'CourseDone')
        ->assertJsonPath('types.CourseDone', __('notifications.types.CourseDone'));

    $push = collect($transport->sent)->firstWhere('type', 'CourseDone');

    expect($push)->not->toBeNull()
        ->and($push['data']['course'])->toEqual([
            'id' => $scene['course']->id,
            'title' => 'Основы Python',
        ])
        ->and($push['data']['domain'])->toEqual([
            'id' => $scene['domain']->id,
            'title' => $scene['domain']->title,
        ]);
});

it('CourseDone уходит по всем доступным каналам уведомления', function (): void {
    $student = cdnUserWithRole('student');

    $notification = CourseDoneNotification::forTokens(
        course: ['id' => 10, 'title' => 'Курс'],
        domain: ['id' => 20, 'title' => 'Домен'],
    );

    expect($notification->via($student))->toBe(['database', 'mail'])
        ->and($notification->toWebPush($student)['type'])->toBe('CourseDone');
});

it('не шлёт CourseDone, если в курсе есть непройденный урок', function (): void {
    cdnRegisterListeners();

    $teacher = cdnUserWithRole('teacher');
    $student = cdnUserWithRole('student');
    $scene = cdnCourseScene($teacher, $student, 2);

    // Второй урок уже done, но первый — ещё нет.
    $scene['learns'][1]->update(['status' => LearnStatus::Done]);

    Event::dispatch(new LearnDone(
        learnId: new LearnId($scene['learns'][1]->id),
        lessonId: new LessonId($scene['lessons'][1]->id),
        studentId: new UserId($student->id),
    ));

    expect($student->notifications()->count())->toBe(0);
});
