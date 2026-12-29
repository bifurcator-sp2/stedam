<?php

declare(strict_types=1);

use App\Application\RequestedActions\Actions\CreateRequestedActionAction;
use App\Domain\RequestedActions\ValueObjects\UserId as RequestedActionUserId;
use App\Models\Lesson;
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
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
/**
 * Записать ученика на курс через план расписания (plane_schedules_users).
 */
function enrollStudentCourse(User $student, int $courseId, ?int $schedulerId = null): void
{
    $schedulerId ??= $student->id;

    $domainId = DB::table('learn_domains')
        ->where('user_id', $student->id)
        ->where('type', 'personal')
        ->value('id');

    if ($domainId === null) {
        $domainId = DB::table('learn_domains')->insertGetId([
            'user_id' => $student->id,
            'type' => 'personal',
            'timezone' => 'UTC',
            'title' => 'Личное обучение',
            'rules' => json_encode(['version' => 1, 'limits' => ['max_minutes_per_day' => 720]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $planId = DB::table('plane_schedules')->insertGetId([
        'user_id' => $schedulerId,
        'date_from' => now(),
        'duration' => 1,
        'date_to' => now()->addHour(),
        'object' => 'course',
        'object_id' => $courseId,
        'learn_domain_id' => $domainId,
        'rules' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('plane_schedules_users')->insert([
        'plane_schedule_id' => $planId,
        'user_id' => $student->id,
        'scheduler_id' => $schedulerId,
        'completion' => 0,
        'grade' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function coursePayload(array $overrides = []): array
{
    return [
        'title' => 'Основы Python',
        'description' => 'Курс для 8 класса',
        'locale' => 'ru',
        'threshold_multipler' => 1.0,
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
        ->assertJsonValidationErrors(['title', 'description', 'locale', 'threshold_multipler']);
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
        ->assertJsonPath('can.delete', true);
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
// Платформенная метка курса
// ---------------------------------------------------------------------

it('новый курс создаётся без метки platform', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));

    $this->postJson('/api/courses', coursePayload())
        ->assertCreated()
        ->assertJsonPath('platform', false);
});

it('platform валидируется как boolean', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $this->patchJson("/api/courses/{$id}", ['platform' => 'maybe'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['platform']);
});

it('админ ставит и снимает метку platform чужому курсу', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    Sanctum::actingAs(apiUserWithRole('admin'));

    $this->getJson("/api/courses/{$id}")
        ->assertOk()
        ->assertJsonPath('can.manage_platform', true);

    $this->patchJson("/api/courses/{$id}", ['platform' => true])
        ->assertOk()
        ->assertJsonPath('platform', true)
        ->assertJsonPath('user_id', fn (int $ownerId): bool => $ownerId > 0);

    $this->patchJson("/api/courses/{$id}", ['platform' => false])
        ->assertOk()
        ->assertJsonPath('platform', false);
});

it('пользователь с ролью platform ставит и снимает метку platform чужому курсу', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    Sanctum::actingAs(apiUserWithRole('platform'));

    $this->getJson('/api/courses')
        ->assertOk()
        ->assertJsonPath('data.0.id', $id);

    $this->getJson("/api/courses/{$id}")
        ->assertOk()
        ->assertJsonPath('can.manage_platform', true)
        ->assertJsonPath('platform', false);

    $this->patchJson("/api/courses/{$id}", ['platform' => true])
        ->assertOk()
        ->assertJsonPath('platform', true);

    $this->patchJson("/api/courses/{$id}", ['platform' => false])
        ->assertOk()
        ->assertJsonPath('platform', false);
});

it('автор курса без admin/platform не меняет метку platform', function () {
    $teacher = apiUserWithRole('teacher');
    Sanctum::actingAs($teacher);
    $id = $this->postJson('/api/courses', coursePayload())->json('id');

    $this->patchJson("/api/courses/{$id}", ['platform' => true])
        ->assertForbidden()
        ->assertJsonPath('code', 'course_access_denied');

    expect((bool) DB::table('courses')->where('id', $id)->value('platform'))->toBeFalse();
});

it('метку platform можно поставить опубликованному курсу', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $this->patchJson("/api/courses/{$id}", ['published' => true])->assertOk();

    Sanctum::actingAs(apiUserWithRole('admin'));

    $this->patchJson("/api/courses/{$id}", ['platform' => true])
        ->assertOk()
        ->assertJsonPath('platform', true)
        ->assertJsonPath('published', true);
});

it('admin создаёт курс сразу с меткой platform', function () {
    Sanctum::actingAs(apiUserWithRole('admin'));

    $this->postJson('/api/courses', coursePayload(['platform' => true]))
        ->assertCreated()
        ->assertJsonPath('platform', true);

    Sanctum::actingAs(apiUserWithRole('teacher'));

    $this->postJson('/api/courses', coursePayload(['platform' => true]))
        ->assertForbidden()
        ->assertJsonPath('code', 'course_access_denied');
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
function apiLesson(string $title, string $description, string $type): Lesson
{
    return Lesson::query()->create([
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
    enrollStudentCourse($student, $own);
    enrollStudentCourse($student, $systemId);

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
    enrollStudentCourse($student, $courseId);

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
// GET /api/courses/student-courses — каталог курсов из публичных планов
// ---------------------------------------------------------------------

/**
 * Публичный (group.teacher) домен преподавателя. Учительский домен обычно
 * создаётся слушателем роли, но для фикстуры обеспечиваем его явно.
 */
function studentCatalogTeacherDomain(User $teacher): int
{
    $id = DB::table('learn_domains')
        ->where('user_id', $teacher->id)
        ->where('type', 'group.teacher')
        ->value('id');

    if ($id !== null) {
        return (int) $id;
    }

    return (int) DB::table('learn_domains')->insertGetId([
        'user_id' => $teacher->id,
        'type' => 'group.teacher',
        'timezone' => 'UTC',
        'title' => 'Групповой домен',
        'rules' => json_encode(['version' => 1, 'limits' => ['max_minutes_per_day' => 720]]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function studentCatalogTaxonomy(string $title, int $parentId = -1, float $weight = 2.5): int
{
    $id = (int) DB::table('taxonomies')->insertGetId([
        'parent_id' => $parentId,
        'order' => 0,
        'weight' => $weight,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('taxonomy_translations')->insert([
        'taxonomy_id' => $id,
        'locale' => 'ru',
        'title' => $title,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

function studentCatalogCourse(
    User $teacher,
    string $title,
    string $description = '',
    bool $published = true,
    ?int $taxId = null,
): int {
    return (int) DB::table('courses')->insertGetId([
        'user_id' => $teacher->id,
        'title' => $title,
        'description' => $description,
        'locale' => 'ru',
        'tax_id' => $taxId,
        'published' => $published,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function studentCatalogPlan(User $teacher, int $courseId, array $overrides = []): int
{
    return (int) DB::table('plane_schedules')->insertGetId([
        'user_id' => $teacher->id,
        'teacher_id' => $teacher->id,
        'date_from' => now()->subDay(),
        'duration' => 1,
        'date_to' => now()->addMonth(),
        'object' => 'course',
        'object_id' => $courseId,
        'learn_domain_id' => studentCatalogTeacherDomain($teacher),
        'rules' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
        ...$overrides,
    ]);
}

function studentCatalogLesson(User $teacher, int $courseId, string $title = 'Урок'): int
{
    $lessonId = (int) DB::table('lessons')->insertGetId([
        'user_id' => $teacher->id,
        'title' => $title,
        'locale' => 'ru',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $themeId = (int) DB::table('course_themes')->insertGetId([
        'course_id' => $courseId,
        'title' => 'Тема',
        'order' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('course_theme_lessons')->insert([
        'theme_id' => $themeId,
        'lesson_id' => $lessonId,
        'order' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $lessonId;
}

function studentCatalogEnroll(int $planId, int $studentId): void
{
    DB::table('plane_schedules_users')->insert([
        'plane_schedule_id' => $planId,
        'user_id' => $studentId,
        'scheduler_id' => $studentId,
        'completion' => 0,
        'grade' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('student-courses отдаёт карточку опубликованного курса из публичного плана', function () {
    $teacher = apiUserWithRole('teacher');
    $student = apiUserWithRole('student');

    DB::table('user_data')->updateOrInsert(
        ['user_id' => $teacher->id],
        [
            'last_name' => 'Иванов',
            'first_name' => 'Иван',
            'middle_name' => 'Иванович',
            'city' => json_encode(['name' => 'Пекин', 'status' => 'unverified']),
            'created_at' => now(),
            'updated_at' => now(),
        ],
    );

    $parentTax = studentCatalogTaxonomy('Математика', -1, 1.5);
    $childTax = studentCatalogTaxonomy('Алгебра', $parentTax, 2.5);
    $courseId = studentCatalogCourse(
        $teacher,
        'Алгебра для 8 класса',
        'Курс с углублённым изучением',
        taxId: $childTax,
    );
    studentCatalogLesson($teacher, $courseId);
    $planId = studentCatalogPlan($teacher, $courseId);

    // План в личном домене ученика на тот же курс не должен давать строку в
    // каталоге, но даёт признак «уже имел запись на курс».
    enrollStudentCourse($student, $courseId);

    Sanctum::actingAs($student);

    $response = $this->getJson('/api/courses/student-courses')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $planId)
        ->assertJsonPath('data.0.plane_schedule_id', $planId)
        ->assertJsonPath('data.0.course_id', $courseId)
        ->assertJsonPath('data.0.title', 'Алгебра для 8 класса')
        ->assertJsonPath('data.0.description', 'Курс с углублённым изучением')
        ->assertJsonPath('data.0.teacher_id', $teacher->id)
        ->assertJsonPath('data.0.teacher.id', $teacher->id)
        ->assertJsonPath('data.0.teacher.full_name', 'Иванов Иван Иванович')
        ->assertJsonPath('data.0.teacher.city', 'Пекин')
        ->assertJsonPath('data.0.lessons_count', 1)
        ->assertJsonPath('data.0.weight', 2.5)
        ->assertJsonPath('data.0.tax_id', $childTax)
        ->assertJsonPath('data.0.breadcrumbs.0.id', $parentTax)
        ->assertJsonPath('data.0.breadcrumbs.0.title', 'Математика')
        ->assertJsonPath('data.0.breadcrumbs.1.id', $childTax)
        ->assertJsonPath('data.0.breadcrumbs.1.title', 'Алгебра')
        ->assertJsonPath('data.0.is_enrolled', false)
        ->assertJsonPath('data.0.was_enrolled', true)
        ->assertJsonPath('data.0.has_pending_request', false);

    expect($response->json('data.0.date_from'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/');
});

it('student-courses не показывает черновики, удалённые планы и планы не-публичных доменов', function () {
    $teacher = apiUserWithRole('teacher');
    $student = apiUserWithRole('student');

    $published = studentCatalogCourse($teacher, 'Опубликованный');
    $publishedPlan = studentCatalogPlan($teacher, $published);

    $draft = studentCatalogCourse($teacher, 'Черновик', published: false);
    studentCatalogPlan($teacher, $draft);

    $deletedPlanCourse = studentCatalogCourse($teacher, 'Удалённый план');
    $deletedPlan = studentCatalogPlan($teacher, $deletedPlanCourse);
    DB::table('plane_schedules')->where('id', $deletedPlan)->update(['deleted_at' => now()]);

    $personalCourse = studentCatalogCourse($teacher, 'Личный домен');
    $personalDomain = DB::table('learn_domains')
        ->where('user_id', $student->id)
        ->where('type', 'personal')
        ->value('id');
    if ($personalDomain === null) {
        $personalDomain = DB::table('learn_domains')->insertGetId([
            'user_id' => $student->id,
            'type' => 'personal',
            'timezone' => 'UTC',
            'title' => 'Личный домен',
            'rules' => json_encode(['version' => 1, 'limits' => ['max_minutes_per_day' => 720]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
    studentCatalogPlan($teacher, $personalCourse, [
        'learn_domain_id' => (int) $personalDomain,
    ]);

    Sanctum::actingAs($student);

    $response = $this->getJson('/api/courses/student-courses')->assertOk();
    expect(array_column($response->json('data'), 'plane_schedule_id'))->toBe([$publishedPlan]);
});

it('student-courses не показывает планы с date_to в прошлом', function () {
    $teacher = apiUserWithRole('teacher');
    $student = apiUserWithRole('student');

    $activeCourse = studentCatalogCourse($teacher, 'Идущий курс');
    $activePlan = studentCatalogPlan($teacher, $activeCourse, [
        'date_to' => now()->addHour(),
    ]);

    $pastCourse = studentCatalogCourse($teacher, 'Завершённый курс');
    studentCatalogPlan($teacher, $pastCourse, [
        'date_from' => now()->subDays(2),
        'date_to' => now()->subHour(),
    ]);

    Sanctum::actingAs($student);

    $response = $this->getJson('/api/courses/student-courses')->assertOk();
    expect(array_column($response->json('data'), 'plane_schedule_id'))->toBe([$activePlan]);
});

it('student-courses отмечает активную заявку StudentToPlaneSchedule признаком has_pending_request', function () {
    $teacher = apiUserWithRole('teacher');
    $student = apiUserWithRole('student');
    $otherStudent = apiUserWithRole('student');

    $courseId = studentCatalogCourse($teacher, 'Курс с заявкой');
    $planId = studentCatalogPlan($teacher, $courseId);

    $action = app(CreateRequestedActionAction::class)->execute(
        new RequestedActionUserId($student->id),
        ['plane_schedule_id' => $planId, 'approve' => true],
        'StudentToPlaneSchedule',
    );
    $actionId = $action->id()->value;

    Sanctum::actingAs($student);
    $this->getJson('/api/courses/student-courses')
        ->assertOk()
        ->assertJsonPath('data.0.plane_schedule_id', $planId)
        ->assertJsonPath('data.0.has_pending_request', true);

    // У другого пользователя заявки на этот план нет.
    Sanctum::actingAs($otherStudent);
    $this->getJson('/api/courses/student-courses')
        ->assertOk()
        ->assertJsonPath('data.0.has_pending_request', false);

    // Терминальная заявка больше не считается находящейся в рассмотрении.
    DB::table('requested_actions')->where('id', $actionId)->update(['status' => 'rejected']);

    Sanctum::actingAs($student);
    $this->getJson('/api/courses/student-courses')
        ->assertOk()
        ->assertJsonPath('data.0.has_pending_request', false);
});

it('student-courses считает запись на экземпляр плана и на курс раздельно', function () {
    $student = apiUserWithRole('student');
    $teacherA = apiUserWithRole('teacher');
    $teacherB = apiUserWithRole('teacher');

    $courseId = studentCatalogCourse($teacherA, 'Общий курс');
    $planA = studentCatalogPlan($teacherA, $courseId);
    $planB = studentCatalogPlan($teacherB, $courseId);

    studentCatalogEnroll($planA, $student->id);

    Sanctum::actingAs($student);

    $data = collect($this->getJson('/api/courses/student-courses')->assertOk()->json('data'))
        ->keyBy('plane_schedule_id');

    expect($data)->toHaveCount(2)
        ->and($data[$planA]['is_enrolled'])->toBeTrue()
        ->and($data[$planA]['was_enrolled'])->toBeTrue()
        ->and($data[$planB]['is_enrolled'])->toBeFalse()
        ->and($data[$planB]['was_enrolled'])->toBeTrue();

    // Другой пользователь ни на один из экземпляров не записан.
    Sanctum::actingAs(apiUserWithRole('student'));
    $other = collect($this->getJson('/api/courses/student-courses')->assertOk()->json('data'));
    expect($other)->toHaveCount(2)
        ->and($other->every(fn (array $item): bool => $item['is_enrolled'] === false))
        ->and($other->every(fn (array $item): bool => $item['was_enrolled'] === false));
});

it('student-courses показывает публичный каталог независимо от роли смотрящего', function () {
    $author = apiUserWithRole('teacher');
    $viewer = apiUserWithRole('teacher');

    // Свой курс автора без публичного плана не попадает.
    studentCatalogCourse($author, 'Свой курс');

    $publicCourse = studentCatalogCourse($author, 'Публичный курс');
    $planId = studentCatalogPlan($author, $publicCourse);

    Sanctum::actingAs($viewer);

    $response = $this->getJson('/api/courses/student-courses')->assertOk();
    expect(array_column($response->json('data'), 'plane_schedule_id'))->toBe([$planId])
        ->and(array_column($response->json('data'), 'title'))->toBe(['Публичный курс']);
});

it('student-courses ищет и пагинирует', function () {
    $teacher = apiUserWithRole('teacher');
    $student = apiUserWithRole('student');

    $parentTax = studentCatalogTaxonomy('Программирование');
    $childTax = studentCatalogTaxonomy('Python', $parentTax);

    $python = studentCatalogCourse($teacher, 'Python для начинающих', 'Базовый курс', taxId: $childTax);
    $algebra = studentCatalogCourse($teacher, 'Алгебра', 'Курс для 8 класса');
    studentCatalogPlan($teacher, $python);
    studentCatalogPlan($teacher, $algebra);

    Sanctum::actingAs($student);

    $byTitle = $this->getJson('/api/courses/student-courses?search=python')->assertOk();
    expect(array_column($byTitle->json('data'), 'title'))->toBe(['Python для начинающих']);

    $byDescription = $this->getJson('/api/courses/student-courses?search=БАЗОВЫЙ')->assertOk();
    expect(array_column($byDescription->json('data'), 'title'))->toBe(['Python для начинающих']);

    $byTax = $this->getJson("/api/courses/student-courses?tax_id={$parentTax}")->assertOk();
    expect(array_column($byTax->json('data'), 'title'))->toBe(['Python для начинающих']);

    $page = $this->getJson('/api/courses/student-courses?per_page=1&page=1')->assertOk();
    expect($page->json('data'))->toHaveCount(1)
        ->and($page->json('meta.current_page'))->toBe(1)
        ->and($page->json('meta.per_page'))->toBe(1)
        ->and($page->json('meta.has_more_pages'))->toBeTrue()
        ->and(array_keys($page->json('meta')))
        ->toBe(['current_page', 'per_page', 'has_more_pages', 'from', 'to']);

    $lastPage = $this->getJson('/api/courses/student-courses?per_page=1&page=2')->assertOk();
    expect($lastPage->json('data'))->toHaveCount(1)
        ->and($lastPage->json('meta.has_more_pages'))->toBeFalse();

    $this->getJson('/api/courses/student-courses?per_page=101')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['per_page']);
});

it('student-courses включает опубликованные платформенные курсы без публичного плана', function () {
    $teacher = apiUserWithRole('teacher');
    $student = apiUserWithRole('student');

    $parentTax = studentCatalogTaxonomy('Программирование');
    $childTax = studentCatalogTaxonomy('PHP', $parentTax);
    $courseId = studentCatalogCourse($teacher, 'Платформенный курс', 'Доступен всем', taxId: $childTax);
    studentCatalogLesson($teacher, $courseId);
    DB::table('courses')->where('id', $courseId)->update(['platform' => true]);

    // Черновик с меткой platform в каталог не попадает.
    $draftId = studentCatalogCourse($teacher, 'Черновик платформы', published: false);
    DB::table('courses')->where('id', $draftId)->update(['platform' => true]);

    // Обычный опубликованный курс без публичного плана не попадает.
    studentCatalogCourse($teacher, 'Курс без плана');

    Sanctum::actingAs($student);

    $response = $this->getJson('/api/courses/student-courses')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', null)
        ->assertJsonPath('data.0.plane_schedule_id', null)
        ->assertJsonPath('data.0.course_id', $courseId)
        ->assertJsonPath('data.0.title', 'Платформенный курс')
        ->assertJsonPath('data.0.description', 'Доступен всем')
        ->assertJsonPath('data.0.platform', true)
        ->assertJsonPath('data.0.date_from', null)
        ->assertJsonPath('data.0.teacher_id', $teacher->id)
        ->assertJsonPath('data.0.teacher.id', $teacher->id)
        ->assertJsonPath('data.0.lessons_count', 1)
        ->assertJsonPath('data.0.tax_id', $childTax)
        ->assertJsonPath('data.0.breadcrumbs.1.title', 'PHP')
        ->assertJsonPath('data.0.is_enrolled', false)
        ->assertJsonPath('data.0.was_enrolled', false)
        ->assertJsonPath('data.0.has_pending_request', false);

    // Платформенный курс участвует в поиске и фильтре по таксономии.
    $this->getJson('/api/courses/student-courses?search=ПЛАТФОРМЕННЫЙ')
        ->assertOk()
        ->assertJsonPath('data.0.course_id', $courseId);
    $this->getJson("/api/courses/student-courses?tax_id={$parentTax}")
        ->assertOk()
        ->assertJsonPath('data.0.course_id', $courseId);
});

it('student-courses не дублирует платформенный курс с публичным планом и отдаёт его признак', function () {
    $teacher = apiUserWithRole('teacher');
    $student = apiUserWithRole('student');

    $courseId = studentCatalogCourse($teacher, 'Платформенный курс с планом');
    DB::table('courses')->where('id', $courseId)->update(['platform' => true]);
    $planId = studentCatalogPlan($teacher, $courseId);

    Sanctum::actingAs($student);

    $response = $this->getJson('/api/courses/student-courses')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $planId)
        ->assertJsonPath('data.0.plane_schedule_id', $planId)
        ->assertJsonPath('data.0.course_id', $courseId)
        ->assertJsonPath('data.0.platform', true);
});

it('student-courses отмечает запись на платформенный курс из личного плана', function () {
    $teacher = apiUserWithRole('teacher');
    $student = apiUserWithRole('student');

    $courseId = studentCatalogCourse($teacher, 'Платформенный курс');
    DB::table('courses')->where('id', $courseId)->update(['platform' => true]);

    $personalDomain = (int) DB::table('learn_domains')
        ->where('user_id', $student->id)
        ->where('type', 'personal')
        ->value('id');
    $personalPlan = studentCatalogPlan($teacher, $courseId, [
        'user_id' => $student->id,
        'learn_domain_id' => $personalDomain,
    ]);
    studentCatalogEnroll($personalPlan, $student->id);

    Sanctum::actingAs($student);

    $this->getJson('/api/courses/student-courses')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.plane_schedule_id', null)
        ->assertJsonPath('data.0.is_enrolled', true)
        ->assertJsonPath('data.0.was_enrolled', true);
});

it('гость не имеет доступа к student-courses', function () {
    $this->getJson('/api/courses/student-courses')->assertUnauthorized();
});

// ---------------------------------------------------------------------
// Старый контур назначений удалён
// ---------------------------------------------------------------------

it('старые эндпоинты назначения курса удалены', function () {
    Sanctum::actingAs(apiUserWithRole('teacher'));
    $id = $this->postJson('/api/courses', coursePayload())->json('id');
    $studentId = apiUserWithRole('student')->id;

    $this->getJson("/api/courses/{$id}/assignments")->assertNotFound();
    $this->postJson("/api/courses/{$id}/assignments", ['students' => [$studentId]])->assertNotFound();
    $this->deleteJson("/api/courses/{$id}/assignments/{$studentId}")->assertNotFound();
    $this->postJson("/api/courses/{$id}/recalculate")->assertNotFound();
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
// Платформенный курс: самостоятельная запись в личный домен
// ---------------------------------------------------------------------

it('студент добавляет платформенный курс в личное расписание с teacher_id автора', function () {
    $teacher = apiUserWithRole('teacher');
    $courseId = studentCatalogCourse($teacher, 'Платформенный курс');
    studentCatalogLesson($teacher, $courseId);
    DB::table('courses')->where('id', $courseId)->update(['platform' => true]);

    $student = apiUserWithRole('student');
    Sanctum::actingAs($student);

    $response = $this->postJson('/api/plane-schedules/self-enroll', [
        'course_id' => $courseId,
        'date_from' => now()->addDay()->toIso8601String(),
    ])->assertCreated();

    expect($response->json('user_id'))->toBe($student->id)
        ->and($response->json('teacher_id'))->toBe($teacher->id)
        ->and($response->json('object'))->toBe('course')
        ->and($response->json('object_id'))->toBe($courseId);
});

it('платформенный курс можно добавить на сегодня без публичного плана', function () {
    $teacher = apiUserWithRole('teacher');
    $courseId = studentCatalogCourse($teacher, 'Платформенный курс');
    studentCatalogLesson($teacher, $courseId);
    DB::table('courses')->where('id', $courseId)->update(['platform' => true]);

    // Курс не стоит ни в одном публичном расписании: для записи достаточно
    // course_id и даты, начиная с сегодняшнего дня.
    expect(DB::table('plane_schedules')->where('object_id', $courseId)->exists())->toBeFalse();

    $student = apiUserWithRole('student');
    Sanctum::actingAs($student);

    $this->postJson('/api/plane-schedules/self-enroll', [
        'course_id' => $courseId,
        // Дата без времени трактуется как начало сегодняшнего дня.
        'date_from' => now()->toDateString(),
    ])
        ->assertCreated()
        ->assertJsonPath('user_id', $student->id)
        ->assertJsonPath('teacher_id', $teacher->id)
        ->assertJsonPath('object', 'course')
        ->assertJsonPath('object_id', $courseId);
});

it('платформенный курс нельзя добавить вчера или раньше', function () {
    $teacher = apiUserWithRole('teacher');
    $courseId = studentCatalogCourse($teacher, 'Платформенный курс');
    studentCatalogLesson($teacher, $courseId);
    DB::table('courses')->where('id', $courseId)->update(['platform' => true]);

    Sanctum::actingAs(apiUserWithRole('student'));

    $this->postJson('/api/plane-schedules/self-enroll', [
        'course_id' => $courseId,
        'date_from' => now()->subDay()->startOfDay()->toIso8601String(),
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'invalid_plan');

    expect(DB::table('plane_schedules')->where('object_id', $courseId)->exists())->toBeFalse();
});

it('состав курса для ученика скрывает уроки без learns', function () {
    $teacher = apiUserWithRole('teacher');
    Sanctum::actingAs($teacher);

    $courseId = $this->postJson('/api/courses', coursePayload())->assertCreated()->json('id');

    $available = apiLesson('Доступный', 'Будет выдан', 'class_work');
    $locked = apiLesson('Закрытый', 'Без learn', 'class_work');

    $this->patchJson("/api/courses/{$courseId}", [
        'themes' => [[
            'title' => 'Введение',
            'lessons' => [$available->id, $locked->id],
        ]],
    ])->assertOk();

    $student = apiUserWithRole('student');
    enrollStudentCourse($student, $courseId);

    \App\Models\Learn::query()->create([
        'user_id' => $student->id,
        'lesson_id' => $available->id,
    ]);

    Sanctum::actingAs($student);

    $response = $this->getJson("/api/courses/{$courseId}")->assertOk();
    $lessons = $response->json('themes.0.lessons');

    expect($lessons)->toHaveCount(1)
        ->and($lessons[0]['lesson_id'])->toBe($available->id)
        ->and($lessons[0]['lesson_id'])->not->toBe($locked->id);
});

