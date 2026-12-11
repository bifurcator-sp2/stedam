<?php

declare(strict_types=1);

use App\Application\Learn\Context\RelationType;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\Events\LearnCommentsChanged;
use App\Infrastructure\WebPush\WebPushResult;
use App\Infrastructure\WebPush\WebPushTransportInterface;
use App\Listeners\Learn\SendBrowserPushForLearnCommentsChanged;
use App\Models\Learn as LearnModel;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/**
 * Фейковый транспорт: запоминает payload-ы push-сообщений.
 */
final class LearnCommentsRecordingTransport implements WebPushTransportInterface
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    public function send(array $subscription, array $payload): WebPushResult
    {
        $this->sent[] = $payload;

        return WebPushResult::success(201);
    }
}

function lcUserWithRole(string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);

    /** @var User $user */
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function lcRelateTeacherStudent(User $teacher, User $student): void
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

function lcLesson(User $owner): Lesson
{
    $lesson = new Lesson();
    $lesson->user_id = $owner->id;
    $lesson->title = 'Комментарии';
    $lesson->locale = 'ru';
    $lesson->published = true;
    $lesson->save();

    return $lesson;
}

function lcInProgressLearn(User $student, Lesson $lesson): LearnModel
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

function lcSubscribe(User $student): void
{
    $student->pushSubscriptions()->create([
        'endpoint'         => 'https://fcm.googleapis.com/wp/learn-comments',
        'public_key'       => 'p256dh',
        'auth_token'       => 'auth',
        'content_encoding' => 'aes128gcm',
    ]);
}

function lcScene(): array
{
    $teacher = lcUserWithRole('teacher');
    $student = lcUserWithRole('student');
    lcRelateTeacherStudent($teacher, $student);

    $lesson = lcLesson($teacher);
    $learn = lcInProgressLearn($student, $lesson);

    return [$teacher, $student, $lesson, $learn];
}

it('шлёт LessonCommentsChanged только при реальном изменении штрихов', function (): void {
    // Под artisan test провайдер мог зарегистрировать слушатель дважды —
    // оставляем ровно одну регистрацию, чтобы не получить дубль push.
    Event::forget(LearnCommentsChanged::class);
    Event::listen(LearnCommentsChanged::class, SendBrowserPushForLearnCommentsChanged::class);

    [$teacher, $student, $lesson, $learn] = lcScene();
    lcSubscribe($student);

    $transport = new LearnCommentsRecordingTransport();
    $this->app->instance(WebPushTransportInterface::class, $transport);

    Sanctum::actingAs($teacher);

    $comments = [[
        'version' => 1,
        'strokes' => [
            ['id' => 's1', 'points' => [[1.5, 2.5], [3.0, 4.0]]],
        ],
    ]];

    $this->postJson("/api/learns/{$learn->id}/save-comments", [
        'grader_comment' => $comments,
    ])->assertOk();

    expect($transport->sent)->toHaveCount(1);

    $payload = $transport->sent[0];

    expect($payload['type'])->toBe('LessonCommentsChanged:'.$lesson->id)
        ->and($payload['title'])->toBe('LessonCommentsChanged:'.$lesson->id)
        ->and($payload['body'])->toBe('LessonCommentsChanged:'.$lesson->id)
        ->and($payload['data']['lesson_id'])->toBe($lesson->id)
        ->and($payload['data']['learn_id'])->toBe($learn->id);

    // Тот же комментарий, но ключи объектов в другом порядке: PostgreSQL
    // jsonb нормализует порядок ключей, поэтому это НЕ изменение.
    $reordered = [[
        'strokes' => [
            ['points' => [[1.5, 2.5], [3.0, 4.0]], 'id' => 's1'],
        ],
        'version' => 1,
    ]];

    $this->postJson("/api/learns/{$learn->id}/save-comments", [
        'grader_comment' => $reordered,
    ])->assertOk();

    expect($transport->sent)->toHaveCount(1);

    // Реально другой штрих — ещё один push.
    $changed = [[
        'version' => 1,
        'strokes' => [
            ['id' => 's1', 'points' => [[9.0, 9.0]]],
        ],
    ]];

    $this->postJson("/api/learns/{$learn->id}/save-comments", [
        'grader_comment' => $changed,
    ])->assertOk();

    expect($transport->sent)->toHaveCount(2);
});

