<?php

declare(strict_types=1);

use App\Application\Learn\Ports\LearnRepositoryInterface;
use App\Domain\Learn\Entities\Learn as LearnEntity;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\ValueObjects\Grade;
use App\Domain\Learn\ValueObjects\LearnAnswers;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\SnapshotHash;
use App\Domain\Learn\ValueObjects\UserId;
use App\Models\Learn as LearnModel;
use App\Models\Lesson as LessonModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Save() любого доменного изменения не должен затирать learns.answers.
 *
 * Ранее домен гидратировал штрихи как {index, file: null}, и save()
 * (например, оценка учителем) затирал штрихи ученика.
 */
function apRepo(): LearnRepositoryInterface
{
    return app(LearnRepositoryInterface::class);
}

function apUser(string $name): User
{
    return User::query()->create([
        'name' => $name,
        'email' => $name . uniqid() . '@example.com',
        'password' => bcrypt('secret'),
    ]);
}

function apLesson(int $authorId): LessonModel
{
    return LessonModel::query()->create([
        'user_id' => $authorId,
        'title' => 'Урок',
        'locale' => 'ru',
    ]);
}

it('оценка прохождения не обнуляет штрихи в learns.answers', function () {
    $author = apUser('author');
    $lesson = apLesson($author->id);
    $student = apUser('student');

    $learn = LearnEntity::startNow(
        userId: new UserId($student->id),
        lessonId: new LessonId($lesson->id),
        snapshot: SnapshotHash::fromContent('lesson'),
        questions: domainQuestions(1, 2),
        now: new DateTimeImmutable('2025-01-01 12:00:00 UTC'),
    )->withId(apRepo()->reserveId());
    apRepo()->insert($learn);

    // Как лежит в БД: штрихи блоков 1 и 2 (как их пишет клиент).
    $strokes1 = [
        'index'      => 1,
        'strokes'    => [['points' => [[1, 2], [3, 4]]]],
        'whiteboard_width' => 854,
        'whiteboard_height' => 314,
    ];
    $strokes2 = [
        'index'      => 2,
        'strokes'    => [['points' => [[5, 6], [7, 8]]]],
        'whiteboard_width' => 854,
        'whiteboard_height' => 314,
    ];
    LearnModel::query()->whereKey($learn->id()->value)->update([
        'answers' => json_encode([$strokes1, $strokes2]),
    ]);

    // Учитель оценивает (save через доменную сущность, как в GradeLearnAction).
    $loaded = apRepo()->getById($learn->id());
    $loaded->markDone(LearnAnswers::empty(), new DateTimeImmutable('2025-01-02 10:00:00 UTC'));
    $loaded = apRepo()->save($loaded);

    $loaded->markGraded(new Grade(0.85), new UserId($author->id), new DateTimeImmutable('2025-01-03 10:00:00 UTC'));
    apRepo()->save($loaded);

    $fresh = LearnModel::query()->findOrFail($learn->id()->value);

    expect($fresh->status)->toBe(LearnStatus::Graded)
        ->and($fresh->answers)->toBe([$strokes1, $strokes2])
        ->and($fresh->latestGrade?->grade)->toBe(0.85);
});
