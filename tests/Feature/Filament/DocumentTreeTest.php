<?php

declare(strict_types=1);

use App\Filament\Resources\Documents\Pages\DocumentTree;
use App\Models\Document;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function documentTreeAdmin(): User
{
    test()->seed(RolesSeeder::class);

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

it('renders the documents tree with the seeded localizations', function () {
    $admin = documentTreeAdmin();

    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('stedam'));

    Livewire::test(DocumentTree::class)
        ->assertSee('Политика конфиденциальности')
        ->assertSee('/privacy');
});

it('creates a child document under the selected tree node', function () {
    $admin = documentTreeAdmin();

    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('stedam'));

    $root = Document::query()->where('slug', 'privacy')->firstOrFail();

    $component = Livewire::test(DocumentTree::class);

    $component->call('openCreateModal', $root->id);

    expect($component->instance()->getMountedAction()?->getName())->toBe('create');

    $component
        ->setActionData([
            'slug' => 'privacy-child',
            'translations' => [
                [
                    'locale' => 'ru',
                    'title' => 'Дочерний документ',
                    'description' => 'Описание дочернего документа',
                    'htmltext' => '<p>Текст дочернего документа</p>',
                ],
            ],
        ])
        ->callMountedAction();

    $child = Document::with('translations')->where('slug', 'privacy-child')->first();

    expect($child)->not->toBeNull()
        ->and($child->parent_id)->toBe($root->id)
        ->and($child->title)->toBe('Дочерний документ');
});

it('creates a root document from the page header action', function () {
    $admin = documentTreeAdmin();

    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('stedam'));

    $component = Livewire::test(DocumentTree::class);

    $component
        ->call('mountAction', 'create')
        ->setActionData([
            'slug' => 'terms',
            'translations' => [
                [
                    'locale' => 'ru',
                    'title' => 'Пользовательское соглашение',
                    'description' => null,
                    'htmltext' => '<p>Текст соглашения</p>',
                ],
            ],
        ])
        ->callMountedAction();

    $document = Document::where('slug', 'terms')->first();

    expect($document)->not->toBeNull()
        ->and($document->parent_id)->toBe(-1);
});

it('rejects a slug with a slash because slugs form one URL segment', function () {
    $admin = documentTreeAdmin();

    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('stedam'));

    $component = Livewire::test(DocumentTree::class);

    $component
        ->call('mountAction', 'create')
        ->setActionData([
            'slug' => 'legal/privacy',
            'translations' => [
                [
                    'locale' => 'ru',
                    'title' => 'Некорректный slug',
                    'description' => null,
                    'htmltext' => null,
                ],
            ],
        ])
        ->callMountedAction();

    $component->assertHasFormErrors(['slug']);

    expect(Document::where('slug', 'legal/privacy')->exists())->toBeFalse();
});

it('updates a document translation from the tree edit modal', function () {
    $admin = documentTreeAdmin();

    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('stedam'));

    $root = Document::query()->where('slug', 'privacy')->firstOrFail();

    $component = Livewire::test(DocumentTree::class);
    $component->call('mountTreeAction', 'edit', (string) $root->id);

    $translations = $component->get('mountedActions.0.data.translations');
    $ruKey = collect($translations)->search(
        static fn (array $translation): bool => ($translation['locale'] ?? null) === 'ru'
    );

    expect($ruKey)->not->toBeFalse();

    $component
        ->set("mountedActions.0.data.translations.{$ruKey}.title", 'Политика конфиденциальности (редакция 2)')
        ->callMountedAction();

    expect($root->fresh()->title)->toBe('Политика конфиденциальности (редакция 2)');
});
