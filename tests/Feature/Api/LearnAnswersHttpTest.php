<?php

declare(strict_types=1);

use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function httpRoleUser(string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    /** @var User $user */
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function httpRelate(User $teacher, User $student): void
{
    DB::table('user_relations')->insert([
        'parent_user_id' => $teacher->id,
        'child_user_id'  => $student->id,
        'relation'       => \App\Application\Learn\Context\RelationType::Teacher->value,
        'active_from'    => null,
        'active_to'      => null,
        'created_at'     => now(),
        'updated_at'     => now(),
    ]);
}

/**
 * Выданное планом/учителем прохождение с датой: только такое можно
 * стартовать после отмены ручного старта.
 */
function httpScheduledLearn(User $student, Lesson $lesson): \App\Models\Learn
{
    return \App\Models\Learn::query()->create([
        'user_id' => $student->id,
        'lesson_id' => $lesson->id,
        'status' => \App\Domain\Learn\Enums\LearnStatus::Scheduled->value,
        'status_date' => now(),
        'schedule_date' => now()->addDay(),
    ]);
}

function httpLesson(User $owner): Lesson
{
    // Таксономия с РЕАЛЬНЫМ resolver-путём из GeneratorDiscovery
    // (app/Domain/Blocks/TestGenerator/Generators/Math/Arithmetic/Operations/AdditionGenerator.php).
    // Без неё EloquentProcedureResolverPath::resolveForLesson() вернёт null,
    // и прохождение получит пустой набор заданий (LearnQuestions::empty()).
    $taxonomy = \App\Models\Taxonomy::query()->create([
        'parent_id'     => -1,
        'user_id'       => $owner->id,
        'order'         => 0,
        'test_resolver' => 'math.arithmetic.operations.addition',
    ]);

    $lesson = new Lesson();
    $lesson->user_id = $owner->id;
    $lesson->title = 'Lesson';
    $lesson->locale = 'ru';
    $lesson->published = true;
    $lesson->save();

    $lesson->taxonomies()->attach($taxonomy->id);

    // Два процедурных блока → два задания с index = 1 и 2
    // (инвариант §8.1: ответ обязан соответствовать заданию).
    \App\Models\LessonBlock::query()->create([
        'lesson_id' => $lesson->id,
        'order'     => 0,
        'is_proc'   => true,
        'complexity' => 0.5,
        'settings'  => [],
    ]);
    \App\Models\LessonBlock::query()->create([
        'lesson_id' => $lesson->id,
        'order'     => 1,
        'is_proc'   => true,
        'complexity' => 0.5,
        'settings'  => [],
    ]);

    return $lesson;
}

it('student autosaves strokes and they persist through done + grading', function () {
    $teacher = httpRoleUser('teacher');
    $student = httpRoleUser('student');
    httpRelate($teacher, $student);
    $lesson = httpLesson($teacher);

    // Преподаватель видит ученика; ученик стартует выданное прохождение.
    Sanctum::actingAs($student);

    $scheduled = httpScheduledLearn($student, $lesson);

    $start = $this->postJson('/api/learn/begin', ['lesson_id' => $lesson->id])
        ->assertCreated();
    $learnId = $start->json('id');
    expect($learnId)->toBe($scheduled->id);

    $answers = [
        strokeAnswer(1),
        strokeAnswer(2),
    ];

    // Автосохранение штрихов.
    $this->patchJson('/api/learn/save', [
        'learn_id' => $learnId,
        'answers'  => $answers,
    ])->assertOk();

    // Завершение (без новых ответов — берёт автосохранённые).
    $this->postJson("/api/learns/{$learnId}/done")
        ->assertOk()
        ->assertJsonPath('status', 'done');

    // Оценка не должна терять штрихи.
    Sanctum::actingAs($teacher);
    $this->postJson("/api/learns/{$learnId}/grade", ['grade' => 0.75])
        ->assertOk();

    // Учитель видит ответы детей — сырые блоки-штрихи.
    $res = $this->getJson("/api/learns/{$learnId}")->assertOk();

    $returned = $res->json('answers');
    expect($returned)->toHaveCount(2)
        ->and($returned[0]['index'])->toBe(1)
        ->and($returned[1]['index'])->toBe(2)
        ->and($returned[0]['strokes'])->toBe($answers[0]['strokes']);

    // Штрихи реально лежат в learns.answers — не затёрты оценкой.
    $stored = json_decode((string) DB::table('learns')->where('id', $learnId)->value('answers'), true);
    expect($stored[0]['index'])->toBe(1)
        ->and($stored[0]['strokes'])->toBe($answers[0]['strokes']);
});

it('manual grading moves learn_grades.status to graded and stores grade_info', function () {
    $teacher = httpRoleUser('teacher');
    $student = httpRoleUser('student');
    httpRelate($teacher, $student);
    $lesson = httpLesson($teacher);

    Sanctum::actingAs($student);
    httpScheduledLearn($student, $lesson);
    $learnId = $this->postJson('/api/learn/begin', ['lesson_id' => $lesson->id])
        ->assertCreated()
        ->json('id');

    $this->postJson("/api/learns/{$learnId}/done")
        ->assertOk()
        ->assertJsonPath('status', 'done');

    // Строка заводится MarkDoneAction с дефолтным статусом pending.
    expect(DB::table('learn_grades')->where('learn_id', $learnId)->value('status'))
        ->toBe(\App\Enums\LearnGradeStatus::Pending->value);

    $gradeInfo = [
        ['index' => 1, 'score' => 0.8],
        ['index' => 2, 'score' => 0.6],
    ];

    Sanctum::actingAs($teacher);
    $this->postJson("/api/learns/{$learnId}/grade", [
        'grade'      => 0.7,
        'grade_info' => $gradeInfo,
    ])->assertOk()->assertJsonPath('status', 'graded');

    $row = DB::table('learn_grades')->where('learn_id', $learnId)->first();

    expect($row)->not->toBeNull()
        ->and($row->status)->toBe(\App\Enums\LearnGradeStatus::Graded->value)
        ->and((float) $row->grade)->toBe(0.7)
        ->and((int) $row->grader_user_id)->toBe($teacher->id)
        ->and(json_decode((string) $row->grade_info, true))->toEqual($gradeInfo);
});

it('done stores strokes sent with the request into learns.answers', function () {
    $teacher = httpRoleUser('teacher');
    $student = httpRoleUser('student');
    httpRelate($teacher, $student);
    $lesson = httpLesson($teacher);

    Sanctum::actingAs($student);
    httpScheduledLearn($student, $lesson);

    $learnId = $this->postJson('/api/learn/begin', ['lesson_id' => $lesson->id])
        ->assertCreated()
        ->json('id');

    $answers = [
        [
            'version'      => 1,
            'answer_size'  => 75,
            'margin_size'  => 50,
            'whiteboard_height' => 130,
            'strokes'      => [[
                'id'        => 'stroke_1',
                'startedAt' => '2026-11-20T12:06:41.751Z',
                'color'     => '#000000',
                'size'      => 2,
                'eraser'    => false,
                'points'    => [['x' => 159.5, 'y' => 37, 'pressure' => 0.5]],
            ]],
        ],
    ];

    $this->postJson("/api/learns/{$learnId}/done", [
        'learn_id' => $learnId,
        'answers'  => $answers,
    ])->assertOk()->assertJsonPath('status', 'done');

    $stored = DB::table('learns')->where('id', $learnId)->value('answers');

    // Порядок ключей в JSON не значим — сверяем по значениям.
    expect(json_decode((string) $stored, true))->toEqual($answers);
});
