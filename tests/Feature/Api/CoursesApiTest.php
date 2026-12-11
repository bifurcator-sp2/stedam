<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function apiUserWithRole(string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    /** @var User $user */
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

/**
 * Связать родителя с ребёнком в графе user_relations (действующая связь).
 */
function linkParent(int $parentId, int $childId): void
{
    DB::table('user_relations')->insert([
        'parent_user_id' => $parentId,
        'child_user_id' => $childId,
        'relation' => 'parent',
        'active_to' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * Валидное тело создания курса.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function coursePayload(array $overrides = []): array
{
    return [
        'title' => 'Основы Python',
        'description' => 'Курс для 8 класса',
        'locale' => 'ru',
        'threshold_multipler' => 1.0,
        'time_gap_multipler' => 1.0,
        ...$overrides,
    ];
}

// ---------------------------------------------------------------------
// Доступ
// ---------------------------------------------------------------------

it('гость не имеет доступа к API курсов', function () {
    $this->getJson('/api/courses')->assertUnauthorized();
});

// ---------------------------------------------------------------------
// Создание
// ---------------------------------------------------------------------

it('учитель создаёт курс', function () {
    $teacher = apiUserWithRole('teacher');
    Sanctum::actingAs($teacher);

    $response = $this->postJson('/api/courses', coursePayload())->assertCreated();

    expect($response->json('title'))->toBe('Основы Python')
        ->and($response->json('user_id'))->toBe($teacher->id)
        ->and($response->json('is_system'))->toBeFalse()
        ->and($response->json('themes'))->toBe([])
        ->and($response->json('lessons_count'))->toBe(0);
});

it('курс без ключа user_id создаётся себе', function () {
    $teacher = apiUserWithRole('teacher');
    Sanctum::actingAs($teacher);

    $response = $this->postJson('/api/courses', coursePayload())->assertCreated();

    expect($response->json('user_id'))->toBe($teacher->id);
});

it('учитель не может создать системный курс', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));

    $this->postJson('/api/courses', coursePayload(['user_id' => null]))
        ->assertForbidden()
        ->assertJsonPath('code', 'course_access_denied');
});

it('админ создаёт системный курс', function () {
    Sanctum::actingAs(apiUserWithRole('admin'));

    $response = $this->postJson('/api/courses', coursePayload(['user_id' => null]))
        ->assertCreated();

    expect($response->json('user_id'))->toBeNull()
        ->and($response->json('is_system'))->toBeTrue();
});

it('валидирует обязательные поля', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));

    $this->postJson('/api/courses', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['title', 'description', 'locale', 'threshold_multipler', 'time_gap_multipler']);
});

it('threshold_multipler обязателен при создании и должен быть положительным', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));

    $this->postJson('/api/courses', coursePayload(['threshold_multipler' => 0]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['threshold_multipler']);

    $this->postJson('/api/courses', coursePayload(['threshold_multipler' => -0.5]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['threshold_multipler']);
});

it('threshold_multipler сохраняется, редактируется и отдаётся', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));

    $response = $this->postJson('/api/courses', coursePayload(['threshold_multipler' => 1.5]))
        ->assertCreated();

    expect((float) $response->json('threshold_multipler'))->toBe(1.5);

    $id = $response->json('id');

    $this->patchJson("/api/courses/{$id}", ['threshold_multipler' => 0.75])
        ->assertOk()
        ->assertJsonPath('threshold_multipler', 0.75);

    expect(DB::table('courses')->where('id', $id)->value('threshold_multipler'))
        ->toEqual(0.75);

    $this->getJson("/api/courses/{$id}")
        ->assertOk()
        ->assertJsonPath('threshold_multipler', 0.75);
});

it('time_gap_multipler обязателен при создании и принимает значения 0.0..100.0', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));

    $this->postJson('/api/courses', coursePayload(['time_gap_multipler' => 100.5]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['time_gap_multipler']);

    $this->postJson('/api/courses', coursePayload(['time_gap_multipler' => -0.5]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['time_gap_multipler']);

    $this->postJson('/api/courses', coursePayload(['time_gap_multipler' => 0.0]))
        ->assertCreated()
        ->assertJsonPath('time_gap_multipler', 0.0);

    $this->postJson('/api/courses', coursePayload(['time_gap_multipler' => 100.0]))
        ->assertCreated()
        ->assertJsonPath('time_gap_multipler', 100.0);
});

