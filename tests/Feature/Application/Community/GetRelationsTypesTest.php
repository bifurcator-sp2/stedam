<?php

declare(strict_types=1);

use App\Application\Community\Actions\GetRelationsTypesAction;
use App\Application\Community\DTOs\RelationTypeSummary;
use App\Application\Community\Ports\RelationsQueryInterface;
use App\Domain\Community\ValueObjects\UserId;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/**
 * Хелпер: ребро графа владения/наблюдения.
 */
function communityRelate(
    User $parent,
    User $child,
    string $relation,
    ?DateTimeImmutable $activeFrom = null,
    ?DateTimeImmutable $activeTo = null,
): void {
    DB::table('user_relations')->insert([
        'parent_user_id' => $parent->id,
        'child_user_id' => $child->id,
        'relation' => $relation,
        'active_from' => $activeFrom?->format('Y-m-d H:i:sP'),
        'active_to' => $activeTo?->format('Y-m-d H:i:sP'),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * Spatie-роль + назначение пользователю.
 */
function communityViewerWithRole(string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);

    /** @var User $user */
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

/**
 * @param list<string> $roles
 * @return array<string, RelationTypeSummary>
 */
function communityAction(User $user, array $roles = []): array
{
    $action = new GetRelationsTypesAction(app(RelationsQueryInterface::class));

    $indexed = [];
    foreach ($action->execute(new UserId($user->id), $roles) as $summary) {
        $indexed[$summary->relation] = $summary;
    }

    return $indexed;
}

it('returns every view in a fixed order', function () {
    $user = User::factory()->create();

    $indexed = communityAction($user);

    expect(array_keys($indexed))->toBe([
        'studentsOfTeacher',
        'teachersOfStudent',
        'childrenOfParent',
        'parentsOfChild',
        'teachersOfMethodologist',
        'methodologistsOfTeacher',
        'methodologistsOfHeadteacher',
        'headteachersOfMethodologist',
    ])
        ->and($indexed['studentsOfTeacher']->label)->toBe('Ученики')
        ->and($indexed['teachersOfStudent']->label)->toBe('Учителя')
        ->and($indexed['childrenOfParent']->label)->toBe('Дети')
        ->and($indexed['parentsOfChild']->label)->toBe('Родители')
        ->and($indexed['teachersOfMethodologist']->label)->toBe('Сотрудники - Учителя')
        ->and($indexed['methodologistsOfTeacher']->label)->toBe('Руководители - Методисты')
        ->and($indexed['methodologistsOfHeadteacher']->label)->toBe('Сотрудники - Методисты')
        ->and($indexed['headteachersOfMethodologist']->label)->toBe('Руководители - Завучи')
        ->and($indexed['studentsOfTeacher']->count)->toBe(0)
        ->and($indexed['studentsOfTeacher']->available)->toBeFalse();
});

it('counts children and parents from the same link', function () {
    $parent = communityViewerWithRole('parent');
    $child1 = communityViewerWithRole('student');
    $child2 = communityViewerWithRole('student');
    $grandchild = communityViewerWithRole('student');

    communityRelate($parent, $child1, 'parent');
    communityRelate($parent, $child2, 'parent');
    // Пользователь — ребёнок своего родителя.
    $grandparent = communityViewerWithRole('parent');
    communityRelate($grandparent, $parent, 'parent');

    $indexed = communityAction($parent, ['parent', 'student']);

    expect($indexed['childrenOfParent']->count)->toBe(2)
        ->and($indexed['childrenOfParent']->counterpartRole)->toBe('student')
        ->and($indexed['parentsOfChild']->count)->toBe(1)
        ->and($indexed['parentsOfChild']->counterpartRole)->toBe('parent')
        ->and($indexed['parentsOfChild']->available)->toBeTrue();
});

it('counts nothing for a view whose role the viewer does not own', function () {
    $student = communityViewerWithRole('student');
    $teacher = communityViewerWithRole('teacher');
    communityRelate($teacher, $student, 'teacher');

    // Ученик видит своих учителей, но не «своих учеников».
    $indexed = communityAction($student, ['student']);
    expect($indexed['teachersOfStudent']->count)->toBe(1)
        ->and($indexed['studentsOfTeacher']->count)->toBe(0);

    $indexed = communityAction($teacher, ['teacher']);
    expect($indexed['studentsOfTeacher']->count)->toBe(1)
        ->and($indexed['teachersOfStudent']->count)->toBe(0);
});

it('ignores ended and not-started links', function () {
    $teacher = communityViewerWithRole('teacher');
    $student = communityViewerWithRole('student');
    $otherTeacher = communityViewerWithRole('teacher');

    communityRelate($teacher, $student, 'teacher', null, new DateTimeImmutable('-1 day'));
    communityRelate($teacher, $otherTeacher, 'teacher', new DateTimeImmutable('+1 day'));

    $indexed = communityAction($teacher, ['teacher']);
    expect($indexed['studentsOfTeacher']->count)->toBe(0);
});

it('exposes my-relations endpoint with functional views', function () {
    $parent = communityViewerWithRole('parent');
    $child = communityViewerWithRole('student');

    communityRelate($parent, $child, 'parent');

    $this->actingAs($parent)
        ->withHeader('Accept-Language', 'ru')
        ->getJson('/api/my-relations')
        ->assertOk()
        ->assertJsonPath('data.2.relation', 'childrenOfParent')
        ->assertJsonPath('data.2.label', 'Дети')
        ->assertJsonPath('data.2.count', 1)
        ->assertJsonPath('data.2.counterpart_role', 'student')
        ->assertJsonPath('data.3.relation', 'parentsOfChild')
        ->assertJsonPath('data.3.label', 'Родители')
        ->assertJsonPath('data.3.count', 0);
});

it('counts what the users endpoint returns', function () {
    $teacher = communityViewerWithRole('teacher');
    $studentA = communityViewerWithRole('student');
    $studentB = communityViewerWithRole('student');
    communityRelate($teacher, $studentA, 'teacher');
    communityRelate($teacher, $studentB, 'teacher');

    $this->actingAs($teacher)
        ->getJson('/api/my-relations')
        ->assertJsonPath('data.0.relation', 'studentsOfTeacher')
        ->assertJsonPath('data.0.count', 2);

    $this->actingAs($teacher)
        ->getJson('/api/users?relation=studentsOfTeacher')
        ->assertJsonCount(2, 'data');
});

it('takes view texts from translations', function () {
    $previous = app()->getLocale();
    app()->setLocale('en');

    try {
        $user = User::factory()->create();
        $indexed = communityAction($user);

        expect($indexed['childrenOfParent']->label)->toBe('Children')
            ->and($indexed['parentsOfChild']->label)->toBe('Parents')
            ->and($indexed['teachersOfMethodologist']->label)->toBe('Employees - Teachers')
            ->and($indexed['headteachersOfMethodologist']->label)->toBe('Heads - Headteachers');
    } finally {
        app()->setLocale($previous);
    }
});
