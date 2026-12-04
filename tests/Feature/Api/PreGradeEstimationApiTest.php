<?php

declare(strict_types=1);

use App\Application\Course\DTOs\LessonPreGrade;
use App\Application\Course\Strategies\LessonPreGradeEstimator;
use App\Models\LearnGrade;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * POST /api/courses/pre-grade-estimate — расчёт по методике GradeRender.vue.
 * Только вычисления: вход целиком в теле, БД не читается.
 */

it('гость не имеет доступа к расчёту предварительной оценки', function () {
    $this->postJson('/api/courses/pre-grade-estimate', [
        'assignments' => [['order' => 1, 'score' => 0.5]],
    ])->assertUnauthorized();
});

it('считает средневзвешенную оценку и уверенность по весам-сложностям', function () {
    Sanctum::actingAs(User::factory()->create());

    $response = $this->postJson('/api/courses/pre-grade-estimate', [
        'assignments' => [
            ['order' => 1, 'score' => 0.9, 'confidence' => 0.9, 'complexity' => 3, 'comment' => 'верно'],
            ['order' => 2, 'score' => 0.5, 'confidence' => 0.5, 'complexity' => 1],
            ['order' => 3, 'score' => 0.5, 'confidence' => 0.5],
        ],
    ])->assertOk();

    // (0.9*3 + 0.5*1 + 0.5*1) / 5 = 0.74; уверенность так же.
    expect($response->json('score'))->toBe(0.74)
        ->and($response->json('confidence'))->toBe(0.74)
        ->and($response->json('total_weight'))->toBe(5.0)
        ->and($response->json('rows'))->toHaveCount(3)
        ->and($response->json('rows.0.order'))->toBe(1)
        ->and($response->json('rows.0.weight'))->toBe(3.0)
        ->and($response->json('rows.0.share'))->toBe(0.6)
        ->and($response->json('rows.2.weight'))->toBe(1.0);
});

it('пропускает задания с ошибкой проверки (score = null)', function () {
    Sanctum::actingAs(User::factory()->create());

    $response = $this->postJson('/api/courses/pre-grade-estimate', [
        'assignments' => [
            ['order' => 1, 'score' => 0.8, 'complexity' => 2],
            ['order' => 2, 'score' => null, 'complexity' => 2],
        ],
    ])->assertOk();

    expect($response->json('score'))->toBe(0.8)
        ->and($response->json('total_weight'))->toBe(2.0)
        ->and($response->json('rows'))->toHaveCount(1);
});

it('возвращает null без учтённых заданий', function () {
    Sanctum::actingAs(User::factory()->create());

    $response = $this->postJson('/api/courses/pre-grade-estimate', [
        'assignments' => [
            ['order' => 1, 'score' => null],
        ],
    ])->assertOk();

    expect($response->json('score'))->toBeNull()
        ->and($response->json('confidence'))->toBeNull()
        ->and($response->json('total_weight'))->toBe(0.0)
        ->and($response->json('rows'))->toBe([]);
});

it('валидирует входные данные', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/courses/pre-grade-estimate', [
        'assignments' => [
            ['order' => 0, 'score' => 2.0],
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['assignments.0.order', 'assignments.0.score']);

    $this->postJson('/api/courses/pre-grade-estimate', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['assignments']);
});

it('хранит pre_grade_estimate в learn_grades и отдаёт тем же форматом, что раут', function () {
    $author = User::factory()->create();
    $lessonId = Lesson::query()->create([
        'user_id' => $author->id,
        'title' => 'Урок',
        'locale' => 'ru',
    ])->id;

    $learnId = DB::table('learns')->insertGetId([
        'user_id' => $author->id,
        'lesson_id' => $lessonId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Пайлоад методики — как его отдаёт /courses/pre-grade-estimate.
    $estimate = (new LessonPreGradeEstimator())->estimate(
        LessonPreGrade::fromArray([
            ['order' => 1, 'score' => 0.9, 'confidence' => 0.9, 'complexity' => 3, 'comment' => 'верно'],
            ['order' => 2, 'score' => 0.5, 'confidence' => 0.5, 'complexity' => 1],
        ]),
    )->toArray();

    LearnGrade::query()->create([
        'learn_id' => $learnId,
        'pre_grade' => 0.8,
        'pre_grade_estimate' => $estimate,
    ]);

    // jsonb → array cast: модель отдаёт ровно тот массив, что записали.
    $stored = LearnGrade::query()->where('learn_id', $learnId)->firstOrFail();

    expect($stored->pre_grade_estimate)->toEqual($estimate)
        ->and($stored->pre_grade_estimate)->toHaveKeys(['score', 'confidence', 'total_weight', 'rows'])
        ->and($stored->pre_grade_estimate['rows'])->toHaveCount(2);
});
