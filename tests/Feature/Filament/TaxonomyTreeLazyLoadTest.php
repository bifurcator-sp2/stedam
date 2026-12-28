<?php

declare(strict_types=1);

use App\Filament\Resources\Taxonomies\Pages\TaxonomyTree;
use App\Models\Taxonomy;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function taxonomyNode(string $title, int $parentId, int $order = 0): Taxonomy
{
    $node = Taxonomy::query()->create([
        'parent_id' => $parentId,
        'order' => $order,
    ]);

    $node->translations()->create([
        'locale' => 'ru',
        'title' => $title,
    ]);

    return $node;
}

function taxonomyTreeAdmin(): User
{
    test()->seed(RolesSeeder::class);

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

it('загружает только корень и первый уровень потомков и догружает ветку при раскрытии', function () {
    $admin = taxonomyTreeAdmin();
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('stedam'));

    $root = taxonomyNode('Корень', -1);
    $child = taxonomyNode('Первый уровень', $root->id);
    $grandchild = taxonomyNode('Второй уровень', $child->id);

    $component = Livewire::test(TaxonomyTree::class, ['root' => $root->id]);

    $initialIds = $component->instance()->getRecords()
        ->pluck('id')
        ->map(static fn ($id): int => (int) $id)
        ->all();

    expect($initialIds)->toContain($root->id, $child->id)
        ->not->toContain($grandchild->id);

    $component->assertSee('Корень')
        ->assertSee('Первый уровень')
        ->assertDontSee('Второй уровень');

    $component->call('toggleNode', $child->id);

    $expandedIds = $component->instance()->getRecords()
        ->pluck('id')
        ->map(static fn ($id): int => (int) $id)
        ->all();

    expect($expandedIds)->toContain($grandchild->id);
    $component->assertSee('Второй уровень');
});

it('находит запись для формы редактирования даже если она ещё не загружена в дерево', function () {
    $admin = taxonomyTreeAdmin();
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('stedam'));

    $root = taxonomyNode('Корень', -1);
    $child = taxonomyNode('Первый уровень', $root->id);
    $grandchild = taxonomyNode('Второй уровень', $child->id);

    $component = Livewire::test(TaxonomyTree::class, ['root' => $root->id]);

    expect($component->instance()->getTreeRecord((string) $grandchild->id))
        ->not->toBeNull()
        ->getKey()->toBe($grandchild->id);
});

it('открывает форму редактирования узла дерева', function () {
    $admin = taxonomyTreeAdmin();
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('stedam'));

    $root = taxonomyNode('Корень', -1);
    $child = taxonomyNode('Первый уровень', $root->id);
    $grandchild = taxonomyNode('Второй уровень', $child->id);

    $component = Livewire::test(TaxonomyTree::class, ['root' => $root->id]);

    $component->call('mountTreeAction', 'edit', (string) $grandchild->id);

    $action = $component->instance()->getMountedAction();

    expect($action)->not->toBeNull()
        ->and($action->getName())->toBe('edit')
        ->and($action->getRecord()?->getKey())->toBe($grandchild->id);
});
