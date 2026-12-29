<?php

declare(strict_types=1);

use App\Application\Learn\Actions\StartLearnAction;
use App\Application\Learn\Context\ViewerContext;
use App\Application\Learn\Context\ViewerRole;
use App\Application\Learn\DTOs\StartLearnData;
use App\Application\Learn\Exceptions\LearnAccessDenied;
use App\Application\Learn\Exceptions\LessonNotFound;
use App\Domain\Learn\Entities\Learn;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\ValueObjects\Grade;
use App\Domain\Learn\ValueObjects\LearnAnswers;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\ScheduleDate;
use App\Domain\Learn\ValueObjects\SnapshotHash;
use App\Domain\Learn\ValueObjects\UserId;
use App\Domain\Shared\Exceptions\RedirectConflict;
use Tests\Support\Fakes\FakeLearnQuestionsBuilder;
use Tests\Support\Fakes\FakeLearnStartPolicy;
use Tests\Support\Fakes\FakeLessonRepository;
use Tests\Support\Fakes\FakeSnapshotResolver;
use Tests\Support\Fakes\FakeStatusLogger;
use Tests\Support\Fakes\InMemoryLearnRepository;
use Tests\Support\Fakes\StubContextResolver;
use Tests\Support\FrozenClock;

/**
 * Хелпер, собирающий Action со всеми фейками.
 * Возвращает массив: [action, learns, lessons, snapshots, logger, questionsBuilder, policy]
 */
function makeStartLearnAction(
    ?FakeLessonRepository $lessons = null,
    ?FakeSnapshotResolver $snapshots = null,
    ?FakeStatusLogger $logger = null,
    ?StubContextResolver $resolver = null,
    ?FakeLearnQuestionsBuilder $questionsBuilder = null,
    ?FakeLearnStartPolicy $policy = null,
): array {
    $learns = new InMemoryLearnRepository();
    $lessons ??= new FakeLessonRepository();
    $snapshots ??= new FakeSnapshotResolver();
    $logger ??= new FakeStatusLogger();
    $questionsBuilder ??= new FakeLearnQuestionsBuilder();
    $policy ??= new FakeLearnStartPolicy();
    $clock = new FrozenClock(new DateTimeImmutable('2025-01-01 12:00:00 UTC'));

    // Ученик с правом на старт для всех тестовых userId (1 по умолчанию).
    $resolver ??= new StubContextResolver([
        1 => new ViewerContext(
            viewerId: 1,
            roles: [ViewerRole::Student],
            visibleUserIds: [1],
            canGrade: false, canAssign: false, canSchedule: false,
            canCancel: false, canStart: true, canSave: true,
        ),
    ]);

    $action = new StartLearnAction(
        $learns,
        $lessons,
        $snapshots,
        $questionsBuilder,
        $logger,
        $resolver,
        $clock,
        $policy,
    );

    return [$action, $learns, $lessons, $snapshots, $logger, $questionsBuilder, $policy];
}

function seedScheduledLearn(
    InMemoryLearnRepository $learns,
    int $lessonId = 10,
    int $userId = 1,
): Learn {
    return $learns->save(Learn::schedule(
        userId: new UserId($userId),
        lessonId: new LessonId($lessonId),
        scheduleDate: new ScheduleDate(new DateTimeImmutable('2025-01-01 10:00:00 UTC')),
        now: new DateTimeImmutable('2025-01-01 09:00:00 UTC'),
    ));
}

it('starts an existing scheduled learn for a published lesson', function () {
    [$action, $learns, $lessons, , $logger, , $policy] = makeStartLearnAction();
    $lessons->add(10); // урок ID 10, опубликован
    $scheduled = seedScheduledLearn($learns, 10);

    $learn = $action(new StartLearnData(new UserId(1), new LessonId(10)));

    expect($learn->id()->value)->toBe($scheduled->id()->value)
        ->and($learn->status())->toBe(LearnStatus::InProgress)
        ->and($learn->snapshot())->not->toBeNull()
        ->and($learns->getById($learn->id()))->toBe($learn) // сохранён в репозиторий
        ->and($logger->events)->toHaveCount(1)              // лог перехода вызван
        ->and($logger->events[0]['status'])->toBe(LearnStatus::InProgress)
        ->and($logger->events[0]['learnId'])->toBe($learn->id()->value)
        ->and($policy->checked)->toHaveCount(1);
});

it('throws when lesson is not published', function () {
    [$action, $learns, $lessons] = makeStartLearnAction();
    $lessons->add(10, published: false);
    seedScheduledLearn($learns, 10);

    expect(fn () => $action(new StartLearnData(new UserId(1), new LessonId(10))))
        ->toThrow(LessonNotFound::class);
});

it('does not create a learn when the lesson has no scheduled learn', function () {
    [$action, $learns, $lessons] = makeStartLearnAction();
    $lessons->add(10);

    expect(fn () => $action(new StartLearnData(new UserId(1), new LessonId(10))))
        ->toThrow(LearnAccessDenied::class);

    expect($learns->all())->toBe([]);
});

