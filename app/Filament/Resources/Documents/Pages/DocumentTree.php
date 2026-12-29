<?php

namespace App\Filament\Resources\Documents\Pages;

use App\Filament\Resources\Documents\Actions\AddChildAction;
use App\Filament\Resources\Documents\DocumentResource;
use App\Models\Document;
use Filament\Actions\CreateAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;
use SolutionForest\FilamentTree\Actions\EditAction;
use SolutionForest\FilamentTree\Resources\Pages\TreePage;

class DocumentTree extends TreePage
{
    protected static string $resource = DocumentResource::class;

    protected static int $maxDepth = 10;

    public function getTitle(): string
    {
        return 'Структура документов';
    }

    public function getSubheading(): ?string
    {
        return 'Перетаскивайте документы, чтобы менять порядок и вложенность.';
    }

    protected function getTreeQuery(): Builder
    {
        return Document::query()->with('translations');
    }

    public function getTreeRecordTitle(?Model $record = null): string
    {
        if (! $record) {
            return '';
        }

        return $record->title ?: 'Без названия';
    }

    public function getTreeRecordDescription(?Model $record = null): string|HtmlString|null
    {
        if (! $record || blank($record->slug)) {
            return null;
        }

        return '/'.$record->slug;
    }

    protected function getTreeActions(): array
    {
        return [
            AddChildAction::make(),
            ...parent::getTreeActions(),
        ];
    }

    /**
     * Открывает модалку создания с заранее выбранным родителем.
     * Событие приходит от AddChildAction в строке дерева.
     */
    #[On('openCreateModal')]
    public function openCreateModal(int $parentId): void
    {
        $this->mountAction('create', ['parent_id' => $parentId]);
    }

    protected function configureCreateAction(CreateAction $action): CreateAction
    {
        return parent::configureCreateAction($action)
            ->modalWidth('7xl')
            ->mutateDataUsing(function (array $data, array $arguments): array {
                $data['parent_id'] = (int) ($arguments['parent_id'] ?? -1);

                return $data;
            });
    }

    protected function configureEditAction(EditAction $action): EditAction
    {
        return parent::configureEditAction($action)
            ->modalWidth('7xl');
    }
}
