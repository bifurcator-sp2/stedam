<?php

declare(strict_types=1);

use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/**
 * Хелпер: ребро графа владения/наблюдения.
 */
function communityUserRelate(
    User $parent,
    User $child,
    string $relation,
    ?DateTimeImmutable $activeTo = null,
): void {
    DB::table('user_relations')->insert([
        'parent_user_id' => $parent->id,
        'child_user_id' => $child->id,
        'relation' => $relation,
        'active_from' => null,
        'active_to' => $activeTo?->format('Y-m-d H:i:sP'),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * Spatie-роль + назначение пользователю.
 */
function communityUserWithRole(string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);

    /** @var User $user */
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

it('lists the students of the current teacher', function () {
    $teacher = communityUserWithRole('teacher');
    $studentA = communityUserWithRole('student');
    $studentB = communityUserWithRole('student');
    $stranger = communityUserWithRole('teacher');

    communityUserRelate($teacher, $studentA, 'teacher');
    communityUserRelate($teacher, $studentB, 'teacher');
    // Не моя связь — в выдачу не попадает.
    communityUserRelate($stranger, $studentA, 'teacher');

    $this->actingAs($teacher)
        ->getJson('/api/users?relation=studentsOfTeacher&page=1&per_page=20')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.has_more_pages', false)
        ->assertJsonPath('data.0.id', $studentB->id)
        ->assertJsonPath('data.1.id', $studentA->id);
});

it('searches within the related users only', function () {
    $teacher = communityUserWithRole('teacher');
    $matched = communityUserWithRole('student');
    $other = communityUserWithRole('student');
    $notRelated = communityUserWithRole('student');

    $matched->userData()->create(['first_name' => 'Иван', 'last_name' => 'Петров']);
    $other->userData()->create(['first_name' => 'Пётр', 'last_name' => 'Сидоров']);
    $notRelated->userData()->create(['first_name' => 'Иван', 'last_name' => 'Иванов']);

    communityUserRelate($teacher, $matched, 'teacher');
    communityUserRelate($teacher, $other, 'teacher');

    $this->actingAs($teacher)
        ->getJson('/api/users?search=иван&relation=studentsOfTeacher')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $matched->id)
        ->assertJsonPath('data.0.first_name', 'Иван')
        ->assertJsonPath('data.0.last_name', 'Петров');

    // Поиск по id тоже ограничен своей связью.
    $this->actingAs($teacher)
        ->getJson('/api/users?search='.$notRelated->id.'&relation=studentsOfTeacher')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('matches email only by full value, not by substring', function () {
    $viewer = communityUserWithRole('methodologist');

    $exact = communityUserWithRole('teacher');
    $exact->update(['email' => 'exact.teacher@example.com']);

    $similar = communityUserWithRole('teacher');
    $similar->update(['email' => 'exact.teacher@example.com.school']);

    // Полный email находит только точное совпадение.
    $found = $this->actingAs($viewer)
        ->getJson('/api/users?search='.urlencode('exact.teacher@example.com'))
        ->assertOk();
    expect(array_column($found->json('data'), 'id'))->toBe([$exact->id]);

    // Регистр не важен, совпадение остаётся полным.
    $upper = $this->actingAs($viewer)
        ->getJson('/api/users?search='.urlencode('EXACT.TEACHER@EXAMPLE.COM'))
        ->assertOk();
    expect(array_column($upper->json('data'), 'id'))->toBe([$exact->id]);

    // Подстрока email больше не матчится.
    $partial = $this->actingAs($viewer)
        ->getJson('/api/users?search='.urlencode('exact.teacher@example'))
        ->assertOk();
    expect(array_column($partial->json('data'), 'id'))->toBe([]);
});

it('returns an empty list for unknown relation keys', function () {
    $teacher = communityUserWithRole('teacher');
    $student = communityUserWithRole('student');
    communityUserRelate($teacher, $student, 'teacher');

    $this->actingAs($teacher)
        ->getJson('/api/users?relation=unknown')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    // Старые ключи удалены: relation=teacher — это уже не тип ребра.
    $this->actingAs($teacher)
        ->getJson('/api/users?relation=teacher')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('returns an empty list when the viewer does not own the view role', function () {
    $student = communityUserWithRole('student');
    $otherStudent = communityUserWithRole('student');
    communityUserRelate($student, $otherStudent, 'teacher');

    // Ученик не может «иметь учеников»: роли teacher нет.
    $this->actingAs($student)
        ->getJson('/api/users?relation=studentsOfTeacher')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('does not list people whose role mismatches the view', function () {
    $teacher = communityUserWithRole('teacher');
    $parent = communityUserWithRole('parent');
    // Ребро teacher есть, но человек на другом конце — родитель.
    communityUserRelate($teacher, $parent, 'teacher');

    $this->actingAs($teacher)
        ->getJson('/api/users?relation=studentsOfTeacher')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('ignores ended links', function () {
    $teacher = communityUserWithRole('teacher');
    $student = communityUserWithRole('student');
    communityUserRelate($teacher, $student, 'teacher', new DateTimeImmutable('-1 day'));

    $this->actingAs($teacher)
        ->getJson('/api/users?relation=studentsOfTeacher')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('lists teachers of the current student', function () {
    $student = communityUserWithRole('student');
    $teacher = communityUserWithRole('teacher');
    communityUserRelate($teacher, $student, 'teacher');

    $this->actingAs($student)
        ->getJson('/api/users?relation=teachersOfStudent')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $teacher->id);
});

it('lists children and parents of the current user', function () {
    $parent = communityUserWithRole('parent');
    $child = communityUserWithRole('student');
    $otherParent = communityUserWithRole('parent');
    communityUserRelate($parent, $child, 'parent');
    communityUserRelate($otherParent, $child, 'parent');

    $this->actingAs($parent)
        ->getJson('/api/users?relation=childrenOfParent')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $child->id);

    $this->actingAs($child)
        ->getJson('/api/users?relation=parentsOfChild')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

it('lists methodologists of the current teacher only among my own edges', function () {
    $teacher = communityUserWithRole('teacher');
    $methodologist = communityUserWithRole('methodologist');
    $otherTeacher = communityUserWithRole('teacher');
    // Чужое ребро того же методиста — не моё.
    communityUserRelate($methodologist, $teacher, 'methodologist');
    communityUserRelate($methodologist, $otherTeacher, 'methodologist');

    $this->actingAs($teacher)
        ->getJson('/api/users?relation=methodologistsOfTeacher')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $methodologist->id);
});

it('lists teachers and methodologists of managers', function () {
    $methodologist = communityUserWithRole('methodologist');
    $teacher = communityUserWithRole('teacher');
    communityUserRelate($methodologist, $teacher, 'methodologist');

    $this->actingAs($methodologist)
        ->getJson('/api/users?relation=teachersOfMethodologist')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $teacher->id);

    $headteacher = communityUserWithRole('headteacher');
    communityUserRelate($headteacher, $methodologist, 'headteacher');

    $this->actingAs($headteacher)
        ->getJson('/api/users?relation=methodologistsOfHeadteacher')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $methodologist->id);

    $this->actingAs($methodologist)
        ->getJson('/api/users?relation=headteachersOfMethodologist')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $headteacher->id);
});

it('filters related users by required roles', function () {
    $teacher = communityUserWithRole('teacher');
    $studentParent = communityUserWithRole('student');
    Role::firstOrCreate(['name' => 'parent', 'guard_name' => 'web']);
    $studentParent->assignRole('parent');
    $studentOnly = communityUserWithRole('student');

    communityUserRelate($teacher, $studentParent, 'teacher');
    communityUserRelate($teacher, $studentOnly, 'teacher');

    // Ученики, которые при этом являются родителями.
    $this->actingAs($teacher)
        ->getJson('/api/users?relation=studentsOfTeacher&roles[]=parent')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $studentParent->id);

    // Пользователь должен обладать всеми ролями из списка.
    $this->actingAs($teacher)
        ->getJson('/api/users?relation=studentsOfTeacher&roles[]=student&roles[]=parent')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $studentParent->id);

    $this->actingAs($teacher)
        ->getJson('/api/users?relation=studentsOfTeacher&roles[]=student&roles[]=methodologist')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('filters users by roles without a relation', function () {
    $viewer = communityUserWithRole('methodologist');
    $parent = communityUserWithRole('parent');
    communityUserWithRole('student');

    $this->actingAs($viewer)
        ->getJson('/api/users?roles[]=parent')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $parent->id);
});

it('excludes users already assigned to the course when assign_for_course_id is set', function () {
    $teacher = communityUserWithRole('teacher');
    $assigned = communityUserWithRole('student');
    $free = communityUserWithRole('student');
    communityUserRelate($teacher, $assigned, 'teacher');
    communityUserRelate($teacher, $free, 'teacher');

    $course = Course::create([
        'user_id' => $teacher->id,
        'title' => 'Курс',
        'description' => 'Описание',
        'locale' => 'ru',
        'threshold_multipler' => 1,
        'time_gap_multipler' => 1,
    ]);

    DB::table('course_assignments')->insert([
        'course_id' => $course->id,
        'student_id' => $assigned->id,
        'assigned_by' => $teacher->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($teacher)
        ->getJson('/api/users?relation=studentsOfTeacher&assign_for_course_id='.$course->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $free->id);

    // Невалидное значение — фильтр не применяется.
    $this->actingAs($teacher)
        ->getJson('/api/users?relation=studentsOfTeacher&assign_for_course_id=0')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

it('does not hide admins when roles are filtered explicitly', function () {
    $viewer = communityUserWithRole('methodologist');

    // Аккаунт с админской и учительской ролью — именно такие прятались
    // при поиске ?roles[]=teacher.
    $adminTeacher = communityUserWithRole('admin');
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
    $adminTeacher->assignRole('teacher');

    $teacher = communityUserWithRole('teacher');
    $adminOnly = communityUserWithRole('admin');

    // Без явного roles[] администраторы по-прежнему скрыты.
    $all = array_column(
        $this->actingAs($viewer)->getJson('/api/users')->assertOk()->json('data'),
        'id',
    );
    expect($all)->not->toContain($adminTeacher->id)
        ->and($all)->not->toContain($adminOnly->id)
        ->and($all)->toContain($teacher->id);

    // Явный фильтр по ролям отменяет исключение админов.
    $teachers = array_column(
        $this->actingAs($viewer)->getJson('/api/users?roles[]=teacher')->assertOk()->json('data'),
        'id',
    );
    expect($teachers)->toContain($adminTeacher->id)
        ->and($teachers)->toContain($teacher->id)
        ->and($teachers)->not->toContain($adminOnly->id);
});

it('requires authentication', function () {
    $this->getJson('/api/users?relation=studentsOfTeacher')
        ->assertUnauthorized();
});