it('time_gap_multipler сохраняется, редактируется и отдаётся', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));

    $response = $this->postJson('/api/courses', coursePayload(['time_gap_multipler' => 1.5]))
        ->assertCreated();

    expect((float) $response->json('time_gap_multipler'))->toBe(1.5);

    $id = $response->json('id');

    $this->patchJson("/api/courses/{$id}", ['time_gap_multipler' => 0.75])
        ->assertOk()
        ->assertJsonPath('time_gap_multipler', 0.75);

    expect(DB::table('courses')->where('id', $id)->value('time_gap_multipler'))
        ->toEqual(0.75);

    $this->patchJson("/api/courses/{$id}", ['time_gap_multipler' => 101])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['time_gap_multipler']);

    $this->getJson("/api/courses/{$id}")
        ->assertOk()
        ->assertJsonPath('time_gap_multipler', 0.75);
});

it('next_lesson_threshold не принимается и не отдаётся', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));

    // Порог курса не часть API: ключ игнорируется и не попадает в ответ.
    $response = $this->postJson('/api/courses', coursePayload(['next_lesson_threshold' => 0.6]))
        ->assertCreated()
        ->assertJsonMissingPath('next_lesson_threshold');

    $id = $response->json('id');

    $this->patchJson("/api/courses/{$id}", ['next_lesson_threshold' => 0.9])
        ->assertOk()
        ->assertJsonMissingPath('next_lesson_threshold');

    $this->getJson("/api/courses/{$id}")
        ->assertOk()
        ->assertJsonMissingPath('next_lesson_threshold');

    expect(DB::table('courses')->where('id', $id)->value('next_lesson_threshold'))
        ->toEqual(1.0);
});

// ---------------------------------------------------------------------
// Листинг и детальный просмотр
// ---------------------------------------------------------------------

it('учитель видит свой курс в списке', function () {
    $teacher = apiUserWithRole('teacher');
    Sanctum::actingAs($teacher);

    $this->postJson('/api/courses', coursePayload())->assertCreated();

    $list = $this->getJson('/api/courses')->assertOk();

    expect($list->json('data'))->toHaveCount(1)
        ->and($list->json('data.0.title'))->toBe('Основы Python')
        ->and($list->json('meta.current_page'))->toBe(1)
        ->and($list->json('meta.per_page'))->toBe(20)
        ->and($list->json('meta.has_more_pages'))->toBeFalse()
        ->and($list->json('meta.from'))->toBe(1)
        ->and($list->json('meta.to'))->toBe(1)
        ->and($list->json('data.0.themes'))->toBeNull();
});

it('пагинация курсов листается по has_more_pages, как у уроков', function () {
    $teacher = apiUserWithRole('teacher');
    Sanctum::actingAs($teacher);

    foreach (['Первый', 'Второй', 'Третий'] as $title) {
        $this->postJson('/api/courses', coursePayload(['title' => $title]))->assertCreated();
    }

    $first = $this->getJson('/api/courses?per_page=2&page=1')->assertOk();

    expect($first->json('data'))->toHaveCount(2)
        ->and($first->json('meta.current_page'))->toBe(1)
        ->and($first->json('meta.per_page'))->toBe(2)
        ->and($first->json('meta.has_more_pages'))->toBeTrue()
        ->and($first->json('meta.from'))->toBe(1)
        ->and($first->json('meta.to'))->toBe(2)
        ->and(array_keys($first->json('meta')))
        ->toBe(['current_page', 'per_page', 'has_more_pages', 'from', 'to']);

    $second = $this->getJson('/api/courses?per_page=2&page=2')->assertOk();

    expect($second->json('data'))->toHaveCount(1)
        ->and($second->json('meta.has_more_pages'))->toBeFalse()
        ->and($second->json('meta.from'))->toBe(3)
        ->and($second->json('meta.to'))->toBe(3);
});

it('пустой курс-листинг отдаёт from и to = null', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));

    $list = $this->getJson('/api/courses')->assertOk();

    expect($list->json('data'))->toBe([])
        ->and($list->json('meta.has_more_pages'))->toBeFalse()
        ->and($list->json('meta.from'))->toBeNull()
        ->and($list->json('meta.to'))->toBeNull();
});