it('не шлёт push, если у ученика нет подписок', function (): void {
    Event::forget(LearnCommentsChanged::class);
    Event::listen(LearnCommentsChanged::class, SendBrowserPushForLearnCommentsChanged::class);

    [$teacher, , , $learn] = lcScene();

    $transport = new LearnCommentsRecordingTransport();
    $this->app->instance(WebPushTransportInterface::class, $transport);

    Sanctum::actingAs($teacher);

    $this->postJson("/api/learns/{$learn->id}/save-comments", [
        'grader_comment' => [['version' => 1, 'strokes' => []]],
    ])->assertOk();

    expect($transport->sent)->toBeEmpty();
});

it('пустой комментарий и NULL считаются одним состоянием', function (): void {
    Event::forget(LearnCommentsChanged::class);
    Event::listen(LearnCommentsChanged::class, SendBrowserPushForLearnCommentsChanged::class);

    [$teacher, $student, , $learn] = lcScene();
    lcSubscribe($student);

    $transport = new LearnCommentsRecordingTransport();
    $this->app->instance(WebPushTransportInterface::class, $transport);

    Sanctum::actingAs($teacher);

    // [] пишется в БД как NULL и push не порождает: состояние не изменилось.
    $this->postJson("/api/learns/{$learn->id}/save-comments", [
        'grader_comment' => [],
    ])->assertOk();

    expect($transport->sent)->toBeEmpty();
});

it('разрешает учителю сохранять комментарии для done learn', function (): void {
    [$teacher, , , $learn] = lcScene();

    // Ученик уже отправил работу на проверку — учитель открыл её для оценки.
    $learn->update(['status' => LearnStatus::Done]);

    Sanctum::actingAs($teacher);

    $comments = [[
        'version' => 1,
        'strokes' => [['id' => 's1', 'points' => [[1.0, 2.0]]]],
    ]];

    $this->postJson("/api/learns/{$learn->id}/save-comments", [
        'grader_comment' => $comments,
    ])->assertOk();

    $stored = json_decode(
        (string) DB::table('learns')->where('id', $learn->id)->value('grader_comment'),
        true,
    );

    expect($stored[0]['version'])->toBe(1)
        ->and($stored[0]['strokes'][0]['id'])->toBe('s1')
        ->and(DB::table('learns')->where('id', $learn->id)->value('status'))->toBe(LearnStatus::Done->value);
});

it('разрешает учителю сохранять комментарии для graded learn', function (): void {
    [$teacher, , , $learn] = lcScene();

    // graded-прохождение обязано иметь строку оценки (reconstitute).
    $learn->grades()->create(['grade' => 0.5]);
    $learn->update(['status' => LearnStatus::Graded]);

    Sanctum::actingAs($teacher);

    $this->postJson("/api/learns/{$learn->id}/save-comments", [
        'grader_comment' => [['version' => 1, 'strokes' => [['id' => 's2', 'points' => [[3.0, 4.0]]]]]],
    ])->assertOk();

    $stored = json_decode(
        (string) DB::table('learns')->where('id', $learn->id)->value('grader_comment'),
        true,
    );

    expect($stored[0]['strokes'][0]['id'])->toBe('s2');
});

it('запрещает комментарии до начала прохождения', function (): void {
    [$teacher, , , $learn] = lcScene();

    $learn->update(['status' => LearnStatus::Created]);

    Sanctum::actingAs($teacher);

    $this->postJson("/api/learns/{$learn->id}/save-comments", [
        'grader_comment' => [['version' => 1, 'strokes' => []]],
    ])->assertForbidden();
});
