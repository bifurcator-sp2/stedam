<?php

namespace App\Filament\Resources\Documents\Actions;

use Filament\Actions\Action as BaseAction;
use SolutionForest\FilamentTree\Concern\Actions\TreeActionTrait;

class AddChildAction extends BaseAction
{
    use TreeActionTrait;

    public static function getDefaultName(): ?string
    {
        return 'addChild';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Добавить дочерний')
            ->icon('heroicon-o-plus')
            ->iconButton()
            ->color('success')
            ->tooltip('Добавить дочерний')
            ->action(function ($record, $livewire): void {
                $livewire->dispatch('openCreateModal', parentId: (int) $record->getKey());
            });
    }
}
