<?php

declare(strict_types=1);

use App\Application\Learn\Context\RelationType;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\Events\LearnDone;
use App\Domain\Learn\Events\LearnSaved;
use App\Infrastructure\WebPush\WebPushResult;
use App\Infrastructure\WebPush\WebPushTransportInterface;
use App\Listeners\Learn\SendBrowserPushForLearnStudentActivity;
use App\Listeners\Learn\SendStudentDoneLearnNotification;
use App\Models\Learn as LearnModel;
use App\Models\Lesson;
use App\Models\User;
use App\Notifications\Learn\StudentDoneLearnNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/**
 * Фейковый транспорт: запоминает payload-ы push-сообщений.
 */
final class LearnActivityRecordingTransport implements WebPushTransportInterface
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    public function send(array $subscription, array $payload): WebPushResult
    {
        $this->sent[] = $payload;

        return WebPushResult::success(201);
    }
}

function lspUserWithRole(string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);

    /** @var User $user */
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function lspRelateTeacherStudent(User $teacher, User $student): void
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

function lspLesson(User $author): Lesson
{
    $lesson = new Lesson();
    $lesson->user_id = $author->id;
    $lesson->title = 'Урок';
    $lesson->locale = 'ru';
    $lesson->published = true;
    $lesson->save();

    return $lesson;
}

function lspInProgressLearn(User $student, Lesson $lesson): LearnModel
{
    return LearnModel::query()->create([
        'user_id'         => $student->id,
        'lesson_id'       => $lesson->id,
        'lesson_snapshot' => str_repeat('a', 64),
        'status'          => LearnStatus::InProgress,
        'status_date'     => now(),
        'answers'         => [],
        'questions'       => [],
    ]);
}

function lspSubscribe(User $user): void
{
    $user->pushSubscriptions()->create([
        'endpoint'         => 'https://fcm.googleapis.com/wp/learn-activity',
        'public_key'       => 'p256dh',
        'auth_token'       => 'auth',
        'content_encoding' => 'aes128gcm',
    ]);
}

/**
 * @return array{0: User, 1: User, 2: Lesson, 3: LearnModel}
 */
function lspScene(): array
{
    $teacher = lspUserWithRole('teacher');
    $student = lspUserWithRole('student');
    lspRelateTeacherStudent($teacher, $student);

    $lesson = lspLesson($teacher);
    $learn = lspInProgressLearn($student, $lesson);

    return [$teacher, $student, $lesson, $learn];
}

function lspRegisterListener(): void
{
    // Под artisan test провайдер мог зарегистрировать слушатели дважды —
    // оставляем ровно по одной регистрации, чтобы не получить дубль push.
    Event::forget(LearnSaved::class);
    Event::forget(LearnDone::class);
    Event::listen(LearnSaved::class, SendBrowserPushForLearnStudentActivity::class);
    Event::listen(LearnDone::class, SendBrowserPushForLearnStudentActivity::class);
}

function lspRegisterDoneNotificationListener(): void
{
    lspRegisterListener();

    // AppServiceProvider регистрирует этот слушатель сам; после forget выше
    // добавляем ровно одну регистрацию, чтобы не получить дубль уведомления.
    Event::listen(LearnDone::class, SendStudentDoneLearnNotification::class);
}

it('шлёт учителю learnSaved при сохранении ответов учеником', function (): void {
    lspRegisterListener();

    [$teacher, $student, $lesson, $learn] = lspScene();
    lspSubscribe($teacher);

    $transport = new LearnActivityRecordingTransport();
    $this->app->instance(WebPushTransportInterface::class, $transport);

    Sanctum::actingAs($student);

    $this->patchJson('/api/learn/save', [
        'learn_id' => $learn->id,
        'answers'  => [],
    ])->assertOk();

    expect($transport->sent)->toHaveCount(1);

    $payload = $transport->sent[0];

    expect($payload['type'])->toBe('learnSaved:'.$learn->id)
        ->and($payload['title'])->toBe('learnSaved:'.$learn->id)
        ->and($payload['body'])->toBe('learnSaved:'.$learn->id)
        ->and($payload['data']['learn_id'])->toBe($learn->id)
        ->and($payload['data']['lesson_id'])->toBe($lesson->id)
        ->and($payload['data']['student_id'])->toBe($student->id);
});