it('детальный курс отдаёт состав и флаги прав', function () {
    $teacher = apiUserWithRole('teacher');
    Sanctum::actingAs($teacher);

    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $this->getJson("/api/courses/{$id}")
        ->assertOk()
        ->assertJsonPath('can.edit', true)
        ->assertJsonPath('can.delete', true)
        ->assertJsonPath('can.assign', true);
});

it('чужой авторский курс не виден учителю', function () {
    $author = apiUserWithRole('teacher');
    Sanctum::actingAs($author);
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    Sanctum::actingAs(apiUserWithRole('teacher'));

    $this->getJson("/api/courses/{$id}")
        ->assertForbidden()
        ->assertJsonPath('code', 'course_access_denied');
});

it('несуществующий курс даёт 404', function () {
    Sanctum::actingAs(apiUserWithRole('admin'));

    $this->getJson('/api/courses/999999')
        ->assertNotFound()
        ->assertJsonPath('code', 'course_not_found');
});

// ---------------------------------------------------------------------
// Редактирование и удаление
// ---------------------------------------------------------------------

it('автор меняет шапку курса', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $this->patchJson("/api/courses/{$id}", ['title' => 'Новое название'])
        ->assertOk()
        ->assertJsonPath('title', 'Новое название')
        // не переданные поля не меняются
        ->assertJsonPath('locale', 'ru');
});

it('чужой курс не редактируется', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    Sanctum::actingAs(apiUserWithRole('admin'));

    $this->patchJson("/api/courses/{$id}", ['title' => 'Hack'])
        ->assertForbidden()
        ->assertJsonPath('code', 'course_access_denied');
});

it('удаление возвращает 204 и курс пропадает', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $this->deleteJson("/api/courses/{$id}")->assertNoContent();

    $this->getJson("/api/courses/{$id}")->assertNotFound();
});

// ---------------------------------------------------------------------
// Публикация
// ---------------------------------------------------------------------

it('новый курс создаётся неопубликованным', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));

    $this->postJson('/api/courses', coursePayload())
        ->assertCreated()
        ->assertJsonPath('published', false);
});

it('автор публикует курс и снимает публикацию', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $this->patchJson("/api/courses/{$id}", ['published' => true])
        ->assertOk()
        ->assertJsonPath('published', true);

    $this->patchJson("/api/courses/{$id}", ['published' => false])
        ->assertOk()
        ->assertJsonPath('published', false);
});

it('опубликованный курс нельзя изменить, не сняв публикацию', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $this->patchJson("/api/courses/{$id}", ['published' => true])->assertOk();

    $this->patchJson("/api/courses/{$id}", ['title' => 'Взлом'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'course_is_published_edit');

    $this->getJson("/api/courses/{$id}")->assertOk()->assertJsonPath('title', 'Основы Python');
});

it('снятие публикации атомарно: правки в том же запросе игнорируются', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $this->patchJson("/api/courses/{$id}", ['published' => true])->assertOk();

    $this->patchJson("/api/courses/{$id}", [
        'published' => false,
        'title' => 'Новое название',
        'description' => 'Новое описание',
    ])
        ->assertOk()
        ->assertJsonPath('published', false)
        ->assertJsonPath('title', 'Основы Python')
        ->assertJsonPath('description', 'Курс для 8 класса');

    // Следующим запросом содержимое меняется нормально.
    $this->patchJson("/api/courses/{$id}", ['title' => 'Новое название'])
        ->assertOk()
        ->assertJsonPath('title', 'Новое название');
});

it('темы опубликованного курса не меняются', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $this->patchJson("/api/courses/{$id}", ['themes' => [['title' => 'Введение']]])->assertOk();
    $this->patchJson("/api/courses/{$id}", ['published' => true])->assertOk();

    $this->patchJson("/api/courses/{$id}", ['themes' => [['title' => 'Новая']]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'course_is_published_edit');

    expect($this->getJson("/api/courses/{$id}")->json('themes'))->toHaveCount(1);
});

