<?php

declare(strict_types=1);

use App\Application\Learn\DTOs\LearnListFilter;
use App\Application\Learn\Ports\LearnRepositoryInterface;
use App\Models\Learn as LearnModel;
use App\Models\Lesson as LessonModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('search matches email only by full value', function () {
    $teacher = User::factory()->create();

    $lesson = LessonModel::query()->create([
        'user_id' => $teacher->id,
        'title' => 'Урок',
        'locale' => 'ru',
    ]);

    $exact = User::factory()->create(['email' => 'exact.learn@example.com']);
    $similar = User::factory()->create(['email' => 'exact.learn@example.com.school']);

    foreach ([$exact, $similar] as $student) {
        LearnModel::query()->create([
            'user_id' => $student->id,
            'lesson_id' => $lesson->id,
            'status' => 'in_progress',
            'status_date' => now(),
        ]);
    }

    $repo = app(LearnRepositoryInterface::class);
    $visible = [$exact->id, $similar->id];

    // Полный email находит learns только точного владельца адреса.
    $found = $repo->listWithinScope($visible, new LearnListFilter(search: 'exact.learn@example.com'));
    expect($found->items)->toHaveCount(1)
        ->and($found->items[0]->user_id)->toBe($exact->id);

    // Подстрока email не матчится: совпадений нет ни по пользователю,
    // ни по названию урока.
    $partial = $repo->listWithinScope($visible, new LearnListFilter(search: 'exact.learn@example'));
    expect($partial->items)->toBe([]);
});
