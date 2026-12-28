<?php

declare(strict_types=1);

use App\Models\Learn;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function actualLesson(User $author, string $title, bool $published = true): Lesson
{
    return Lesson::query()->create([
        'user_id' => $author->id,
        'locale' => 'ru',
        'type' => 'home_work',
        'saved' => true,
        'published' => $published,
        'title' => $title,
        'description' => 'Описание',
    ]);
}

function actualLearn(User $student, Lesson $lesson, ?string $scheduleDate): Learn
{
    return Learn::query()->create([
        'user_id' => $student->id,
        'lesson_id' => $lesson->id,
        'status' => 'created',
        'schedule_date' => $scheduleDate,
    ]);
}

it('GET /api/lessons/actual returns only lessons with a scheduled learn of the student', function () {
    Role::firstOrCreate(['name' => 'student', 'guard_name' => 'web']);

    $author = User::factory()->create();
    $student = User::factory()->create();
    $student->assignRole('student');
    $other = User::factory()->create();
    $other->assignRole('student');

    $scheduled = actualLesson($author, 'Запланированный');
    $unscheduled = actualLesson($author, 'Без даты');
    $strangerScheduled = actualLesson($author, 'Чужой запланированный');
    $untouched = actualLesson($author, 'Ни у кого нет');

    actualLearn($student, $scheduled, '2026-12-30 10:00:00+03');
    // Вторая строка без даты не должна скрывать урок с запланированным learn.
    actualLearn($student, $scheduled, null);
    actualLearn($student, $unscheduled, null);
    actualLearn($other, $strangerScheduled, '2026-12-30 10:00:00+03');

    Sanctum::actingAs($student);

    $response = $this->getJson('/api/lessons/actual')->assertOk();

    expect(collect($response->json('data'))->pluck('title')->all())
        ->toBe(['Запланированный'])
        ->and($response->json('data.0.id'))->toBe($scheduled->id);
});

it('GET /api/lessons/actual does not include unpublished scheduled lessons', function () {
    Role::firstOrCreate(['name' => 'student', 'guard_name' => 'web']);

    $author = User::factory()->create();
    $student = User::factory()->create();
    $student->assignRole('student');

    $draft = actualLesson($author, 'Черновик', published: false);
    actualLearn($student, $draft, '2026-12-30 10:00:00+03');

    Sanctum::actingAs($student);

    $response = $this->getJson('/api/lessons/actual')->assertOk();

    expect($response->json('data'))->toBe([]);
});