it('публиковать курс может только автор', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    Sanctum::actingAs(apiUserWithRole('student'));
    $this->patchJson("/api/courses/{$id}", ['published' => true])->assertForbidden();

    Sanctum::actingAs(apiUserWithRole('admin'));
    $this->patchJson("/api/courses/{$id}", ['published' => true])
        ->assertForbidden()
        ->assertJsonPath('code', 'course_access_denied');
});

it('published валидируется как boolean', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $this->patchJson("/api/courses/{$id}", ['published' => 'maybe'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['published']);
});

// ---------------------------------------------------------------------
// Темы (правка через PATCH /courses/{id}, поля themes)
// ---------------------------------------------------------------------

it('добавляет тему через PATCH и возвращает полный курс', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $response = $this->patchJson("/api/courses/{$id}", [
        'themes' => [['title' => 'Введение']],
    ])->assertOk();

    expect($response->json('themes'))->toHaveCount(1)
        ->and($response->json('themes.0.title'))->toBe('Введение')
        ->and($response->json('themes.0.order'))->toBe(1)
        ->and($response->json('themes.0.lessons'))->toBe([]);
});

it('переименовывает тему', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $themeId = $this->patchJson("/api/courses/{$id}", [
        'themes' => [['title' => 'Старая']],
    ])->json('themes.0.id');

    $this->patchJson("/api/courses/{$id}", [
        'themes' => [['id' => $themeId, 'title' => 'Новая']],
    ])
        ->assertOk()
        ->assertJsonPath('themes.0.title', 'Новая');
});

it('удаляет тему', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $this->patchJson("/api/courses/{$id}", ['themes' => [['title' => 'Тема']]])->assertOk();

    $this->patchJson("/api/courses/{$id}", ['themes' => []])
        ->assertOk()
        ->assertJsonPath('themes', []);
});

it('переставляет темы через PATCH без конфликта уникального order', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $created = $this->patchJson("/api/courses/{$id}", [
        'themes' => [['title' => 'Первая'], ['title' => 'Вторая']],
    ])->assertOk()->json('themes');

    $this->patchJson("/api/courses/{$id}", [
        'themes' => [
            ['id' => $created[1]['id'], 'title' => 'Вторая'],
            ['id' => $created[0]['id'], 'title' => 'Первая'],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('themes.0.id', $created[1]['id'])
        ->assertJsonPath('themes.0.order', 1)
        ->assertJsonPath('themes.1.id', $created[0]['id'])
        ->assertJsonPath('themes.1.order', 2);
});

it('валидирует название темы', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $this->patchJson("/api/courses/{$id}", ['themes' => [['title' => '']]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['themes.0.title']);
});

it('маршруты отдельных операций над темами удалены', function (string $method, string $uri) {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $this->{$method}("/api/courses/{$id}{$uri}")->assertNotFound();
})->with([
    ['postJson', '/themes'],
    ['patchJson', '/themes/1'],
    ['deleteJson', '/themes/1'],
    ['putJson', '/themes/1/position'],
    ['postJson', '/themes/1/lessons'],
    ['deleteJson', '/themes/1/lessons/1'],
    ['putJson', '/themes/1/lessons/1/position'],
]);

// ---------------------------------------------------------------------
// Состав: уроки в теме и единая форма ответа
// ---------------------------------------------------------------------

/**
 * Урок в БД с карточкой (тип, название, описание).
 */
function apiLesson(string $title, string $description, string $type): \App\Models\Lesson
{
    return \App\Models\Lesson::query()->create([
        'user_id' => apiUserWithRole('teacher')->id,
        'locale' => 'ru',
        'title' => $title,
        'description' => $description,
        'type' => $type,
    ]);
}

it('урок в теме отдаёт код типа, название, описание и сложность', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $lesson = apiLesson('Циклы', 'Про for и while', 'class_work');

    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $this->patchJson("/api/courses/{$id}", [
        'themes' => [['title' => 'Введение', 'lessons' => [$lesson->id]]],
    ])->assertOk();

    $this->getJson("/api/courses/{$id}")
        ->assertOk()
        ->assertJsonPath('themes.0.lessons.0.lesson_id', $lesson->id)
        ->assertJsonPath('themes.0.lessons.0.type', 'class_work')
        ->assertJsonPath('themes.0.lessons.0.title', 'Циклы')
        ->assertJsonPath('themes.0.lessons.0.description', 'Про for и while')
        ->assertJsonStructure(['themes' => [['lessons' => [['complexity']]]]]);
});

it('store, show и update отдают одинаковую форму курса', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $lesson = apiLesson('Циклы', 'Про for и while', 'class_work');

    $created = $this->postJson('/api/courses', coursePayload())->assertCreated();
    $id = $created->json('id');

    $this->patchJson("/api/courses/{$id}", [
        'themes' => [['title' => 'Введение', 'lessons' => [$lesson->id]]],
    ])->assertOk();

    $show = $this->getJson("/api/courses/{$id}")->assertOk();
    $updated = $this->patchJson("/api/courses/{$id}", ['title' => 'Новое'])->assertOk();

    // show дополнительно содержит `can`, но форма самого курса совпадает
    // с ответом PATCH по составу и полям урока.
    $show->assertJsonPath('themes', $updated->json('themes'));

    foreach ([$show, $updated] as $response) {
        expect($response->json('id'))->toBeInt()
            ->and($response->json('themes'))->toBeArray()
            ->and($response->json('lessons_count'))->toBe(1);
    }
});

