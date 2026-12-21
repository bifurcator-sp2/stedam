<?php

declare(strict_types=1);

use App\Application\Learn\Context\RelationType;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\Events\LearnGraded;
use App\Infrastructure\WebPush\WebPushResult;
use App\Infrastructure\WebPush\WebPushTransportInterface;
use App\Listeners\Learn\SendStudentGradedLearnNotification;
use App\Models\Learn as LearnModel;
use App\Models\Lesson;
use App\Models\User;
use App\Notifications\Learn\StudentGradedLearnNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/**
 * Фейковый транспорт: запоминает payload-ы push-сообщений.
 */
final class GradedLearnRecordingTransport implements WebPushTransportInterface
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    public function send(array $subscription, array $payload): WebPushResult
    {
        $this->sent[] = $payload;

        return WebPushResult::success(201);
    }
}

function sgnUserWithRole(string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);

    /** @var User $user */
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function sgnRelateTeacherStudent(User $teacher, User $student): void
{
    DB::table('user_relations')->insert([
        'parent_user_id' => $teacher->id,
        'child_user_id'  => $student->id,
        'relation'       => RelationType::Teacher->value,
        'active_from'    => null,
        'active_to'      => null,
        'created_at'     => now(),
        'updated_at'     => now(),
    ]);
}

function sgnLesson(User $author): Lesson
{
    $lesson = new Lesson();
    $lesson->user_id = $author->id;
    $lesson->title = 'Контрольная работа';
    $lesson->locale = 'ru';
    $lesson->published = true;
    $lesson->save();

    return $lesson;
}

function sgnDoneLearn(User $student, Lesson $lesson): LearnModel
{
    return LearnModel::query()->create([
        'user_id'         => $student->id,
        'lesson_id'       => $lesson->id,
        'lesson_snapshot' => str_repeat('a', 64),
        'status'          => LearnStatus::Done,
        'status_date'     => now(),
        'answers'         => [],
        'questions'       => [],
    ]);
}

function sgnSubscribe(User $user): void
{
    $user->pushSubscriptions()->create([
        'endpoint'         => 'https://fcm.googleapis.com/wp/student-graded',
        'public_key'       => 'p256dh',
        'auth_token'       => 'auth',
        'content_encoding' => 'aes128gcm',
    ]);
}

/**
 * @return array{0: User, 1: User, 2: Lesson, 3: LearnModel}
 */
function sgnScene(): array
{
    $teacher = sgnUserWithRole('teacher');
    $student = sgnUserWithRole('student');
    sgnRelateTeacherStudent($teacher, $student);

    $lesson = sgnLesson($teacher);
    $learn = sgnDoneLearn($student, $lesson);

    return [$teacher, $student, $lesson, $learn];
}

function sgnRegisterListener(): void
{
    // Под artisan test провайдер мог зарегистрировать слушатель дважды.
    Event::forget(LearnGraded::class);
    Event::listen(LearnGraded::class, SendStudentGradedLearnNotification::class);
}

it('создаёт db-уведомление studentGradedLearn ученику при выставлении оценки', function (): void {
    sgnRegisterListener();

    [$teacher, $student, $lesson, $learn] = sgnScene();
    sgnSubscribe($student);

    $transport = new GradedLearnRecordingTransport();
    $this->app->instance(WebPushTransportInterface::class, $transport);

    Sanctum::actingAs($teacher);

    $this->postJson("/api/learns/{$learn->id}/grade", [
        'grade' => 0.85,
    ])->assertOk();

    expect($student->notifications()->count())->toBe(1)
        ->and($teacher->notifications()->count())->toBe(0);

    /** @var \Illuminate\Notifications\DatabaseNotification $notification */
    $notification = $student->notifications()->first();

    expect($notification->type)->toBe(StudentGradedLearnNotification::class)
        ->and($notification->data['title'])->toBe('Вы получили отметку')
        ->and($notification->data['text'])
        ->toBe('Вы получили отметку $grade за $learn от преподавателя $user')
        ->and($notification->data['learn_id'])->toBe($learn->id)
        ->and($notification->data['learn'])->toEqual([
            'id' => $learn->id,
            'lesson_id' => $lesson->id,
            'title' => 'Контрольная работа',
        ])
        ->and($notification->data['user'])->toEqual([
            'id' => $teacher->id,
            'name' => $teacher->getFullName(),
        ])
        ->and((float) $notification->data['grade'])->toBe(0.85);

    // API отдаёт короткое имя типа и перевод в справочнике types.
    Sanctum::actingAs($student);

    $this->getJson('/api/notifications')
        ->assertOk()
        ->assertJsonPath('data.0.type', 'studentGradedLearn')
        ->assertJsonPath('types.studentGradedLearn', __('notifications.types.studentGradedLearn'));

    // Авто-push по database-уведомлению.
    $types = array_map(
        static fn (array $payload): string => (string) ($payload['type'] ?? ''),
        $transport->sent,
    );

    expect($types)->toContain('NewNotifications');
});

it('создаёт db-уведомление даже без push-подписок ученика', function (): void {
    sgnRegisterListener();

    [$teacher, $student, , $learn] = sgnScene();

    $transport = new GradedLearnRecordingTransport();
    $this->app->instance(WebPushTransportInterface::class, $transport);

    Sanctum::actingAs($teacher);

    $this->postJson("/api/learns/{$learn->id}/grade", [
        'grade' => 1.0,
    ])->assertOk();

    expect($student->notifications()->count())->toBe(1)
        ->and($transport->sent)->toBeEmpty();
});