it('шлёт учителю learnDone при отправке прохождения на проверку', function (): void {
    lspRegisterListener();

    [$teacher, $student, $lesson, $learn] = lspScene();
    lspSubscribe($teacher);

    $transport = new LearnActivityRecordingTransport();
    $this->app->instance(WebPushTransportInterface::class, $transport);

    Sanctum::actingAs($student);

    // Контроллер уводит на /grade/{learn} через RedirectConflict → 409.
    $response = $this->postJson("/api/learns/{$learn->id}/done");

    expect($response->status())->toBe(409);
    expect($transport->sent)->toHaveCount(1);

    $payload = $transport->sent[0];

    expect($payload['type'])->toBe('learnDone:'.$learn->id)
        ->and($payload['data']['learn_id'])->toBe($learn->id)
        ->and($payload['data']['lesson_id'])->toBe($lesson->id)
        ->and($payload['data']['student_id'])->toBe($student->id);
});

it('не шлёт учителю, если автор урока не учитель ученика', function (): void {
    lspRegisterListener();

    // Автор урока — другой учитель, связи с учеником нет.
    $author = lspUserWithRole('teacher');
    $student = lspUserWithRole('student');
    $lesson = lspLesson($author);
    $learn = lspInProgressLearn($student, $lesson);

    lspSubscribe($author);

    $transport = new LearnActivityRecordingTransport();
    $this->app->instance(WebPushTransportInterface::class, $transport);

    Sanctum::actingAs($student);

    $this->patchJson('/api/learn/save', [
        'learn_id' => $learn->id,
        'answers'  => [],
    ])->assertOk();

    expect($transport->sent)->toBeEmpty();
});

it('не шлёт учителю, если у него нет push-подписок', function (): void {
    lspRegisterListener();

    [, $student, , $learn] = lspScene();

    $transport = new LearnActivityRecordingTransport();
    $this->app->instance(WebPushTransportInterface::class, $transport);

    Sanctum::actingAs($student);

    $this->patchJson('/api/learn/save', [
        'learn_id' => $learn->id,
        'answers'  => [],
    ])->assertOk();

    expect($transport->sent)->toBeEmpty();
});

it('создаёт db-уведомление studentDoneLearn учителю при learnDone', function (): void {
    lspRegisterDoneNotificationListener();

    [$teacher, $student, $lesson, $learn] = lspScene();
    lspSubscribe($teacher);

    $transport = new LearnActivityRecordingTransport();
    $this->app->instance(WebPushTransportInterface::class, $transport);

    Sanctum::actingAs($student);

    // Контроллер уводит на /grade/{learn} через RedirectConflict → 409.
    $response = $this->postJson("/api/learns/{$learn->id}/done");

    expect($response->status())->toBe(409);
    expect($teacher->notifications()->count())->toBe(1);

    /** @var \Illuminate\Notifications\DatabaseNotification $notification */
    $notification = $teacher->notifications()->first();

    expect($notification->type)->toBe(StudentDoneLearnNotification::class)
        ->and($notification->data['title'])->toBe('Ученик завершил урок')
        ->and($notification->data['text'])
        ->toBe('Ваш ученик $user завершил работу над заданием по уроку $lesson')
        ->and($notification->data['learn_id'])->toBe($learn->id)
        ->and($notification->data['user'])->toBe([
            'id' => $student->id,
            'name' => $student->getFullName(),
        ])
        ->and($notification->data['lesson'])->toBe([
            'id' => $lesson->id,
            'title' => 'Урок',
        ]);

    // API отдаёт короткое имя типа и перевод в справочнике types.
    Sanctum::actingAs($teacher);

    $this->getJson('/api/notifications')
        ->assertOk()
        ->assertJsonPath('data.0.type', 'studentDoneLearn')
        ->assertJsonPath('types.studentDoneLearn', __('notifications.types.studentDoneLearn'));

    // Авто-push по database-уведомлению + спец. push learnDone — оба сигнала.
    $types = array_map(
        static fn (array $payload): string => (string) ($payload['type'] ?? ''),
        $transport->sent,
    );

    expect($types)->toContain('learnDone:'.$learn->id)
        ->toContain('NewNotifications');
});

it('не создаёт db-уведомление, если автор урока не учитель ученика', function (): void {
    lspRegisterDoneNotificationListener();

    $author = lspUserWithRole('teacher');
    $student = lspUserWithRole('student');
    $lesson = lspLesson($author);
    $learn = lspInProgressLearn($student, $lesson);

    Sanctum::actingAs($student);

    $this->postJson("/api/learns/{$learn->id}/done");

    expect($author->notifications()->count())->toBe(0);
});

it('создаёт db-уведомление даже без push-подписок учителя', function (): void {
    lspRegisterDoneNotificationListener();

    [$teacher, $student, , $learn] = lspScene();

    $transport = new LearnActivityRecordingTransport();
    $this->app->instance(WebPushTransportInterface::class, $transport);

    Sanctum::actingAs($student);

    $this->postJson("/api/learns/{$learn->id}/done");

    expect($teacher->notifications()->count())->toBe(1)
        ->and($transport->sent)->toBeEmpty();
});