// ---------------------------------------------------------------------
// Назначения
// ---------------------------------------------------------------------

it('назначает курс ученику и возвращает назначение', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $studentId = apiUserWithRole('student')->id;

    $response = $this->postJson("/api/courses/{$id}/assignments", ['students' => [$studentId]])
        ->assertCreated();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.student_id'))->toBe($studentId)
        ->and($response->json('data.0.course_id'))->toBe($id)
        ->and((float) $response->json('data.0.completion'))->toBe(0.0)
        ->and((float) $response->json('data.0.grade'))->toBe(0.0);
});

it('назначает курс нескольких учеников и возвращает массив', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $first = apiUserWithRole('student')->id;
    $second = apiUserWithRole('student')->id;

    $response = $this->postJson("/api/courses/{$id}/assignments", ['students' => [$first, $second]])
        ->assertCreated();

    expect(array_column($response->json('data'), 'student_id'))->toBe([$first, $second]);
});

it('пустой students отклоняется валидацией', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $this->postJson("/api/courses/{$id}/assignments", [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['students']);

    $this->postJson("/api/courses/{$id}/assignments", ['students' => []])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['students']);
});

it('дубль в students отклоняется валидацией', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $studentId = apiUserWithRole('student')->id;

    $this->postJson("/api/courses/{$id}/assignments", ['students' => [$studentId, $studentId]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['students.1']);
});

it('конфликт в батче откатывает всё назначение', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $assigned = apiUserWithRole('student')->id;
    $fresh = apiUserWithRole('student')->id;

    // Ученик уже назначен на курс — значит батч [fresh, assigned] конфликтует.
    $this->postJson("/api/courses/{$id}/assignments", ['students' => [$assigned]])->assertCreated();

    $this->postJson("/api/courses/{$id}/assignments", ['students' => [$fresh, $assigned]])
        ->assertStatus(409)
        ->assertJsonPath('code', 'course_already_assigned');

    // Свежий ученик не должен остаться назначенным после отката.
    $list = $this->getJson("/api/courses/{$id}/assignments")->assertOk();
    expect(array_column($list->json('data'), 'student_id'))->toBe([$assigned]);
});

it('повторное назначение даёт 409', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $studentId = apiUserWithRole('student')->id;

    $this->postJson("/api/courses/{$id}/assignments", ['students' => [$studentId]])
        ->assertCreated();

    $this->postJson("/api/courses/{$id}/assignments", ['students' => [$studentId]])
        ->assertStatus(409)
        ->assertJsonPath('code', 'course_already_assigned');
});

it('список назначений доступен автору и содержит label, user и meta', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $student = apiUserWithRole('student');
    $this->postJson("/api/courses/{$id}/assignments", ['students' => [$student->id]])
        ->assertCreated();

    $list = $this->getJson("/api/courses/{$id}/assignments")->assertOk();

    expect($list->json('data'))->toHaveCount(1)
        ->and($list->json('data.0.student_id'))->toBe($student->id)
        ->and($list->json('data.0.label'))->toBe('$user')
        ->and($list->json('data.0.user.id'))->toBe($student->id)
        ->and($list->json('data.0.user.email'))->toBe($student->email)
        ->and(array_keys($list->json('meta')))
        ->toBe(['current_page', 'per_page', 'has_more_pages', 'from', 'to']);
});

