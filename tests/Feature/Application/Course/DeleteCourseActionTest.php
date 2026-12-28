<?php

declare(strict_types=1);

use App\Application\Course\Actions\DeleteCourseAction;
use App\Application\Course\Context\CourseViewerContext;
use App\Application\Course\Exceptions\CourseAccessDenied;
use App\Application\Course\Exceptions\CourseNotFound;
use App\Domain\Course\ValueObjects\CourseId;
use App\Domain\Course\ValueObjects\UserId;
use Tests\Support\CourseScene;

function makeDeleteAction(CourseScene $scene): DeleteCourseAction
{
    return new DeleteCourseAction(
        $scene->courses,
        $scene->transaction,
    );
}

it('удаляет курс', function () {
    $scene = new CourseScene();
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10]]);

    makeDeleteAction($scene)->execute(
        CourseViewerContext::teacher(new UserId(1)),
        $course->id(),
    );

    expect($scene->courses->findById($course->id()))->toBeNull()
        ->and($scene->courses->deleteCalls)->toBe(1)
        ->and($scene->transaction->calls)->toBe(1);
});

it('отказывает без прав на редактирование и ничего не трогает', function () {
    $scene = new CourseScene();
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10]]);

    expect(
        fn () => makeDeleteAction($scene)->execute(
            CourseViewerContext::student(new UserId(7)),
            $course->id(),
        ),
    )->toThrow(CourseAccessDenied::class);

    expect($scene->courses->findById($course->id()))->not->toBeNull()
        ->and($scene->courses->deleteCalls)->toBe(0);
});

it('отказывает чужому учителю', function () {
    $scene = new CourseScene();
    // Курс принадлежит учителю 1.
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10]], ownerId: new UserId(1));

    expect(
        fn () => makeDeleteAction($scene)->execute(
            CourseViewerContext::teacher(new UserId(42)),
            $course->id(),
        ),
    )->toThrow(CourseAccessDenied::class);

    expect($scene->courses->findById($course->id()))->not->toBeNull();
});

it('админ НЕ удаляет чужой авторский курс', function () {
    $scene = new CourseScene();
    $course = $scene->savedCourseWithLessons(['Тема 1' => [10]], ownerId: new UserId(1));

    // §13.1: удаление = право владения. Админ правит только системные
    // и свои курсы, чужой авторский ему недоступен.
    expect(
        fn () => makeDeleteAction($scene)->execute(
            CourseViewerContext::admin(new UserId(42)),
            $course->id(),
        ),
    )->toThrow(CourseAccessDenied::class);

    expect($scene->courses->findById($course->id()))->not->toBeNull();
});

it('админ удаляет системный курс', function () {
    $scene = new CourseScene();
    $course = $scene->savedSystemCourse(['Тема 1' => [10]]);

    makeDeleteAction($scene)->execute(
        CourseViewerContext::admin(new UserId(42)),
        $course->id(),
    );

    expect($scene->courses->findById($course->id()))->toBeNull();
});

it('учитель не удаляет системный курс', function () {
    $scene = new CourseScene();
    $course = $scene->savedSystemCourse(['Тема 1' => [10]]);

    expect(
        fn () => makeDeleteAction($scene)->execute(
            CourseViewerContext::teacher(new UserId(1)),
            $course->id(),
        ),
    )->toThrow(CourseAccessDenied::class);
});

it('отказывает, если курс не найден', function () {
    $scene = new CourseScene();

    expect(
        fn () => makeDeleteAction($scene)->execute(
            CourseViewerContext::admin(new UserId(1)),
            new CourseId(999),
        ),
    )->toThrow(CourseNotFound::class);

    expect($scene->courses->deleteCalls)->toBe(0);
});
