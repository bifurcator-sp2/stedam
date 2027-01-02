<?php

declare(strict_types=1);

namespace App\Filament\Resources\LlmUsages;

use App\Filament\Resources\LlmUsages\Pages\ListLlmUsages;
use App\Filament\Resources\LlmUsages\Schemas\LlmUsageInfolist;
use App\Filament\Resources\LlmUsages\Tables\LlmUsagesTable;
use App\Models\LlmUsage;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Реестр трат LLM — только чтение.
 */
class LlmUsageResource extends Resource
{
    protected static ?string $model = LlmUsage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'Расходы LLM';

    protected static ?string $modelLabel = 'Вызов LLM';

    protected static ?string $pluralModelLabel = 'Расходы LLM';

    protected static ?string $recordTitleAttribute = 'task';

    public static function table(Table $table): Table
    {
        return LlmUsagesTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return LlmUsageInfolist::configure($schema);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLlmUsages::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canReorder(): bool
    {
        return false;
    }
}