it('список назначений ищет ученика по id через search', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $first = apiUserWithRole('student')->id;
    $second = apiUserWithRole('student')->id;
    $this->postJson("/api/courses/{$id}/assignments", ['students' => [$first, $second]])
        ->assertCreated();

    $found = $this->getJson("/api/courses/{$id}/assignments?search={$first}")->assertOk();

    expect(array_column($found->json('data'), 'student_id'))->toBe([$first]);
});

it('список назначений ищет email только по полному совпадению', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $exact = apiUserWithRole('student');
    $exact->update(['email' => 'exact.student@example.com']);
    $similar = apiUserWithRole('student');
    $similar->update(['email' => 'exact.student@example.com.school']);

    $this->postJson("/api/courses/{$id}/assignments", ['students' => [$exact->id, $similar->id]])
        ->assertCreated();

    // Полный адрес находит только точное совпадение, не похожий адрес.
    $found = $this->getJson("/api/courses/{$id}/assignments?search=".urlencode('exact.student@example.com'))
        ->assertOk();
    expect(array_column($found->json('data'), 'student_id'))->toBe([$exact->id]);

    // Подстрока email больше не матчится.
    $partial = $this->getJson("/api/courses/{$id}/assignments?search=".urlencode('exact.student@example'))
        ->assertOk();
    expect($partial->json('data'))->toBe([]);
});

it('пустой search ничего не фильтрует, короткий игнорируется', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $this->postJson("/api/courses/{$id}/assignments", [
        'students' => [apiUserWithRole('student')->id, apiUserWithRole('student')->id],
    ])->assertCreated();

    expect($this->getJson("/api/courses/{$id}/assignments?search=")->json('data'))->toHaveCount(2)
        ->and($this->getJson("/api/courses/{$id}/assignments?search=ab")->json('data'))->toHaveCount(2);
});

it('список назначений пагинируется по has_more_pages', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    foreach (range(1, 3) as $_) {
        $this->postJson("/api/courses/{$id}/assignments", ['students' => [apiUserWithRole('student')->id]])
            ->assertCreated();
    }

    $first = $this->getJson("/api/courses/{$id}/assignments?per_page=2&page=1")->assertOk();
    expect($first->json('data'))->toHaveCount(2)
        ->and($first->json('meta.current_page'))->toBe(1)
        ->and($first->json('meta.per_page'))->toBe(2)
        ->and($first->json('meta.has_more_pages'))->toBeTrue()
        ->and($first->json('meta.from'))->toBe(1)
        ->and($first->json('meta.to'))->toBe(2);

    $second = $this->getJson("/api/courses/{$id}/assignments?per_page=2&page=2")->assertOk();
    expect($second->json('data'))->toHaveCount(1)
        ->and($second->json('meta.has_more_pages'))->toBeFalse()
        ->and($second->json('meta.from'))->toBe(3)
        ->and($second->json('meta.to'))->toBe(3);
});

it('снятие назначения возвращает 204', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $studentId = apiUserWithRole('student')->id;
    $this->postJson("/api/courses/{$id}/assignments", ['students' => [$studentId]])
        ->assertCreated();

    $this->deleteJson("/api/courses/{$id}/assignments/{$studentId}")->assertNoContent();

    expect($this->getJson("/api/courses/{$id}/assignments")->json('data'))->toHaveCount(0);
});

// ---------------------------------------------------------------------
// Видимость назначенных курсов (student / parent)
// ---------------------------------------------------------------------

it('студент видит только назначенный ему курс, в том числе системный', function () {
    // Авторский курс создаёт учитель; системный — только admin.
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $own = $this->postJson('/api/courses', coursePayload(['title' => 'Назначенный']))->json('id');
    $this->postJson('/api/courses', coursePayload(['title' => 'Не назначен']))->assertCreated();

    Sanctum::actingAs(apiUserWithRole('admin'));
    $systemId = $this->postJson('/api/courses', coursePayload(['title' => 'Системный', 'user_id' => null]))
        ->assertCreated()
        ->json('id');

    $student = apiUserWithRole('student');
    $this->postJson("/api/courses/{$own}/assignments", ['students' => [$student->id]])->assertCreated();
    $this->postJson("/api/courses/{$systemId}/assignments", ['students' => [$student->id]])->assertCreated();

    Sanctum::actingAs($student);

    $titles = array_column($this->getJson('/api/courses')->assertOk()->json('data'), 'title');

    expect($titles)->toEqualCanonicalizing(['Назначенный', 'Системный']);

    $this->getJson("/api/courses/{$own}")->assertOk()->assertJsonPath('can.see_progress', true);
});

