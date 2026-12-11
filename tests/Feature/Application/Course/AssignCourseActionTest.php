<?php

declare(strict_types=1);

use App\Application\Course\Actions\AssignCourseAction;
use App\Application\Course\Context\CourseViewerContext;
use App\Application\Course\Exceptions\CourseAccessDenied;
use App\Application\Course\Exceptions\CourseNotFound;
use App\Domain\Course\Exceptions\CourseAlreadyAssigned;
use App\Domain\Course\ValueObjects\CourseId;
use App\Domain\Course\ValueObjects\UserId;
use Tests\Support\CourseScene;

function makeAssignAction(CourseScene $scene): AssignCourseAction
{
    return new AssignCourseAction(
        $scene->courses,
        $scene->assignments,
        $scene->transaction,
        $scene->notifications,
    );
}

it('создаёт назначение для одного ученика', function () {
    $scene = new CourseScene();
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10, 20]]);
    $action = makeAssignAction($scene);

    $assignments = $action->execute(
        CourseViewerContext::teacher(new UserId(1)),
        $course->id(),
        [new UserId(5)],
    );

    expect($assignments)->toHaveCount(1)
        ->and($assignments[0]->id())->not->toBeNull()
        ->and($assignments[0]->studentId()->value)->toBe(5)
        ->and($assignments[0]->courseId()->value)->toBe($course->id()->value)
        ->and($assignments[0]->assignedBy()->value)->toBe(1)
        // Ученик уведомлён о записи; преподаватель — автор действия.
        ->and($scene->notifications->assigned)->toHaveCount(1)
        ->and($scene->notifications->assigned[0]['studentId']->value)->toBe(5)
        ->and($scene->notifications->assigned[0]['teacherId']->value)->toBe(1)
        ->and($scene->notifications->removed)->toBe([]);
});

it('создаёт назначение для группы и возвращает их в порядке students', function () {
    $scene = new CourseScene();
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10]]);
    $action = makeAssignAction($scene);

    $assignments = $action->execute(
        CourseViewerContext::teacher(new UserId(1)),
        $course->id(),
        [new UserId(7), new UserId(5), new UserId(6)],
    );

    expect(array_map(static fn ($a) => $a->studentId()->value, $assignments))
        ->toBe([7, 5, 6])
        ->and($scene->assignments->count())->toBe(3);
});

it('сохраняет назначение и ничего не публикует (прохождения не создаются)', function () {
    $scene = new CourseScene();
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10]]);

    makeAssignAction($scene)->execute(
        CourseViewerContext::teacher(new UserId(1)),
        $course->id(),
        [new UserId(5)],
    );

    // Назначение — только факт: никаких доменных событий наружу.
    expect($scene->events->dispatchedEvents())->toBe([]);
});

it('выполняет работу внутри одной транзакции', function () {
    $scene = new CourseScene();
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10]]);

    makeAssignAction($scene)->execute(
        CourseViewerContext::teacher(new UserId(1)),
        $course->id(),
        [new UserId(5), new UserId(6)],
    );

    expect($scene->transaction->calls)->toBe(1)
        ->and($scene->transaction->committed)->toBeTrue()
        ->and($scene->transaction->rolledBack)->toBeFalse();
});

it('требует хотя бы одного ученика', function () {
    $scene = new CourseScene();
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10]]);

    expect(
        fn () => makeAssignAction($scene)->execute(
            CourseViewerContext::teacher(new UserId(1)),
            $course->id(),
            [],
        ),
    )->toThrow(InvalidArgumentException::class);

    expect($scene->assignments->count())->toBe(0);
});

it('отказывает ученику и родителю в назначении', function (CourseViewerContext $viewer) {
    $scene = new CourseScene();
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10]]);

    expect(
        fn () => makeAssignAction($scene)->execute(
            $viewer,
            $course->id(),
            [new UserId(5)],
        ),
    )->toThrow(CourseAccessDenied::class);

    expect($scene->assignments->count())->toBe(0);
})->with([
    'ученик' => fn () => CourseViewerContext::student(new UserId(9)),
    'родитель' => fn () => CourseViewerContext::parent(new UserId(9), []),
    'гость' => fn () => CourseViewerContext::guest(),
]);

it('отказывает, если курс не найден', function () {
    $scene = new CourseScene();

    expect(
        fn () => makeAssignAction($scene)->execute(
            CourseViewerContext::admin(new UserId(1)),
            new CourseId(999),
            [new UserId(5)],
        ),
    )->toThrow(CourseNotFound::class);

    expect($scene->assignments->count())->toBe(0);
});

it('запрещает повторное назначение того же курса ученику', function () {
    $scene = new CourseScene();
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10]]);
    $action = makeAssignAction($scene);
    $viewer = CourseViewerContext::teacher(new UserId(1));

    $action->execute($viewer, $course->id(), [new UserId(5)]);

    expect(fn () => $action->execute($viewer, $course->id(), [new UserId(5)]))
        ->toThrow(CourseAlreadyAssigned::class);

    // Первое назначение осталось, второе не создано.
    expect($scene->assignments->count())->toBe(1);
});

it('при конфликте в батче откатывает всё назначение', function () {
    $scene = new CourseScene();
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10]]);
    $action = makeAssignAction($scene);
    $viewer = CourseViewerContext::teacher(new UserId(1));

    $action->execute($viewer, $course->id(), [new UserId(5)]);

    // 6 свежий, 5 уже назначен — весь батч должен откатиться.
    expect(fn () => $action->execute($viewer, $course->id(), [new UserId(6), new UserId(5)]))
        ->toThrow(CourseAlreadyAssigned::class);

    expect($scene->assignments->count())->toBe(1)
        ->and($scene->transaction->rolledBack)->toBeTrue();
});

it('позволяет разным ученикам один и тот же курс', function () {
    $scene = new CourseScene();
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10]]);
    $action = makeAssignAction($scene);
    $viewer = CourseViewerContext::teacher(new UserId(1));

    $action->execute($viewer, $course->id(), [new UserId(5)]);
    $action->execute($viewer, $course->id(), [new UserId(6)]);

    expect($scene->assignments->count())->toBe(2);
});

it('не сохраняет при отказе в правах', function () {
    $scene = new CourseScene();
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10]]);

    try {
        makeAssignAction($scene)->execute(
            CourseViewerContext::student(new UserId(9)),
            $course->id(),
            [new UserId(5)],
        );
    } catch (CourseAccessDenied) {
        // ожидаемо
    }

    expect($scene->assignments->count())->toBe(0)
        ->and($scene->transaction->rolledBack)->toBeTrue();
});