it('does not let the start policy be bypassed', function () {
    [$action, $learns, $lessons, , , , $policy] = makeStartLearnAction();
    $lessons->add(10);
    $scheduled = seedScheduledLearn($learns, 10);
    $policy->assert = static function (): void {
        throw new LearnAccessDenied('Not the next lesson');
    };

    expect(fn () => $action(new StartLearnData(new UserId(1), new LessonId(10))))
        ->toThrow(LearnAccessDenied::class, 'Not the next lesson');

    expect($learns->getById($scheduled->id())->status())->toBe(LearnStatus::Scheduled);
});

it('is idempotent: second start returns existing learn', function () {
    [$action, $learns, $lessons, $snapshots, $logger] = makeStartLearnAction();
    $lessons->add(10);
    seedScheduledLearn($learns, 10);

    $first = $action(new StartLearnData(new UserId(1), new LessonId(10)));
    $second = $action(new StartLearnData(new UserId(1), new LessonId(10)));

    expect($second->id()->value)->toBe($first->id()->value) // тот же learn
    ->and($snapshots->calls)->toBe(1)                   // снапшот не резолвился второй раз
    ->and($logger->events)->toHaveCount(1);             // статус залогирован один раз
});

it('resolves snapshot exactly once per distinct lesson', function () {
    [$action, $learns, $lessons, $snapshots] = makeStartLearnAction();
    $lessons->add(10);
    $lessons->add(20);
    seedScheduledLearn($learns, 10);
    seedScheduledLearn($learns, 20);

    $action(new StartLearnData(new UserId(1), new LessonId(10)));
    $action(new StartLearnData(new UserId(1), new LessonId(20)));

    expect($snapshots->calls)->toBe(2); // для разных уроков — разные снапшоты
});

it('generates unique questions at start', function () {
    [$action, $learns, $lessons, , , $questionsBuilder] = makeStartLearnAction();
    $lessons->add(10);
    seedScheduledLearn($learns, 10);

    $learn = $action(new StartLearnData(new UserId(1), new LessonId(10)));

    expect($questionsBuilder->calls)->toBe(1)
        ->and($learn->questions()->isEmpty())->toBeFalse()
        ->and($learn->questions()->indices())->toBe([1]);
});

it('does not regenerate questions on repeated start (idempotent)', function () {
    [$action, $learns, $lessons, , , $questionsBuilder] = makeStartLearnAction();
    $lessons->add(10);
    seedScheduledLearn($learns, 10);

    $action(new StartLearnData(new UserId(1), new LessonId(10)));
    $action(new StartLearnData(new UserId(1), new LessonId(10)));

    // Задачи не перегенерируются для уже идущего прохождения.
    expect($questionsBuilder->calls)->toBe(1);
});

it('uses the existing learn id as the questions seed', function () {
    [$action, $learns, $lessons, , , $questionsBuilder] = makeStartLearnAction();
    $lessons->add(10);
    $scheduled = seedScheduledLearn($learns, 10);

    $seenSeedLearnId = null;
    $questionsBuilder->withFactory(function (\App\Application\Learn\DTOs\LearnSeed $seed) use (&$seenSeedLearnId) {
        $seenSeedLearnId = $seed->learnId->value;

        return domainQuestions();
    });

    $action(new StartLearnData(new UserId(1), new LessonId(10)));

    expect($seenSeedLearnId)->toBe($scheduled->id()->value);
});

it('redirects to grade page when learn is done but not graded yet', function () {
    [$action, $learns, $lessons] = makeStartLearnAction();
    $lessons->add(10);

    $finished = $learns->insert(Learn::startNow(
        userId: new UserId(1),
        lessonId: new LessonId(10),
        snapshot: new SnapshotHash(str_repeat('a', 64)),
        questions: domainQuestions(),
        now: new DateTimeImmutable('2025-01-01 12:00:00 UTC'),
    )->withId($learns->reserveId()));
    $finished->markDone(LearnAnswers::empty(), new DateTimeImmutable('2025-01-02 12:00:00 UTC'));
    $learns->save($finished);

    try {
        $action(new StartLearnData(new UserId(1), new LessonId(10)));
        $this->fail('Expected RedirectConflict');
    } catch (RedirectConflict $e) {
        expect($e->to)->toBe('/grade/'.$finished->id()->value);
    }
});

it('does not create a new learn when the previous one is already graded', function () {
    [$action, $learns, $lessons] = makeStartLearnAction();
    $lessons->add(10);

    $finished = $learns->insert(Learn::startNow(
        userId: new UserId(1),
        lessonId: new LessonId(10),
        snapshot: new SnapshotHash(str_repeat('a', 64)),
        questions: domainQuestions(),
        now: new DateTimeImmutable('2025-01-01 12:00:00 UTC'),
    )->withId($learns->reserveId()));
    $finished->markDone(LearnAnswers::empty(), new DateTimeImmutable('2025-01-02 12:00:00 UTC'));
    $finished->markGraded(new Grade(0.5), null, new DateTimeImmutable('2025-01-03 12:00:00 UTC'));
    $learns->save($finished);
    $learns->ensureGradeRow($finished->id());

    expect(fn () => $action(new StartLearnData(new UserId(1), new LessonId(10))))
        ->toThrow(LearnAccessDenied::class);

    expect($learns->all())->toHaveCount(1);
});