it('студент не открывает системный курс, который ему не назначен', function () {
    Sanctum::actingAs(apiUserWithRole('admin'));
    $systemId = $this->postJson('/api/courses', coursePayload(['user_id' => null]))
        ->assertCreated()
        ->json('id');

    Sanctum::actingAs(apiUserWithRole('student'));

    // simple-пагинация: total нет, пустая страница — data: [] + has_more_pages: false.
    $this->getJson('/api/courses')->assertOk()
        ->assertJsonPath('data', [])
        ->assertJsonPath('meta.has_more_pages', false);

    $this->getJson("/api/courses/{$systemId}")
        ->assertForbidden()
        ->assertJsonPath('code', 'course_access_denied');
});

it('родитель видит и открывает курсы своих детей', function () {
    $teacher = apiUserWithRole('teacher');
    Sanctum::actingAs($teacher);
    $courseId = $this->postJson('/api/courses', coursePayload())->json('id');

    $student = apiUserWithRole('student');
    $this->postJson("/api/courses/{$courseId}/assignments", ['students' => [$student->id]])->assertCreated();

    $parent = apiUserWithRole('parent');
    linkParent($parent->id, $student->id);

    Sanctum::actingAs($parent);

    $list = $this->getJson('/api/courses')->assertOk();
    expect(array_column($list->json('data'), 'id'))->toBe([$courseId]);

    $this->getJson("/api/courses/{$courseId}")
        ->assertOk()
        ->assertJsonPath('can.edit', false)
        ->assertJsonPath('can.see_progress', true);
});

it('родитель без детей не видит курс', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $courseId = $this->postJson('/api/courses', coursePayload())->json('id');

    Sanctum::actingAs(apiUserWithRole('parent'));

    $this->getJson('/api/courses')->assertOk()
        ->assertJsonPath('data', [])
        ->assertJsonPath('meta.has_more_pages', false);
    $this->getJson("/api/courses/{$courseId}")->assertForbidden();
});

// ---------------------------------------------------------------------
// GET /api/courses/student-courses — «мои курсы» как ученика
// ---------------------------------------------------------------------

it('student-courses отдаёт назначенные курсы ровно в формате index', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $assigned = $this->postJson('/api/courses', coursePayload(['title' => 'Назначенный']))->json('id');
    $this->postJson('/api/courses', coursePayload(['title' => 'Не назначен']))->assertCreated();

    Sanctum::actingAs(apiUserWithRole('admin'));
    $system = $this->postJson('/api/courses', coursePayload(['title' => 'Системный', 'user_id' => null]))
        ->assertCreated()
        ->json('id');

    $student = apiUserWithRole('student');
    $this->postJson("/api/courses/{$assigned}/assignments", ['students' => [$student->id]])->assertCreated();
    $this->postJson("/api/courses/{$system}/assignments", ['students' => [$student->id]])->assertCreated();

    Sanctum::actingAs($student);

    $studentCourses = $this->getJson('/api/courses/student-courses')->assertOk();
    $index = $this->getJson('/api/courses')->assertOk();

    // Для ученика index и student-courses — один и тот же контракт.
    expect($studentCourses->json())->toEqual($index->json())
        ->and(array_column($studentCourses->json('data'), 'title'))
        ->toEqualCanonicalizing(['Назначенный', 'Системный'])
        ->and($studentCourses->json('data.0.themes'))->toBeNull();
});

it('student-courses показывает назначения даже при более сильной роли', function () {
    $teacher = apiUserWithRole('teacher');
    Sanctum::actingAs($teacher);
    $this->postJson('/api/courses', coursePayload(['title' => 'Свой курс']))->assertCreated();

    $other = apiUserWithRole('teacher');
    Sanctum::actingAs($other);
    $assigned = $this->postJson('/api/courses', coursePayload(['title' => 'Назначенный']))->json('id');
    $this->postJson("/api/courses/{$assigned}/assignments", ['students' => [$teacher->id]])->assertCreated();

    Sanctum::actingAs($teacher);

    // index учителя — его собственные курсы.
    expect(array_column($this->getJson('/api/courses')->json('data'), 'title'))
        ->toBe(['Свой курс']);

    // student-courses — только назначения, «своих» курсов там нет.
    expect(array_column($this->getJson('/api/courses/student-courses')->json('data'), 'title'))
        ->toBe(['Назначенный']);
});

it('student-courses ищет и пагинирует как index', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));

    $python = $this->postJson('/api/courses', coursePayload([
        'title' => 'Python для начинающих',
        'description' => 'Базовый курс',
    ]))->json('id');
    $algebra = $this->postJson('/api/courses', coursePayload([
        'title' => 'Алгебра',
        'description' => 'Курс для 8 класса',
    ]))->json('id');

    $student = apiUserWithRole('student');
    $this->postJson("/api/courses/{$python}/assignments", ['students' => [$student->id]])->assertCreated();
    $this->postJson("/api/courses/{$algebra}/assignments", ['students' => [$student->id]])->assertCreated();

    Sanctum::actingAs($student);

    // Поиск — подстрока без учёта регистра по title и description.
    $byTitle = $this->getJson('/api/courses/student-courses?search=python')->assertOk();
    expect(array_column($byTitle->json('data'), 'title'))->toBe(['Python для начинающих']);

    // Тот же поиск в index даёт тот же результат.
    expect($this->getJson('/api/courses?search=python')->json('data'))
        ->toEqual($byTitle->json('data'));

    // Пагинация — simple, как у index: без total, с has_more_pages.
    $page = $this->getJson('/api/courses/student-courses?per_page=1&page=1')->assertOk();
    expect($page->json('data'))->toHaveCount(1)
        ->and($page->json('meta.current_page'))->toBe(1)
        ->and($page->json('meta.per_page'))->toBe(1)
        ->and($page->json('meta.has_more_pages'))->toBeTrue()
        ->and(array_keys($page->json('meta')))
        ->toBe(['current_page', 'per_page', 'has_more_pages', 'from', 'to']);

    // Валидация — та же, что у index.
    $this->getJson('/api/courses/student-courses?per_page=101')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['per_page']);
});

it('гость не имеет доступа к student-courses', function () {
    $this->getJson('/api/courses/student-courses')->assertUnauthorized();
});

// ---------------------------------------------------------------------
// Валидация доменных VO
// ---------------------------------------------------------------------

it('некорректный locale отклоняется валидацией', function (?string $locale) {
    Sanctum::actingAs(apiUserWithRole('teacher'));

    $this->postJson('/api/courses', coursePayload(['locale' => $locale]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['locale']);
})->with(['ru-ru', 'russian', 'e', 'ru_RU']);

it('принимает региональный locale', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));

    $this->postJson('/api/courses', coursePayload(['locale' => 'en-US']))
        ->assertCreated()
        ->assertJsonPath('locale', 'en-US');
});

// ---------------------------------------------------------------------
// Пересчёт
// ---------------------------------------------------------------------

it('пересчёт по всем ученикам синхронный и возвращает 200 с числом', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    foreach ([1, 2] as $_) {
        $studentId = apiUserWithRole('student')->id;
        $this->postJson("/api/courses/{$id}/assignments", ['students' => [$studentId]])
            ->assertCreated();
    }

    $this->postJson("/api/courses/{$id}/recalculate")
        ->assertOk()
        ->assertJsonPath('processed', 2);
});

it('пересчёт по всем ученикам без назначений возвращает 0', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $this->postJson("/api/courses/{$id}/recalculate")
        ->assertOk()
        ->assertJsonPath('processed', 0);
});

it('пересчёт по ученику возвращает назначение', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $studentId = apiUserWithRole('student')->id;
    $this->postJson("/api/courses/{$id}/assignments", ['students' => [$studentId]])
        ->assertCreated();

    $this->postJson("/api/courses/{$id}/assignments/{$studentId}/recalculate")
        ->assertOk()
        ->assertJsonPath('student_id', $studentId);
});
